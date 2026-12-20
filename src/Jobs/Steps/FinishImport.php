<?php
/**
 * Import step 8: clear caches that still point at the old site, and tidy up.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\Importer;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Backups;
use Zipline\Support\Logger;
use Zipline\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * After the swap:
 *
 * - transients are deleted (they cache HTML, API answers and URLs of the old site);
 * - rewrite rules are cleared, so WordPress rebuilds permalinks on the next request;
 * - Elementor's generated CSS is cleared (it embeds absolute image URLs) and
 *   is regenerated on the next page view;
 * - the object cache is flushed;
 * - the working files and the import's progress table are removed.
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 */
final class FinishImport extends AbstractStep {

	public const NAME = 'finish';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Finishes in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		[ $transients, $elementor ] = self::refresh_site();

		$import = $job->state( ImportDatabase::NAME );
		if ( null !== $import ) {
			/**
			 * Importer cursor.
			 *
			 * @phpstan-var ImportCursor $import
			 */
			Importer::discard( $import, Targets::current() );
		}

		self::remove( $this->work_file( $job, UnpackDatabase::DUMP_FILE ) );

		$log->info( sprintf( 'Cleared %d cached transients and %d Elementor CSS records; permalinks rebuild on the next visit.', $transients, $elementor ) );

		// Zipline's own options, settings included, survive the swap (see TableSwapper).
		$keep = Settings::get()['keep_backups'];

		foreach ( Backups::prune( Targets::current(), $keep ) as $old ) {
			$log->info( sprintf( 'Deleted backup %s: the settings keep the newest %d.', $old, $keep ) );
		}

		return StepResult::done( 'Import complete. Log in with a user account from the imported site.' );
	}

	/**
	 * Clears what the site's database or files cached about the site it was
	 * before: transients, rewrite rules, Elementor's generated CSS, and the
	 * object cache. Used after an import and after a rollback.
	 *
	 * @return array{0: int, 1: int} Transients and Elementor CSS records removed.
	 */
	public static function refresh_site(): array {
		global $wpdb;

		$transients = (int) $wpdb->query( "DELETE FROM {$wpdb->options} WHERE `option_name` LIKE '\\\\_transient\\\\_%' OR `option_name` LIKE '\\\\_site\\\\_transient\\\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup after an import.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE `option_name` IN ('rewrite_rules', '_elementor_global_css', 'elementor-custom-breakpoints-files')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup after an import.
		$elementor = (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE `meta_key` IN ('_elementor_css', '_elementor_element_cache', '_elementor_page_assets')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup after an import.

		$uploads = wp_upload_dir( null, false );
		foreach ( (array) glob( $uploads['basedir'] . '/elementor/css/*.css' ) as $file ) {
			wp_delete_file( (string) $file );
		}

		wp_cache_flush();

		return array( $transients, $elementor );
	}
}
