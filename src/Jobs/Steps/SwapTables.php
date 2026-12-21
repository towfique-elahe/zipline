<?php
/**
 * Import step 7: make the imported tables live.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\Importer;
use Zipline\Database\StateStore;
use Zipline\Database\TableSwapper;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\EndsRequest;
use Zipline\Jobs\PointOfNoReturn;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;
use Zipline\Support\SwapRecords;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Runs TableSwapper and stores the rollback record in the storage folder.
 *
 * From here on the site runs on the imported database, so the admin who
 * started the job is logged out; the admin screen keeps going with the job's
 * token. TableSwapper is safe to call again after a crash.
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 */
final class SwapTables extends AbstractStep implements EndsRequest, PointOfNoReturn {

	public const NAME = 'swap';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Whether the swap has begun. The job's own record says so once it is
	 * saved; before that, TableSwapper's record in the import's state table
	 * does: it is written before the first table is renamed.
	 *
	 * @param Job $job Job.
	 */
	public function reached( Job $job ): bool {
		return self::begun( $job );
	}

	/**
	 * Whether the swap has begun for a job (see reached()).
	 *
	 * @param Job $job Job.
	 */
	public static function begun( Job $job ): bool {
		if ( null !== $job->state( self::NAME ) ) {
			return true;
		}

		if ( null === $job->state( ImportDatabase::NAME ) ) {
			return false;
		}

		$table = Importer::state_table( ImportDatabase::temp_prefix( $job ) );

		try {
			$target = Targets::current();

			return in_array( $table, $target->tables_with_prefix( $table ), true )
				&& null !== StateStore::read( $target, $table, StateStore::SWAP );
		} catch ( \Throwable $e ) {
			// Unsure, so take the safe side: treat the database as possibly live.
			return true;
		}
	}

	/**
	 * Swaps in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the import has not run.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$import = $job->state( ImportDatabase::NAME );

		if ( null === $import ) {
			throw new FatalStepException( __( 'The database has not been imported for this job.', 'zipline' ) );
		}

		/**
		 * Importer cursor.
		 *
		 * @phpstan-var ImportCursor $import
		 */
		$swap = TableSwapper::swap( $import, Targets::current(), defined( 'ZIPLINE_BASENAME' ) ? ZIPLINE_BASENAME : '' );

		SwapRecords::save( $swap, (string) ( ValidateArchive::manifest( $job )['site']['home'] ?? '' ), $job->id() );
		$job->set_state( self::NAME, $swap );

		$log->info(
			sprintf(
				/* translators: 1: number of tables, 2: backup table prefix, such as zlb_1a2b3c_. */
				_n( 'Swapped %1$d table in. The previous database is kept as %2$s* for rollback, with the replaced files.', 'Swapped %1$d tables in. The previous database is kept as %2$s* for rollback, with the replaced files.', count( $swap['tables'] ), 'zipline' ),
				count( $swap['tables'] ),
				$swap['backup_prefix']
			)
		);

		return StepResult::done( __( 'The imported database is live.', 'zipline' ) );
	}
}
