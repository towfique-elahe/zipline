<?php
/**
 * Rollback step 1: put back the files an import replaced.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Filesystem\FileSnapshot;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Backups;
use Zipline\Support\Logger;
use Zipline\Support\SwapRecords;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Replays the import's file snapshot: moves the replaced files back and
 * deletes the files and folders the import added. Imports made before
 * Zipline kept file snapshots have none; their files stay as they are.
 *
 * @phpstan-import-type RestoreCursor from FileSnapshot
 */
final class RestoreFiles extends AbstractStep {

	public const NAME = 'restore_files';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Restores until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the backup has no record.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$record = self::record( $job );

		if ( null === $record['job'] || ! Backups::snapshot( $record['job'] )->exists() ) {
			$job->set_state( self::NAME, FileSnapshot::start() );

			return StepResult::done( __( 'This import kept no copies of the files it replaced, so files stay as they are.', 'zipline' ) );
		}

		$snapshot = Backups::snapshot( $record['job'] );

		/**
		 * Restore cursor.
		 *
		 * @phpstan-var RestoreCursor $cursor
		 */
		$cursor  = $job->state( self::NAME ) ?? FileSnapshot::start();
		$cursor  = $snapshot->restore( $cursor, $deadline );
		$summary = $snapshot->summary();

		// A slice that died took its counts with it; once done, report the whole snapshot.
		if ( $cursor['done'] && null !== $summary ) {
			$cursor['restored'] = max( $cursor['restored'], $summary['replaced'] );
			$cursor['removed']  = max( $cursor['removed'], $summary['added'] );
		}

		$job->set_state( self::NAME, $cursor );

		$restored = number_format_i18n( (int) $cursor['restored'] );
		$removed  = number_format_i18n( (int) $cursor['removed'] );

		if ( $cursor['done'] ) {
			return StepResult::done(
				sprintf(
					/* translators: 1: number of files put back, 2: number of files removed. */
					_n( 'Put back %1$s replaced file and removed %2$s added ones.', 'Put back %1$s replaced files and removed %2$s added ones.', (int) $cursor['restored'], 'zipline' ),
					$restored,
					$removed
				)
			);
		}

		return StepResult::more(
			0.5,
			sprintf(
				/* translators: 1: number of files put back so far, 2: number of files removed so far. */
				_n( 'Putting files back: put back %1$s replaced file and removed %2$s added ones.', 'Putting files back: put back %1$s replaced files and removed %2$s added ones.', (int) $cursor['restored'], 'zipline' ),
				$restored,
				$removed
			)
		);
	}

	/**
	 * The swap record of the backup this rollback restores.
	 *
	 * @param Job $job Rollback job.
	 * @return array{created: int, source: string, job: string|null, swap: array<string, mixed>}
	 * @throws FatalStepException When there is no record.
	 */
	public static function record( Job $job ): array {
		$prefix = (string) $job->option( 'backup', '' );
		$record = SwapRecords::all()[ $prefix ] ?? null;

		if ( null === $record ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: backup name (a table prefix). */
					__( 'There is no backup %s to roll back to.', 'zipline' ),
					$prefix
				)
			);
		}

		return $record;
	}
}
