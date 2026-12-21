<?php
/**
 * Rollback step 2: bring back the database from before the import.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\RowEscaper;
use Zipline\Database\TableSwapper;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\EndsRequest;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Swaps the backed-up tables back in and drops the imported ones
 * (TableSwapper::rollback()). The swap is one atomic statement; if the
 * request dies right after it, the next attempt finds no backup tables and
 * only finishes dropping the imported ones.
 *
 * The site then runs on its old users again, so the request ends here and
 * the job carries on with its token.
 *
 * @phpstan-import-type Swap from TableSwapper
 */
final class RestoreDatabase extends AbstractStep implements EndsRequest {

	public const NAME = 'restore_database';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Restores in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the backup has no record.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		global $wpdb;

		/**
		 * Swap record.
		 *
		 * @phpstan-var Swap $swap
		 */
		$swap   = RestoreFiles::record( $job )['swap'];
		$target = Targets::current();

		$target->open( $swap['backup_prefix'] );

		if ( array() !== $target->tables_with_prefix( $swap['backup_prefix'] ) ) {
			TableSwapper::rollback( $swap, $target, $wpdb->options );
		} else {
			// Swapped back already by a request that died: drop what is left of the import.
			foreach ( $target->tables_with_prefix( $swap['temp_prefix'] ) as $table ) {
				$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( $table ) );
			}
		}

		$job->set_state( self::NAME, array( 'tables' => count( $swap['tables'] ) ) );
		$log->info(
			sprintf(
				/* translators: %s: backup table prefix, such as zlb_1a2b3c_. */
				__( 'Restored the database from %s*.', 'zipline' ),
				$swap['backup_prefix']
			)
		);

		return StepResult::done( __( 'The database from before the import is live again.', 'zipline' ) );
	}
}
