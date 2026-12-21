<?php
/**
 * Import step 3: load the dump into temporary tables.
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
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Importer into zlt_<random>_ tables; the live site is untouched.
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 */
final class ImportDatabase extends AbstractStep {

	public const NAME = 'import';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Imports until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		global $wpdb;

		$target = Targets::current();
		$cursor = $job->state( self::NAME );

		if ( null === $cursor ) {
			// A run killed before its first save left tables under this
			// job's prefix but no cursor: start those over.
			$leftover = Importer::discard_prefix( self::temp_prefix( $job ), $target );
			if ( $leftover > 0 ) {
				$log->info(
					sprintf(
						/* translators: %d: number of tables. */
						_n( 'Removed %d table left by an interrupted run; starting the database import over.', 'Removed %d tables left by an interrupted run; starting the database import over.', $leftover, 'zipline' ),
						$leftover
					)
				);
			}

			$manifest = ValidateArchive::manifest( $job );
			$cursor   = Importer::start(
				$this->work_file( $job, UnpackDatabase::DUMP_FILE ),
				$target,
				array(
					'dest_prefix'   => $wpdb->base_prefix,
					'source_prefix' => (string) ( $manifest['site']['table_prefix'] ?? '' ),
					'temp_prefix'   => self::temp_prefix( $job ),
				)
			);
		}

		/**
		 * Importer cursor saved by an earlier slice.
		 *
		 * @phpstan-var ImportCursor $cursor
		 */
		$cursor = Importer::step( $cursor, $target, $deadline );
		$job->set_state( self::NAME, $cursor );

		if ( ! $cursor['done'] ) {
			return StepResult::more(
				Importer::progress( $cursor ),
				sprintf(
					/* translators: %d: percentage done. */
					__( 'Importing the database: %d%%', 'zipline' ),
					(int) floor( Importer::progress( $cursor ) * 100 )
				)
			);
		}

		foreach ( $cursor['warnings'] as $warning ) {
			$log->warning( $warning );
		}

		return StepResult::done(
			sprintf(
				/* translators: 1: number of tables, 2: number of rows. */
				_n( 'Imported %1$d table and %2$s rows into temporary tables.', 'Imported %1$d tables and %2$s rows into temporary tables.', count( $cursor['tables'] ), 'zipline' ),
				count( $cursor['tables'] ),
				number_format_i18n( array_sum( $cursor['rows'] ) )
			)
		);
	}

	/**
	 * Drops the temporary tables, unless they were already swapped in.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		if ( null !== $job->state( SwapTables::NAME ) ) {
			return;
		}

		// By prefix, not cursor: a run killed before saving its cursor left tables too.
		if ( Importer::discard_prefix( self::temp_prefix( $job ), Targets::current() ) > 0 ) {
			$log->info( __( 'Removed the temporary tables.', 'zipline' ) );
		}
	}

	/**
	 * The job's temporary table prefix. It comes from the job ID, so a run
	 * that dies before saving anything can still be found and cleaned up.
	 *
	 * @param Job $job Job.
	 */
	public static function temp_prefix( Job $job ): string {
		return 'zlt_' . substr( hash( 'sha256', $job->id() ), 0, 6 ) . '_';
	}
}
