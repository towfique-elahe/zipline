<?php
/**
 * Uninstall: removes Zipline's options and its storage folder.
 *
 * The storage folder holds exported archives and job logs. Deleting the
 * plugin from the Plugins screen deletes them too, as WordPress warns.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// src/ uses PHP 8.1 syntax; on an older server, leave the data alone rather than fatal.
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	return;
}

require_once __DIR__ . '/src/autoload.php';

\Zipline\Support\Storage::remove();

global $wpdb;

// Every Zipline option and transient is prefixed with "zipline_".
$zipline_options = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'zipline_' ) . '%',
		$wpdb->esc_like( '_transient_zipline_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_zipline_' ) . '%'
	)
);

foreach ( $zipline_options as $zipline_option ) {
	delete_option( $zipline_option );
}
