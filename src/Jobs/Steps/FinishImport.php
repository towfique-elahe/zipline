<?php
/**
 * Import step 8: clear caches that still point at the old site, and tidy up.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Compat\Context;
use Zipline\Compat\PostProcessors;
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
 * - plugins are tidied up (Compat\PostProcessors): Elementor's generated CSS,
 *   WooCommerce's Action Scheduler queue, and page caches;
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
		$transients = self::refresh_site( $log, RewriteData::pairs( ValidateArchive::manifest( $job ) ) );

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

		$log->info(
			sprintf(
				/* translators: %s: number of transients. */
				_n( 'Cleared %s cached transient; permalinks rebuild on the next visit.', 'Cleared %s cached transients; permalinks rebuild on the next visit.', $transients, 'zipline' ),
				number_format_i18n( $transients )
			)
		);

		// Zipline's own options, settings included, survive the swap (see TableSwapper).
		$keep = Settings::get()['keep_backups'];

		foreach ( Backups::prune( Targets::current(), $keep ) as $old ) {
			$log->info(
				sprintf(
					/* translators: 1: backup name (a table prefix), 2: number of backups kept. */
					_n( 'Deleted backup %1$s: the settings keep the newest %2$d.', 'Deleted backup %1$s: the settings keep the newest %2$d.', $keep, 'zipline' ),
					$old,
					$keep
				)
			);
		}

		return StepResult::done( __( 'Import complete. Log in with a user account from the imported site.', 'zipline' ) );
	}

	/**
	 * Clears what the site's database or files cached about the site it was
	 * before (transients, rewrite rules, the object cache) and lets each
	 * post-processor tidy up its plugin. Used after an import and after a
	 * rollback.
	 *
	 * @param Logger|null           $log   Log for what the post-processors did.
	 * @param array<string, string> $pairs Address rewrites the import made (none after a rollback).
	 * @return int Transients removed.
	 */
	public static function refresh_site( ?Logger $log = null, array $pairs = array() ): int {
		global $wpdb;

		$transients = (int) $wpdb->query( "DELETE FROM {$wpdb->options} WHERE `option_name` LIKE '\\\\_transient\\\\_%' OR `option_name` LIKE '\\\\_site\\\\_transient\\\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup after an import.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE `option_name` = 'rewrite_rules'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup after an import.

		$uploads = wp_upload_dir( null, false );

		PostProcessors::run(
			new Context( Targets::current(), $wpdb->prefix, WP_CONTENT_DIR, (string) $uploads['basedir'], $pairs, wp_get_environment_type() ),
			$log
		);

		wp_cache_flush();

		return $transients;
	}
}
