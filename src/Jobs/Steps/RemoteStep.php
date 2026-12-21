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
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Client;
use Zipline\Remote\Connections;
use Zipline\Remote\RemoteException;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
	 * Seconds kept free at the end of this tick around a remote tick.
	 */
	private const MARGIN = 3;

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
			$log->info( __( 'In touch with the other site again.', 'zipline' ) );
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
			throw new FatalStepException( __( 'The connection to the other site has been removed. Add it again on the Connections screen and start over.', 'zipline' ) );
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
	 * Drives a job on the other site, one remote tick at a time, until it
	 * stops or this tick's deadline. Each remote tick is asked to end in time
	 * for this tick to end by its own deadline; at least one is made. The
	 * remote job's status, progress, message, result and error are saved in
	 * the step's state after every tick, and returned.
	 *
	 * @param Job    $job      Job.
	 * @param Client $client   Client.
	 * @param string $key      Step state key.
	 * @param string $id       Remote job id.
	 * @param float  $deadline This tick's deadline.
	 * @return array{job: string, status: string, progress: float, message: string, result: array<string, mixed>, error: string}
	 * @throws RemoteException When the other site cannot be reached or refuses.
	 */
	protected function follow( Job $job, Client $client, string $key, string $id, float $deadline ): array {
		$slice = max( 1, (int) ( $job->state( ConnectRemote::NAME )['slice_seconds'] ?? 15 ) );
		$state = null;

		do {
			$seconds = max( 1, min( $slice, (int) floor( $deadline - microtime( true ) ) - self::MARGIN ) );

			try {
				$remote = $client->call( 'POST', '/remote/jobs/' . $id . '/tick', array( 'seconds' => $seconds ), null, $seconds + 120 );
			} catch ( RemoteException $e ) {
				if ( 'zipline_job_busy' !== $e->error ) {
					throw $e;
				}

				// Still working on an earlier tick (one this side stopped waiting for).
				$remote = $client->call( 'GET', '/remote/jobs/' . $id );
				sleep( 1 );
			}

			$state = array(
				'job'      => $id,
				'status'   => (string) ( $remote['status'] ?? '' ),
				'progress' => (float) ( $remote['progress'] ?? 0 ),
				'message'  => (string) ( $remote['message'] ?? '' ),
				'result'   => is_array( $remote['result'] ?? null ) ? $remote['result'] : array(),
				'error'    => is_string( $remote['error'] ?? null ) ? $remote['error'] : '',
			);
			$job->set_state( $key, $state );
		} while ( ! in_array( $state['status'], array( 'done', 'failed', 'cancelled' ), true ) && $deadline - microtime( true ) >= 1 + self::MARGIN );

		return $state;
	}

	/**
	 * Cancels the other site's job when this one stops before it ends.
	 *
	 * @param Job    $job  Job.
	 * @param string $key  Step state key holding the remote job.
	 * @param string $what The remote job's type, for the log ("import").
	 * @param Logger $log  Log.
	 */
	protected function cancel_remote( Job $job, string $key, string $what, Logger $log ): void {
		$state = $job->state( $key );

		if ( null === $state || ! is_string( $state['job'] ?? null ) || in_array( $state['status'] ?? '', array( 'done', 'failed', 'cancelled' ), true ) ) {
			return;
		}

		try {
			$this->client( $job )->call( 'POST', '/remote/jobs/' . $state['job'] . '/cancel', array(), null, 30 );
			$log->info(
				sprintf(
					/* translators: 1: the other site's address, 2: job type, such as import or export. */
					__( 'Asked %1$s to cancel its %2$s.', 'zipline' ),
					self::remote_name( $job ),
					Pipelines::label( $what )
				)
			);
		} catch ( \Throwable $e ) {
			$log->warning(
				sprintf(
					/* translators: 1: job type, such as import or export, 2: the other site's address, 3: what went wrong, as a sentence. */
					__( 'Could not cancel the %1$s on %2$s: %3$s Cancel it there.', 'zipline' ),
					Pipelines::label( $what ),
					self::remote_name( $job ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * The other site's address for messages: its home URL once the handshake
	 * has told it, before that the host in the connection key.
	 *
	 * @param Job $job Job.
	 */
	protected static function remote_name( Job $job ): string {
		$home = self::remote_home( $job );

		if ( null !== $home ) {
			return $home;
		}

		$key = Connections::key( (string) $job->option( 'connection', '' ) );

		return null === $key ? '' : (string) wp_parse_url( $key->api, PHP_URL_HOST );
	}

	/**
	 * The other site's home URL, once the handshake has told it.
	 *
	 * @param Job $job Job.
	 */
	protected static function remote_home( Job $job ): ?string {
		$connect = $job->state( ConnectRemote::NAME ) ?? array();

		return isset( $connect['home'] ) ? (string) $connect['home'] : null;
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
			throw new FatalStepException( self::lost_message( $job, $e ) );
		}

		$retry  = $e->data['retry_after'] ?? null;
		$delay  = is_int( $retry ) && $retry > 0 ? min( $retry, 300 ) : min( 30, 2 ** $attempts );
		$home   = self::remote_home( $job );
		$reason = rtrim( $e->getMessage(), '.' ) . '.';

		$message = null === $home
			? sprintf(
				/* translators: 1: what went wrong, as a sentence, 2: number of seconds. */
				__( 'Waiting for the other site: %1$s Trying again in %2$d s.', 'zipline' ),
				$reason,
				$delay
			)
			: sprintf(
				/* translators: 1: the other site's address, 2: what went wrong, as a sentence, 3: number of seconds. */
				__( 'Waiting for %1$s: %2$s Trying again in %3$d s.', 'zipline' ),
				$home,
				$reason,
				$delay
			);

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

	/**
	 * Why the job fails after MAX_OUTAGE seconds without contact.
	 *
	 * @param Job             $job Job.
	 * @param RemoteException $e   The last thing that went wrong.
	 */
	private static function lost_message( Job $job, RemoteException $e ): string {
		$home    = self::remote_home( $job );
		$minutes = intdiv( self::MAX_OUTAGE, 60 );

		if ( null === $home ) {
			return sprintf(
				/* translators: 1: number of minutes, 2: what went wrong, as a sentence. */
				_n( 'Lost contact with the other site for more than %1$d minute. %2$s', 'Lost contact with the other site for more than %1$d minutes. %2$s', $minutes, 'zipline' ),
				$minutes,
				$e->getMessage()
			);
		}

		return sprintf(
			/* translators: 1: the other site's address, 2: number of minutes, 3: what went wrong, as a sentence. */
			_n( 'Lost contact with %1$s for more than %2$d minute. %3$s', 'Lost contact with %1$s for more than %2$d minutes. %3$s', $minutes, 'zipline' ),
			$home,
			$minutes,
			$e->getMessage()
		);
	}
}
