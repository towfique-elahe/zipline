<?php
/**
 * Test-only must-use plugin: logs every Zipline REST request.
 *
 * Copy into wp-content/mu-plugins/ of a test site. Each request to
 * zipline/v1 adds a JSON line to wp-content/cache/zipline-perf-requests.jsonl
 * (cache/ is never exported, so an import does not replace the log):
 * route, HTTP status, seconds taken, peak memory, and the limits it ran
 * under. A request that PHP stopped with a fatal error is logged with status
 * "died" and the error. Read the
 * log with summarize.php. Never install this on a real site.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$zipline_perf_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Test logging only.

if ( ! str_contains( rawurldecode( $zipline_perf_uri ), 'zipline/v1/' ) ) {
	return;
}

// Set by rest_post_dispatch; a download ends the request before that, so
// the status code PHP sent is used then.
$GLOBALS['zipline_perf_status'] = null;

add_filter(
	'rest_post_dispatch',
	static function ( $response ) {
		$GLOBALS['zipline_perf_status'] = $response instanceof WP_HTTP_Response ? $response->get_status() : 200;
		return $response;
	},
	PHP_INT_MAX
);

register_shutdown_function(
	static function () use ( $zipline_perf_uri ): void {
		$route = (string) preg_replace( '/^.*zipline\/v1\//', '', rawurldecode( $zipline_perf_uri ) );
		$error = error_get_last();
		$fatal = null !== $error && 0 !== ( $error['type'] & ( E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR ) );

		if ( ! is_dir( WP_CONTENT_DIR . '/cache' ) ) {
			mkdir( WP_CONTENT_DIR . '/cache', 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test logging only.
		}

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test logging only.
			WP_CONTENT_DIR . '/cache/zipline-perf-requests.jsonl',
			json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test logging only.
				array(
					'at'       => time(),
					'method'   => isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Test logging only.
					'route'    => (string) preg_replace( '/[?&](signature|_wpnonce)=[^&]*/', '', $route ),
					'status'   => $fatal ? 'died' : ( $GLOBALS['zipline_perf_status'] ?? http_response_code() ),
					'seconds'  => round( microtime( true ) - (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ), 3 ),
					'peak_mb'  => round( memory_get_peak_usage() / 1048576, 1 ),
					'limit'    => ini_get( 'memory_limit' ),
					'max_time' => (int) ini_get( 'max_execution_time' ),
					'error'    => $fatal ? $error['message'] : null,
				)
			) . "\n",
			FILE_APPEND
		);
	}
);
