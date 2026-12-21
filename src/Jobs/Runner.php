<?php
/**
 * Runs jobs in time-boxed slices, one request at a time.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

use Zipline\Support\Limits;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Drives a job's steps.
 *
 * The admin screen calls tick() over and over (each call is one HTTP
 * request); WP-CLI calls run(), which ticks until the job finishes. A tick
 * holds an exclusive lock, works until its deadline or until memory runs
 * high, and saves the job after every slice, so a killed request loses at
 * most the slice in progress.
 *
 * A step marked EndsRequest (the table swap) ends the tick when it
 * finishes, so the steps after it run in a request that loads the new site.
 *
 * When a slice goes wrong, the step is tried again, up to MAX_ATTEMPTS
 * times in a row, after a pause that doubles each time (2, 4, 8, 16
 * seconds). Each failure also halves the job's pace: later slices get less
 * time and steps read fewer rows at once. Going wrong means one of:
 *
 * - The step threw. A FatalStepException fails the job at once instead.
 * - The request died during the slice: PHP hit its time or memory limit, or
 *   the server killed or restarted it. Nothing can be caught then, so each
 *   slice is marked in the job file before it starts and unmarked after; the
 *   next tick finds the mark. A shutdown function records PHP's fatal error,
 *   when there is one, to explain what happened.
 *
 * After the last attempt the job fails, and every step that ran is asked to
 * clean up (for example, to drop temporary tables).
 */
final class Runner {

	public const MAX_ATTEMPTS = 5;

	/**
	 * Pause before the first retry, in seconds; it doubles for each one after.
	 */
	public const BACKOFF_SECONDS = 2.0;

	private const MAX_BACKOFF_SECONDS = 30.0;

	private const CANCEL_FILE = 'cancel';

	private const LOG_FILE = 'log.txt';

	/**
	 * Where the shutdown function writes PHP's fatal error.
	 */
	private const CRASH_FILE = 'crash.txt';

	/**
	 * Memory set aside so the shutdown function can run after PHP runs out.
	 */
	private const RESERVE_BYTES = 262144;

	/**
	 * Crash file of the slice running in this process right now, if any.
	 *
	 * @var string|null
	 */
	private static ?string $in_flight = null;

	/**
	 * Whether the shutdown function is registered.
	 *
	 * @var bool
	 */
	private static bool $watching = false;

	/**
	 * Set when a step that ends the request has just finished.
	 *
	 * @var bool
	 */
	private bool $end_request = false;

	/**
	 * Creates the runner.
	 *
	 * @param JobStore                     $store   Job storage.
	 * @param array<string, StepInterface> $steps   Steps by name.
	 * @param Lock                         $lock    Lock shared by all ticks.
	 * @param float                        $backoff Pause before the first retry, in seconds.
	 */
	public function __construct(
		private readonly JobStore $store,
		private readonly array $steps,
		private readonly Lock $lock,
		private readonly float $backoff = self::BACKOFF_SECONDS
	) {}

	/**
	 * Works on a job for one slice.
	 *
	 * Returns at once, without working, while the job waits to retry a
	 * failed step (see Job::retry_in()).
	 *
	 * @param string     $id       Job ID.
	 * @param float|null $deadline When to stop (default: Limits::deadline()).
	 * @throws JobBusyException When another request is working on jobs right now; loading or saving may also throw JobException.
	 */
	public function tick( string $id, ?float $deadline = null ): Job {
		if ( ! $this->lock->acquire() ) {
			throw new JobBusyException( __( 'Another request is working on this job. Try again in a moment.', 'zipline' ) );
		}

		try {
			$job = $this->store->load( $id );
			$log = $this->log( $id );

			if ( $job->is_finished() ) {
				return $job;
			}

			if ( $this->cancel_requested( $id ) && ! $this->too_late_to_cancel( $job, $log ) ) {
				return $this->stop( $job, $log, true, '' );
			}

			if ( Job::QUEUED === $job->status() ) {
				$job->start();
				$log->info(
					sprintf(
						/* translators: 1: job type, such as export or pull, 2: job ID. */
						__( 'Started %1$s job %2$s.', 'zipline' ),
						Pipelines::label( $job->type() ),
						$job->id()
					)
				);
			}

			// The lock is free, so whichever request marked this slice is gone.
			if ( null !== $job->interrupted() ) {
				$job = $this->recover( $job, $log );
				$this->store->save( $job );
			}

			if ( $job->is_finished() || $job->retry_in() > 0 ) {
				return $job;
			}

			$deadline          = self::paced( $deadline ?? Limits::deadline(), $job->pace() );
			$this->end_request = false;

			do {
				$job = $this->slice( $job, $deadline, $log );
				$this->store->save( $job );
				self::free_memory();

				if ( ! $job->is_finished() && $this->cancel_requested( $id ) && ! $this->too_late_to_cancel( $job, $log ) ) {
					return $this->stop( $job, $log, true, '' );
				}
			} while ( ! $job->is_finished() && ! $this->end_request && Job::RUNNING === $job->status() && 0 === $job->attempts() && microtime( true ) < $deadline && ! Limits::memory_exhausted() );

			return $job;
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * Ticks until the job finishes (for WP-CLI, which has no request timeout).
	 * When another request holds the lock (the admin screen driving the same
	 * job), waits for it instead of giving up; when a step failed, waits out
	 * the pause before trying it again.
	 *
	 * @param string        $id          Job ID.
	 * @param callable|null $on_progress Called with the job after every tick.
	 * @param callable|null $on_busy     Called each time it has to wait for the lock.
	 * @phpstan-param (callable(Job): void)|null $on_progress
	 * @phpstan-param (callable(): void)|null $on_busy
	 * @throws JobException When the job cannot be loaded or saved.
	 */
	public function run( string $id, ?callable $on_progress = null, ?callable $on_busy = null ): Job {
		while ( true ) {
			try {
				$job = $this->tick( $id, microtime( true ) + Limits::MAX_SLICE_SECONDS );
			} catch ( JobBusyException $e ) {
				if ( null !== $on_busy ) {
					$on_busy();
				}
				sleep( 1 );
				continue;
			}

			// The admin screen starts a new request here; one process must at
			// least forget what it cached about the old database.
			if ( $this->end_request && function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}

			if ( null !== $on_progress ) {
				$on_progress( $job );
			}

			if ( $job->is_finished() ) {
				return $job;
			}

			$wait = $job->retry_in();

			if ( $wait > 0 ) {
				usleep( (int) ceil( $wait * 1000000 ) );
			}
		}
	}

	/**
	 * Cancels a job. If a tick is running right now, it stops at its next save.
	 *
	 * @param string $id Job ID.
	 * @throws JobCommittedException When the job has begun a step it cannot back out of; loading or saving the job may also throw JobException.
	 */
	public function cancel( string $id ): Job {
		$job = $this->store->load( $id );

		if ( $job->is_finished() ) {
			return $job;
		}

		if ( $this->committed( $job ) ) {
			throw new JobCommittedException( __( 'The imported database is already live, so this job can no longer be cancelled. It finishes in a moment; undo it afterwards with a rollback.', 'zipline' ) );
		}

		touch( $this->store->path( $id, self::CANCEL_FILE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Private storage folder.

		if ( ! $this->lock->acquire() ) {
			return $job;
		}

		try {
			return $this->stop( $this->store->load( $id ), $this->log( $id ), true, '' );
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * The job's log.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the ID is invalid.
	 */
	public function log( string $id ): Logger {
		return new Logger( $this->store->path( $id, self::LOG_FILE ) );
	}

	/**
	 * Explains PHP's fatal error (as error_get_last() gave it) for people.
	 *
	 * @param string $fatal The error message; empty when PHP recorded none.
	 */
	public static function crash_reason( string $fatal ): string {
		if ( 1 === preg_match( '/Allowed memory size of (\d+) bytes exhausted/', $fatal, $match ) ) {
			return sprintf(
				/* translators: %d: PHP's memory_limit in megabytes. */
				__( 'PHP ran out of memory (memory_limit is %dM).', 'zipline' ),
				intdiv( (int) $match[1], 1048576 )
			);
		}

		if ( 1 === preg_match( '/Maximum execution time of (\d+) seconds? exceeded/', $fatal, $match ) ) {
			return sprintf(
				/* translators: %d: PHP's max_execution_time in seconds. */
				_n( 'PHP’s time limit stopped the request (max_execution_time is %d second).', 'PHP’s time limit stopped the request (max_execution_time is %d seconds).', (int) $match[1], 'zipline' ),
				(int) $match[1]
			);
		}

		$line = trim( (string) strtok( trim( $fatal ), "\n" ) );

		if ( '' !== $line ) {
			return sprintf(
				/* translators: %s: PHP's error message, in English. */
				__( 'PHP stopped with an error: %s', 'zipline' ),
				self::sentence( mb_strimwidth( $line, 0, 300, '…' ) )
			);
		}

		return __( 'The server stopped the request before the step could save its progress (a time or memory limit, or a restart).', 'zipline' );
	}

	/**
	 * Runs the current step once and records the outcome.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws JobException When the job cannot be saved.
	 */
	private function slice( Job $job, float $deadline, Logger $log ): Job {
		$name = $job->current_step();

		if ( null === $name ) {
			$job->advance();
			return $job;
		}

		$step = $this->steps[ $name ] ?? null;

		if ( null === $step ) {
			return $this->stop(
				$job,
				$log,
				false,
				sprintf(
					/* translators: %s: step name. */
					__( 'This version of Zipline cannot run the step "%s".', 'zipline' ),
					$name
				)
			);
		}

		$job->begin_slice();
		$this->store->save( $job );
		$this->watch( $this->store->path( $job->id(), self::CRASH_FILE ) );

		try {
			$result = $step->run( $job, $deadline, $log );
		} catch ( FatalStepException $e ) {
			$job->end_slice();
			$log->error(
				sprintf(
					/* translators: 1: step name, such as archive, 2: what went wrong. */
					__( '%1$s failed: %2$s', 'zipline' ),
					$name,
					$e->getMessage()
				)
			);

			return $this->stop( $job, $log, false, $e->getMessage() );
		} catch ( \Throwable $e ) {
			$job->end_slice();

			return $this->failed( $job, $log, $name, $e->getMessage(), false );
		} finally {
			self::$in_flight = null;
		}

		$job->end_slice();
		$job->report( $result->progress, $result->message );

		if ( $result->done ) {
			$log->info(
				sprintf(
					/* translators: 1: step name, such as archive, 2: what the step did. */
					__( '%1$s: %2$s', 'zipline' ),
					$name,
					$result->message
				)
			);
			$job->advance();
			$this->end_request = $step instanceof EndsRequest;

			if ( Job::DONE === $job->status() ) {
				$log->info( __( 'Job finished.', 'zipline' ) );
			}
		}

		return $job;
	}

	/**
	 * Counts a slice whose request died as a failed attempt.
	 *
	 * @param Job    $job Job with a slice still marked.
	 * @param Logger $log Log.
	 * @throws JobException When the job cannot be saved.
	 */
	private function recover( Job $job, Logger $log ): Job {
		$step  = (string) $job->interrupted();
		$file  = $this->store->path( $job->id(), self::CRASH_FILE );
		$fatal = '';

		if ( is_file( $file ) ) {
			$fatal = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Private storage folder.
		}

		$job->end_slice();

		return $this->failed( $job, $log, $step, self::crash_reason( $fatal ), true );
	}

	/**
	 * Records a failed attempt: schedules a retry, or fails the job after the last one.
	 *
	 * @param Job    $job     Job.
	 * @param Logger $log     Log.
	 * @param string $step    Step name.
	 * @param string $reason  What went wrong.
	 * @param bool   $crashed Whether the request died (otherwise the step threw).
	 * @throws JobException When the job cannot be saved.
	 */
	private function failed( Job $job, Logger $log, string $step, string $reason, bool $crashed ): Job {
		$attempt = $job->attempts() + 1;
		$delay   = min( self::MAX_BACKOFF_SECONDS, $this->backoff * 2 ** ( $attempt - 1 ) );

		$job->record_failure( $reason, $delay );

		if ( $attempt >= self::MAX_ATTEMPTS ) {
			$log->error(
				$crashed
					? sprintf(
						/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong. */
						__( '%1$s was interrupted (attempt %2$d of %3$d): %4$s', 'zipline' ),
						$step,
						$attempt,
						self::MAX_ATTEMPTS,
						$reason
					)
					: sprintf(
						/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong. */
						__( '%1$s failed (attempt %2$d of %3$d): %4$s', 'zipline' ),
						$step,
						$attempt,
						self::MAX_ATTEMPTS,
						$reason
					)
			);

			$error = $crashed
				? sprintf(
					/* translators: 1: number of attempts, 2: step name, such as archive, 3: why the server stopped, as a sentence. */
					__( 'The server stopped Zipline’s requests %1$d times in a row during the %2$s step, even with smaller batches. %3$s Ask your host to raise PHP’s memory_limit or max_execution_time, or run the migration with WP-CLI (wp zipline), which has no time limit.', 'zipline' ),
					$attempt,
					$step,
					self::sentence( $reason )
				)
				: $reason;

			return $this->stop( $job, $log, false, $error );
		}

		$seconds = round( $delay, 1 );
		$args    = array( $step, $attempt, self::MAX_ATTEMPTS, self::sentence( $reason ), number_format_i18n( $seconds, fmod( $seconds, 1.0 ) > 0 ? 1 : 0 ) );

		if ( $crashed && $delay > 0 ) {
			/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong, as a sentence, 5: number of seconds. */
			$message = __( '%1$s was interrupted (attempt %2$d of %3$d): %4$s Trying again in %5$s s with smaller batches.', 'zipline' );
		} elseif ( $crashed ) {
			/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong, as a sentence. */
			$message = __( '%1$s was interrupted (attempt %2$d of %3$d): %4$s Trying again with smaller batches.', 'zipline' );
		} elseif ( $delay > 0 ) {
			/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong, as a sentence, 5: number of seconds. */
			$message = __( '%1$s failed (attempt %2$d of %3$d): %4$s Trying again in %5$s s with smaller batches.', 'zipline' );
		} else {
			/* translators: 1: step name, such as archive, 2: attempt number, 3: number of attempts allowed, 4: what went wrong, as a sentence. */
			$message = __( '%1$s failed (attempt %2$d of %3$d): %4$s Trying again with smaller batches.', 'zipline' );
		}

		$log->warning( vsprintf( $message, $args ) );

		return $job;
	}

	/**
	 * Fails or cancels a job, cleaning up after every step that ran (last first).
	 *
	 * @param Job    $job       Job.
	 * @param Logger $log       Log.
	 * @param bool   $cancelled Whether the user cancelled (otherwise it failed).
	 * @param string $error     Error message when failing.
	 * @throws JobException When the job cannot be saved.
	 */
	private function stop( Job $job, Logger $log, bool $cancelled, string $error ): Job {
		for ( $index = min( $job->step_index(), count( $job->steps() ) - 1 ); $index >= 0; $index-- ) {
			$step = $this->steps[ $job->steps()[ $index ] ] ?? null;

			if ( null === $step ) {
				continue;
			}

			try {
				$step->cleanup( $job, $log );
			} catch ( \Throwable $e ) {
				$log->warning(
					sprintf(
						/* translators: 1: step name, such as archive, 2: what went wrong. */
						__( 'Cleaning up after %1$s failed: %2$s', 'zipline' ),
						$step->name(),
						$e->getMessage()
					)
				);
			}
		}

		if ( $cancelled ) {
			$job->cancel();
			$log->info( __( 'Job cancelled.', 'zipline' ) );
		} else {
			$job->fail( $error );
			$log->error(
				sprintf(
					/* translators: %s: what went wrong. */
					__( 'Job failed: %s', 'zipline' ),
					$error
				)
			);
		}

		$this->store->save( $job );

		return $job;
	}

	/**
	 * Whether the job has begun a step it cannot back out of.
	 *
	 * @param Job $job Job.
	 */
	private function committed( Job $job ): bool {
		foreach ( $job->steps() as $name ) {
			$step = $this->steps[ $name ] ?? null;

			if ( $step instanceof PointOfNoReturn && $step->reached( $job ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * When a cancel arrived too late (see PointOfNoReturn), drops it and says
	 * so; the job then carries on to its end.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 * @return bool Whether it was too late.
	 */
	private function too_late_to_cancel( Job $job, Logger $log ): bool {
		if ( ! $this->committed( $job ) ) {
			return false;
		}

		wp_delete_file( $this->store->path( $job->id(), self::CANCEL_FILE ) );
		$log->warning( __( 'Too late to cancel: the imported database is already live. Finishing the job.', 'zipline' ) );

		return true;
	}

	/**
	 * Whether the user asked to cancel the job (the answer can change between calls).
	 *
	 * @param string $id Job ID.
	 * @phpstan-impure
	 */
	private function cancel_requested( string $id ): bool {
		return is_file( $this->store->path( $id, self::CANCEL_FILE ) );
	}

	/**
	 * Shortens the time left before a deadline to the job's pace.
	 *
	 * @param float $deadline Deadline.
	 * @param float $pace     Share of the time to use, 0 to 1.
	 */
	private static function paced( float $deadline, float $pace ): float {
		$now = microtime( true );

		return $pace < 1.0 && $deadline > $now ? $now + ( $deadline - $now ) * $pace : $deadline;
	}

	/**
	 * Starts recording PHP's fatal error, if one ends this process before the
	 * slice does, to the given file. The recorder is set up once per process,
	 * with a little memory set aside for it to run in.
	 *
	 * It runs from a shutdown function and, in WordPress, from the fatal
	 * error handler's message filter: that handler is registered before any
	 * plugin and ends the request with wp_die(), so shutdown functions
	 * registered later never run there.
	 *
	 * @param string $crash_file Crash file of the job.
	 */
	private function watch( string $crash_file ): void {
		self::$in_flight = $crash_file;

		if ( self::$watching ) {
			return;
		}

		self::$watching = true;
		$reserve        = str_repeat( ' ', self::RESERVE_BYTES );

		$record = static function ( mixed $error ) use ( &$reserve ): void {
			$reserve = null; // Frees the memory set aside, for the work below.
			$file    = self::$in_flight;
			$fatal   = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_PARSE;

			if ( null === $file || ! is_array( $error ) || 0 === ( (int) ( $error['type'] ?? 0 ) & $fatal ) ) {
				return;
			}

			self::$in_flight = null;
			file_put_contents( $file, (string) ( $error['message'] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder; WordPress may be half shut down.
		};

		register_shutdown_function( static fn() => $record( error_get_last() ) );

		if ( function_exists( 'add_filter' ) ) {
			add_filter(
				'wp_php_error_message',
				static function ( $message, $error ) use ( $record ) {
					$record( $error );

					return $message;
				},
				10,
				2
			);
		}
	}

	/**
	 * Lets go of memory that piles up between slices: the queries $wpdb keeps
	 * when SAVEQUERIES is on (every INSERT of the import, in full) and
	 * unreachable cycles.
	 */
	private static function free_memory(): void {
		global $wpdb;

		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && is_object( $wpdb ) && property_exists( $wpdb, 'queries' ) ) {
			$wpdb->queries = array();
		}

		gc_collect_cycles();
	}

	/**
	 * Ends a message with a full stop if it has no closing punctuation.
	 *
	 * @param string $text Message.
	 */
	private static function sentence( string $text ): string {
		$text = rtrim( $text );

		return '' === $text || 1 === preg_match( '/[.!?…]$/u', $text ) ? $text : $text . '.';
	}
}
