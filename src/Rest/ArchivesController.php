<?php
/**
 * /zipline/v1/archives: download archives from Zipline's storage folder.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Support\Archives;

defined( 'ABSPATH' ) || exit;

/**
 * GET /archives/{name}/download streams an archive to an administrator.
 *
 * The browser follows a plain link, which cannot carry the X-WP-Nonce
 * header, so the link carries the nonce as ?_wpnonce= instead; WordPress
 * checks it the same way. Archives are addressed by file name only and found
 * through Archives::find, never by path.
 *
 * Listing, deleting and short-lived signed links follow in task 3.4.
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
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<name>[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.zipline)/download',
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
			__( 'Sorry, you are not allowed to download Zipline archives.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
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
}
