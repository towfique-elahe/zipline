<?php
/**
 * Uninstall: removes Zipline's database backups, its options and its storage folder.
 *
 * The storage folder holds exported archives and job logs. Deleting the
 * plugin from the Plugins screen deletes them too, as WordPress warns.
 * The backup tables (zlb_*) go as well: each holds a copy of the site from
 * before an import, including its users and the connection keys of other
 * sites, and without Zipline nothing could restore or remove them.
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

// Before the storage folder goes: it holds the records of each backup's replaced files.
try {
	$zipline_target = \Zipline\Database\Target\Targets::current();

	foreach ( \Zipline\Support\Backups::all( $zipline_target ) as $zipline_backup ) {
		if ( 1 === preg_match( \Zipline\Database\TableSwapper::BACKUP_PREFIX_PATTERN, $zipline_backup['backup'] ) ) {
			\Zipline\Support\Backups::delete( $zipline_target, $zipline_backup['backup'] );
		}
	}

	// Tables left by an import that never finished.
	foreach ( $zipline_target->tables_with_prefix( 'zlt_' ) as $zipline_table ) {
		$zipline_prefix = substr( $zipline_table, 0, 11 );

		if ( 1 === preg_match( \Zipline\Database\Importer::TEMP_PREFIX_PATTERN, $zipline_prefix ) ) {
			\Zipline\Database\Importer::discard_prefix( $zipline_prefix, $zipline_target );
		}
	}
} catch ( \Throwable $zipline_error ) {
	// Carry on: the options and files should still go.
	unset( $zipline_error );
}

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
