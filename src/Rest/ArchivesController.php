<?php
/**
 * /zipline/v1/archives: list, inspect and download archives in Zipline's storage folder.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Jobs\ImportPreview;
use Zipline\Support\Archives;
use Zipline\Support\Uploads;

defined( 'ABSPATH' ) || exit;

/**
 * - GET /archives                  archives in the storage folder, newest first
 * - GET /archives/{name}           one archive: what it holds, what importing it here changes
 * - GET /archives/{name}/download  stream the archive (administrators)
 *
 * The browser follows a plain link, which cannot carry the X-WP-Nonce
 * header, so the link carries the nonce as ?_wpnonce= instead; WordPress
 * checks it the same way. Archives are addressed by file name only and found
 * through Archives::find, never by path.
 *
 * Deleting and short-lived signed links follow in task 3.4.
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
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $name . '/download',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Only administrators may download archives.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage Zipline archives.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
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
		$name    = (string) $request['name'];
		$archive = null;

		foreach ( Archives::all() as $candidate ) {
			if ( $candidate['name'] === $name ) {
				$archive = $candidate;
				break;
			}
		}

		if ( null === $archive ) {
			return new \WP_Error( 'zipline_archive_not_found', __( 'That archive is not in Zipline’s storage folder.', 'zipline' ), array( 'status' => 404 ) );
		}

		return self::no_store( rest_ensure_response( self::summary( $archive ) + ImportPreview::of( $archive['path'] ) ) );
	}

	/**
	 * Streams the archive and ends the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error When the archive does not exist (otherwise the request ends here).
	 */
	public function download( $request ) {
		$name = (string) $request['name'];
		$file = Archives::find( $name );
		$size = null === $file ? false : filesize( $file );

		if ( null === $file || false === $size ) {
			return new \WP_Error( 'zipline_archive_not_found', __( 'That archive is not in Zipline’s storage folder.', 'zipline' ), array( 'status' => 404 ) );
		}

		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed in chunks; WP_Filesystem would load it whole.

		if ( false === $handle ) {
			return new \WP_Error( 'zipline_archive_unreadable', __( 'The archive cannot be read.', 'zipline' ), array( 'status' => 500 ) );
		}

		// Multi-GB archives take longer than any time limit, and output
		// buffers would hold the whole file in memory.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . $size );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Accel-Buffering: no' );

		while ( ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See fopen.

			if ( false === $chunk ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download.
			flush();
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen.
		exit;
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
	 * Keeps archive responses out of caches.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}
}
