<?php
/**
 * Push step: tidy up on both sites.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the archive the other site received (it has imported it, and a
 * shared host's disk is precious) and, unless the push asked to keep it,
 * the local copy. Failing to delete only warns: the push itself is done.
 */
final class FinishPush extends RemoteStep {

	public const NAME = 'finish_push';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Tidies up in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$where   = self::remote_name( $job );
		$remote  = (string) ( $job->state( UploadArchive::NAME )['archive'] ?? '' );
		$local   = (string) ( $job->state( WriteManifest::NAME )['archive'] ?? '' );
		$keep    = (bool) $job->option( 'keep_archive', false );
		$removed = false;

		if ( '' !== $remote ) {
			try {
				$this->client( $job )->call( 'DELETE', '/remote/archives/' . rawurlencode( $remote ), array(), null, 30 );
				$removed = true;
			} catch ( \Throwable $e ) {
				$log->warning(
					sprintf(
						/* translators: 1: the other site's address, 2: what went wrong, as a sentence. */
						__( 'Could not delete the archive on %1$s: %2$s You can delete it there on the Backups screen.', 'zipline' ),
						$where,
						$e->getMessage()
					)
				);
			}
		}

		if ( ! $keep && '' !== $local ) {
			self::remove( $local );
		}

		$job->set_state(
			self::NAME,
			array(
				'remote_archive_removed' => $removed,
				'kept'                   => $keep && is_file( $local ),
			)
		);

		$log->info(
			sprintf(
				/* translators: %s: the other site's address. */
				__( 'Pushed to %s. Log in there with this site’s user names and passwords.', 'zipline' ),
				$where
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: %s: the other site's address. */
				__( 'Pushed to %s. Log in there with this site’s accounts.', 'zipline' ),
				$where
			)
		);
	}
}
