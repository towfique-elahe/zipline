<?php
/**
 * /zipline/v1/archives: list, inspect, link to, download and delete archives.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Jobs\ImportPreview;
use Zipline\Support\ArchiveInUseException;
use Zipline\Support\Archives;
use Zipline\Support\ByteRange;
use Zipline\Support\DownloadLinks;
use Zipline\Support\Uploads;

defined( 'ABSPATH' ) || exit;

/**
 * Routes:
 * - GET    /archives                  archives in the storage folder, newest first (administrators)
 * - GET    /archives/{name}           what an archive holds and what importing it here changes (administrators)
 * - DELETE /archives/{name}           delete an archive no job is using (administrators)
 * - POST   /archives/{name}/link      a signed download link, valid for ?ttl= seconds (administrators)
 * - GET    /archives/{name}/download  stream the archive (administrators, or a signed link)
 *
 * Downloads work three ways: from the admin screen, whose plain link carries
 * the REST nonce as ?_wpnonce=; with a signed link (?expires=&signature=,
 * see DownloadLinks), which needs no login, for wget on another server; and
 * in pieces, with a Range header, so an interrupted multi-GB download can
 * carry on. Archives are addressed by file name only and found through
 * Archives::find, never by path.
 */
final class ArchivesController extends \WP_REST_Controller {

	/**
	 * Bytes sent per read.
	 */
	private const CHUNK = 1048576;

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'archives';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$name = '(?P<name>[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.zipline)';

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $name,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $name . '/link',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_link' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'ttl' => array(
							'description' => __( 'Seconds the link works for.', 'zipline' ),
							'type'        => 'integer',
							'default'     => DownloadLinks::DEFAULT_TTL,
							'minimum'     => DownloadLinks::MIN_TTL,
							'maximum'     => DownloadLinks::MAX_TTL,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $name . '/download',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download' ),
					'permission_callback' => array( $this, 'download_permissions_check' ),
					'args'                => array(
						'expires'   => array(
							'description' => __( 'Expiry of a signed link (Unix time).', 'zipline' ),
							'type'        => 'integer',
						),
						'signature' => array(
							'description' => __( 'Signature of a signed link.', 'zipline' ),
							'type'        => 'string',
						),
					),
				),
			)
		);
	}

	/**
	 * Only administrators may manage archives.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return self::forbidden();
	}

	/**
	 * Administrators, or anyone with a valid signed link to this archive.
	 *
	 * A wrong signature, an expired link and a missing archive get the same
	 * answer, so the check reveals nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function download_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$archive = self::archive( (string) $request['name'] );
		$links   = DownloadLinks::existing();

		if ( null !== $archive && null !== $links && null !== $request['expires'] && null !== $request['signature']
			&& $links->verify( $archive, (int) $request['expires'], (string) $request['signature'] ) ) {
			return true;
		}

		return new \WP_Error(
			'zipline_link_invalid',
			__( 'This download link is not valid. It may have expired: ask for a new one in Zipline.', 'zipline' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Lists the archives in the storage folder.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		// A good moment to forget uploads abandoned days ago.
		( new Uploads() )->prune();

		$items = array();

		foreach ( Archives::all() as $archive ) {
			$items[] = self::summary( $archive );
		}

		return self::no_store( rest_ensure_response( $items ) );
	}

	/**
	 * What an archive holds and what importing it here would change.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$archive = self::archive( (string) $request['name'] );

		if ( null === $archive ) {
			return self::not_found();
		}

		return self::no_store( rest_ensure_response( self::summary( $archive ) + ImportPreview::of( $archive['path'] ) ) );
	}

	/**
	 * Deletes an archive, unless a job in progress is reading or writing it.
	 * Links to it stop working with it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$archive = self::archive( (string) $request['name'] );

		if ( null === $archive ) {
			return self::not_found();
		}

		try {
			Archives::delete( $archive['path'] );
		} catch ( ArchiveInUseException $e ) {
			return new \WP_Error(
				'zipline_archive_in_use',
				sprintf(
					/* translators: %s: job ID. */
					__( 'Job %s is using this archive. Let it finish, or cancel it, first.', 'zipline' ),
					$e->job
				),
				array( 'status' => 409 )
			);
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'zipline_archive_delete_failed', __( 'The archive could not be deleted. Check the storage folder’s permissions.', 'zipline' ), array( 'status' => 500 ) );
		}

		return self::no_store(
			rest_ensure_response(
				array(
					'deleted'  => true,
					'previous' => self::summary( $archive ),
				)
			)
		);
	}

	/**
	 * A signed download link that works without logging in until it expires.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_link( $request ) {
		$archive = self::archive( (string) $request['name'] );

		if ( null === $archive ) {
			return self::not_found();
		}

		$link = DownloadLinks::site()->create( $archive, (int) $request['ttl'] );
		$url  = add_query_arg(
			array(
				'expires'   => $link['expires'],
				'signature' => $link['signature'],
			),
			rest_url( sprintf( '%s/%s/%s/download', $this->namespace, $this->rest_base, rawurlencode( $archive['name'] ) ) )
		);

		return self::no_store(
			rest_ensure_response(
				array(
					'name'    => $archive['name'],
					'url'     => $url,
					'expires' => $link['expires'],
				)
			)
		);
	}

	/**
	 * Streams the archive, or the part a Range header asks for, and ends the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error When the archive does not exist (otherwise the request ends here).
	 */
	public function download( $request ) {
		$archive = self::archive( (string) $request['name'] );
		$handle  = null === $archive ? false : fopen( $archive['path'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed in chunks; WP_Filesystem would load it whole.

		if ( null === $archive ) {
			return self::not_found();
		}

		if ( false === $handle ) {
			return new \WP_Error( 'zipline_archive_unreadable', __( 'The archive cannot be read.', 'zipline' ), array( 'status' => 500 ) );
		}

		$size  = $archive['size'];
		$range = ByteRange::parse( $request->get_header( 'range' ), $size );

		// Multi-GB archives take longer than any time limit, and output
		// buffers would hold the whole file in memory.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Disabled on some hosts.
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: no-referrer' );

		if ( false === $range ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen.
			exit;
		}

		[ $first, $last ] = $range ?? array( 0, $size - 1 );

		if ( null !== $range ) {
			status_header( 206 );
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $first, $last, $size ) );
		}

		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $archive['name'] . '"' );
		header( 'Content-Length: ' . max( 0, $last - $first + 1 ) );
		header( 'X-Accel-Buffering: no' );

		fseek( $handle, $first );
		$left = $last - $first + 1;

		while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, min( self::CHUNK, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See fopen.

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download.
			flush();
			$left -= strlen( $chunk );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen.
		exit;
	}

	/**
	 * An archive in the storage folder, by file name.
	 *
	 * @param string $name File name.
	 * @return array{name: string, folder: string, path: string, size: int, modified: int}|null
	 */
	private static function archive( string $name ): ?array {
		$path = Archives::find( $name );

		if ( null === $path ) {
			return null;
		}

		foreach ( Archives::all() as $archive ) {
			if ( $archive['path'] === $path ) {
				return $archive;
			}
		}

		return null;
	}

	/**
	 * An archive as the list shows it (never its full path).
	 *
	 * @param array{name: string, folder: string, path: string, size: int, modified: int} $archive Archive.
	 * @return array<string, mixed>
	 */
	private static function summary( array $archive ): array {
		return array(
			'name'     => $archive['name'],
			'origin'   => 'archives' === $archive['folder'] ? 'export' : 'upload',
			'size'     => $archive['size'],
			'modified' => $archive['modified'],
		);
	}

	/**
	 * The answer for an archive that is not there.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'zipline_archive_not_found', __( 'That archive is not in Zipline’s storage folder.', 'zipline' ), array( 'status' => 404 ) );
	}

	/**
	 * The answer for someone who is not an administrator.
	 */
	private static function forbidden(): \WP_Error {
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage Zipline archives.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Keeps archive responses out of caches.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}
}
