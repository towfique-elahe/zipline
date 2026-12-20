<?php
/**
 * Undo-push step: roll the other site back to before a push.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Client;
use Zipline\Remote\RemoteException;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the other site to undo the import a push made there (option
 * "remote_job"), then drives that rollback (RemoteStep::follow). The other
 * site checks that the import's backup is still its newest; if anything
 * was imported there since, it refuses and says so.
 *
 * If the answer that started the rollback was lost, the next try finds the
 * other site busy with a rollback and follows it.
 */
final class RemoteRollback extends RemoteStep {

	public const NAME = 'remote_rollback';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Starts or follows the remote rollback until it ends or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the remote rollback fails; a RemoteException from the other site passes through.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$client = $this->client( $job );
		$state  = $job->state( self::NAME ) ?? array();
		$where  = self::remote_name( $job );

		try {
			if ( ! is_string( $state['job'] ?? null ) ) {
				$remote = $this->start( $client, (string) $job->option( 'remote_job', '' ) );
				$state  = array( 'job' => (string) ( $remote['id'] ?? '' ) );
				$job->set_state( self::NAME, $state );
				$log->info( sprintf( 'Rollback started on %s (job %s).', $where, $state['job'] ) );
			}

			$state = $this->follow( $job, $client, self::NAME, $state['job'], $deadline );
		} finally {
			self::keep_clock( $job, $client );
		}

		if ( in_array( $state['status'], array( 'failed', 'cancelled' ), true ) ) {
			throw new FatalStepException(
				sprintf(
					'The rollback on %s %s%s Running it again carries on from where it stopped.',
					$where,
					'failed' === $state['status'] ? 'failed' : 'was cancelled there',
					'' !== $state['error'] ? ': ' . rtrim( $state['error'], '.' ) . '.' : '.'
				)
			);
		}

		if ( 'done' !== $state['status'] ) {
			return StepResult::more( $this->progress( $job ), sprintf( 'On %s: %s', $where, '' !== $state['message'] ? $state['message'] : 'rolling back' ) );
		}

		$log->info( sprintf( '%s is back to how it was before the push.', $where ) );

		return StepResult::done( sprintf( '%s is back to how it was before the push. Log in there with its own accounts.', $where ) );
	}

	/**
	 * The remote rollback's progress.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		return min( 1.0, (float) ( $job->state( self::NAME )['progress'] ?? 0 ) );
	}

	/**
	 * Starts the remote rollback, or finds the one an earlier try started.
	 *
	 * @param Client $client Client.
	 * @param string $import The remote import job to undo.
	 * @return array<string, mixed> The remote rollback job.
	 * @throws RemoteException When it cannot be started.
	 */
	private function start( Client $client, string $import ): array {
		try {
			return $client->call( 'POST', '/remote/jobs/' . $import . '/undo' );
		} catch ( RemoteException $e ) {
			$busy = $e->data['job'] ?? null;

			if ( 'zipline_job_active' !== $e->error || ! is_string( $busy ) ) {
				throw $e;
			}

			try {
				$running = $client->call( 'GET', '/remote/jobs/' . $busy );
			} catch ( RemoteException $other ) {
				throw $e; // Not a connected site's job: that site is busy with its own.
			}

			if ( 'rollback' === ( $running['type'] ?? '' ) ) {
				return $running;
			}

			throw $e;
		}
	}
}
