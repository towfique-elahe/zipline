<?php
/**
 * Rollback step 3: tidy up after the rollback.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Backups;
use Zipline\Support\Logger;
use Zipline\Support\SwapRecords;

defined( 'ABSPATH' ) || exit;

/**
 * Clears caches built while the imported site was live (as FinishImport
 * does), then removes the used-up backup: its file snapshot and its record.
 */
final class FinishRollback extends AbstractStep {

	public const NAME = 'finish_rollback';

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
		$prefix = (string) $job->option( 'backup', '' );
		$record = SwapRecords::all()[ $prefix ] ?? null;

		FinishImport::refresh_site( $log );

		if ( null !== $record && null !== $record['job'] ) {
			Backups::snapshot( $record['job'] )->delete();
		}

		SwapRecords::delete( $prefix );

		if ( null === $record || '' === $record['source'] ) {
			return StepResult::done( __( 'Rollback complete. The site is back to how it was before importing the archive. Log in with this site’s own accounts.', 'zipline' ) );
		}

		return StepResult::done(
			sprintf(
				/* translators: %s: where the import came from: a site address or an archive name. */
				__( 'Rollback complete. The site is back to how it was before importing %s. Log in with this site’s own accounts.', 'zipline' ),
				$record['source']
			)
		);
	}
}
