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
 * A step that throws is retried on the next tick. After MAX_ATTEMPTS
 * failures in a row the job fails, and every step that ran is asked to clean
 * up (for example, to drop temporary tables).
 */
final class Runner {

	public const MAX_ATTEMPTS = 3;

	private const CANCEL_FILE = 'cancel';

	private const LOG_FILE = 'log.txt';

	/**
	 * Set when a step that ends the request has just finished.
	 *
	 * @var bool
	 */
	private bool $end_request = false;

	/**
	 * Creates the runner.
	 *
	 * @param JobStore                     $store Job storage.
	 * @param array<string, StepInterface> $steps Steps by name.
	 * @param Lock                         $lock  Lock shared by all ticks.
	 */
	public function __construct(
		private readonly JobStore $store,
		private readonly array $steps,
		private readonly Lock $lock
	) {}

	/**
	 * Works on a job for one slice.
	 *
	 * @param string     $id       Job ID.
	 * @param float|null $deadline When to stop (default: Limits::deadline()).
	 * @throws JobBusyException When another request is working on jobs right now; loading or saving may also throw JobException.
	 */
	public function tick( string $id, ?float $deadline = null ): Job {
		if ( ! $this->lock->acquire() ) {
			throw new JobBusyException( 'Another request is working on this job. Try again in a moment.' );
		}

		try {
			$job = $this->store->load( $id );
			$log = $this->log( $id );

			if ( $job->is_finished() ) {
				return $job;
			}

			if ( $this->cancel_requested( $id ) ) {
				return $this->stop( $job, $log, true, '' );
			}

			if ( Job::QUEUED === $job->status() ) {
				$job->start();
				$log->info( sprintf( 'Started %s job %s.', $job->type(), $job->id() ) );
			}

			$deadline          = $deadline ?? Limits::deadline();
			$this->end_request = false;

			do {
				$job = $this->slice( $job, $deadline, $log );
				$this->store->save( $job );

				if ( ! $job->is_finished() && $this->cancel_requested( $id ) ) {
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
	 * job), waits for it instead of giving up.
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
		}
	}

	/**
	 * Cancels a job. If a tick is running right now, it stops at its next save.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the job cannot be loaded or saved.
	 */
	public function cancel( string $id ): Job {
		$job = $this->store->load( $id );

		if ( $job->is_finished() ) {
			return $job;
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
	 * Runs the current step once and records the outcome.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	private function slice( Job $job, float $deadline, Logger $log ): Job {
		$name = $job->current_step();

		if ( null === $name ) {
			$job->advance();
			return $job;
		}

		$step = $this->steps[ $name ] ?? null;

		if ( null === $step ) {
			return $this->stop( $job, $log, false, sprintf( 'This version of Zipline cannot run the step "%s".', $name ) );
		}

		try {
			$result = $step->run( $job, $deadline, $log );
		} catch ( \Throwable $e ) {
			$attempts = $job->record_failure( $e->getMessage() );
			$log->error( sprintf( '%s failed (attempt %d of %d): %s', $name, $attempts, self::MAX_ATTEMPTS, $e->getMessage() ) );

			return $attempts >= self::MAX_ATTEMPTS ? $this->stop( $job, $log, false, $e->getMessage() ) : $job;
		}

		$job->report( $result->progress, $result->message );

		if ( $result->done ) {
			$log->info( sprintf( '%s: %s', $name, $result->message ) );
			$job->advance();
			$this->end_request = $step instanceof EndsRequest;

			if ( Job::DONE === $job->status() ) {
				$log->info( 'Job finished.' );
			}
		}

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
				$log->warning( sprintf( 'Cleaning up after %s failed: %s', $step->name(), $e->getMessage() ) );
			}
		}

		if ( $cancelled ) {
			$job->cancel();
			$log->info( 'Job cancelled.' );
		} else {
			$job->fail( $error );
			$log->error( 'Job failed: ' . $error );
		}

		$this->store->save( $job );

		return $job;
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
}
