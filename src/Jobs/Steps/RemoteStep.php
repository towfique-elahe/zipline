<?php
/**
 * Base for steps that talk to another site.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Client;
use Zipline\Remote\Connections;
use Zipline\Remote\RemoteException;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the step a client for the job's connection, and rides out the other
 * site being unreachable for a while.
 *
 * A push of several GB takes many minutes, and a home connection or a busy
 * host drops out now and then. The runner's own retries give up after about
 * half a minute, so a step that cannot reach the other site waits on its
 * own instead: it tries again after 2, 4, 8… seconds (at most 30, or what
 * the other site's Retry-After asks), for up to MAX_OUTAGE seconds, and
 * only then fails the job. A refusal that cannot change by waiting (a wrong
 * key, a full disk, an incompatible version) fails the job at once.
 */
abstract class RemoteStep extends AbstractStep {

	/**
	 * Seconds without contact before the job fails.
	 */
	public const MAX_OUTAGE = 600;

	/**
	 * Job state key of the wait in progress.
	 */
	public const WAIT = 'remote_wait';

	/**
	 * Creates the step.
	 *
	 * @param JobStore      $store     Job storage.
	 * @param callable|null $transport Sends requests (default: the WordPress HTTP API); tests pass a fake.
	 */
	public function __construct( JobStore $store, private readonly mixed $transport = null ) {
		parent::__construct( $store );
	}

	/**
	 * Does the step's work, waiting out lost contact.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the other site refuses for good, or stays unreachable.
	 */
	final public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$wait = $job->state( self::WAIT ) ?? array();

		if ( isset( $wait['until'] ) ) {
			$pause = (float) $wait['until'] - microtime( true );

			if ( $pause > 0 ) {
				$fits = microtime( true ) + $pause <= $deadline;

				// A wait longer than this slice uses the slice up, so the
				// admin screen does not ask again and again in the meantime.
				usleep( (int) ( max( 0.0, $fits ? $pause : $deadline - microtime( true ) ) * 1000000 ) );

				if ( ! $fits ) {
					return StepResult::more( $this->progress( $job ), (string) ( $wait['message'] ?? '' ) );
				}
			}
		}

		try {
			$result = $this->work( $job, $deadline, $log );
		} catch ( RemoteException $e ) {
			return $this->lost( $job, $e, $log );
		}

		if ( array() !== $wait ) {
			$log->info( 'In touch with the other site again.' );
			$job->set_state( self::WAIT, array() );
		}

		return $result;
	}

	/**
	 * The step's own work.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws RemoteException When the other site cannot be reached or refuses.
	 */
	abstract protected function work( Job $job, float $deadline, Logger $log ): StepResult;

	/**
	 * Share of the step done, for messages while waiting.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		return 0.0;
	}

	/**
	 * A client for the job's connection, with the clock difference learned so far.
	 *
	 * @param Job $job Job.
	 * @throws FatalStepException When the connection has been removed.
	 */
	protected function client( Job $job ): Client {
		$key = Connections::key( (string) $job->option( 'connection', '' ) );

		if ( null === $key ) {
			throw new FatalStepException( 'The connection to the other site has been removed. Add it again on the Connections screen and start over.' );
		}

		$connect = $job->state( ConnectRemote::NAME ) ?? array();
		$offset  = (int) ( $job->state( 'remote_clock' )['offset'] ?? $connect['offset'] ?? 0 );

		return null === $this->transport ? new Client( $key, $offset ) : new Client( $key, $offset, $this->transport );
	}

	/**
	 * Keeps a clock difference the client learned, for the next requests.
	 *
	 * @param Job    $job    Job.
	 * @param Client $client Client.
	 */
	protected static function keep_clock( Job $job, Client $client ): void {
		$job->set_state( 'remote_clock', array( 'offset' => $client->offset() ) );
	}

	/**
	 * The other site's name for messages.
	 *
	 * @param Job $job Job.
	 */
	protected static function remote_name( Job $job ): string {
		$connect = $job->state( ConnectRemote::NAME ) ?? array();

		return (string) ( $connect['home'] ?? 'the other site' );
	}

	/**
	 * Schedules another try after lost contact, or fails the job.
	 *
	 * @param Job             $job Job.
	 * @param RemoteException $e   What went wrong.
	 * @param Logger          $log Log.
	 * @throws FatalStepException When waiting cannot help, or has gone on too long.
	 */
	private function lost( Job $job, RemoteException $e, Logger $log ): StepResult {
		if ( ! $e->retryable() ) {
			throw new FatalStepException( $e->getMessage() );
		}

		$wait = $job->state( self::WAIT ) ?? array();
		$now  = time();

		$since    = (int) ( $wait['since'] ?? $now );
		$attempts = (int) ( $wait['attempts'] ?? 0 ) + 1;

		if ( $now - $since >= self::MAX_OUTAGE ) {
			throw new FatalStepException( sprintf( 'Lost contact with %s for more than %d minutes. %s', self::remote_name( $job ), intdiv( self::MAX_OUTAGE, 60 ), $e->getMessage() ) );
		}

		$retry   = $e->data['retry_after'] ?? null;
		$delay   = is_int( $retry ) && $retry > 0 ? min( $retry, 300 ) : min( 30, 2 ** $attempts );
		$message = sprintf( 'Waiting for %s: %s Trying again in %d s.', self::remote_name( $job ), rtrim( $e->getMessage(), '.' ) . '.', $delay );

		$job->set_state(
			self::WAIT,
			array(
				'since'    => $since,
				'attempts' => $attempts,
				'until'    => microtime( true ) + $delay,
				'message'  => $message,
			)
		);
		$log->warning( $message );

		return StepResult::more( $this->progress( $job ), $message );
	}
}
