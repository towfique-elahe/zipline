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

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
				$log->info(
					sprintf(
						/* translators: 1: the other site's address, 2: job ID there. */
						__( 'Rollback started on %1$s (job %2$s).', 'zipline' ),
						$where,
						$state['job']
					)
				);
			}

			$state = $this->follow( $job, $client, self::NAME, $state['job'], $deadline );
		} finally {
			self::keep_clock( $job, $client );
		}

		if ( in_array( $state['status'], array( 'failed', 'cancelled' ), true ) ) {
			throw new FatalStepException( self::failure( $where, 'failed' === $state['status'], $state['error'] ) );
		}

		if ( 'done' !== $state['status'] && '' === $state['message'] ) {
			return StepResult::more(
				$this->progress( $job ),
				sprintf(
					/* translators: %s: the other site's address. */
					__( 'On %s: rolling back', 'zipline' ),
					$where
				)
			);
		}

		if ( 'done' !== $state['status'] ) {
			return StepResult::more(
				$this->progress( $job ),
				sprintf(
					/* translators: 1: the other site's address, 2: a message from or about that site, a full sentence. */
					__( 'On %1$s: %2$s', 'zipline' ),
					$where,
					$state['message']
				)
			);
		}

		$log->info(
			sprintf(
				/* translators: %s: the other site's address. */
				__( '%s is back to how it was before the push.', 'zipline' ),
				$where
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: %s: the other site's address. */
				__( '%s is back to how it was before the push. Log in there with its own accounts.', 'zipline' ),
				$where
			)
		);
	}

	/**
	 * Why the undo stops when the rollback on the other site failed or was cancelled.
	 *
	 * @param string $where  The other site's address.
	 * @param bool   $failed Whether it failed (otherwise it was cancelled).
	 * @param string $error  Its error, if any.
	 */
	private static function failure( string $where, bool $failed, string $error ): string {
		$error = '' !== $error ? rtrim( $error, '.' ) . '.' : '';

		if ( $failed && '' !== $error ) {
			/* translators: 1: the other site's address, 2: what went wrong, as a sentence. */
			return sprintf( __( 'The rollback on %1$s failed: %2$s Running it again carries on from where it stopped.', 'zipline' ), $where, $error );
		}

		if ( $failed ) {
			/* translators: %s: the other site's address. */
			return sprintf( __( 'The rollback on %s failed. Running it again carries on from where it stopped.', 'zipline' ), $where );
		}

		if ( '' !== $error ) {
			/* translators: 1: the other site's address, 2: what went wrong, as a sentence. */
			return sprintf( __( 'The rollback on %1$s was cancelled there: %2$s Running it again carries on from where it stopped.', 'zipline' ), $where, $error );
		}

		/* translators: %s: the other site's address. */
		return sprintf( __( 'The rollback on %s was cancelled there. Running it again carries on from where it stopped.', 'zipline' ), $where );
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
