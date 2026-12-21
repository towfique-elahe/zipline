<?php
/**
 * Jobs: storage, runner, retries, cancellation, locks and limits.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobBusyException;
use Zipline\Jobs\JobCommittedException;
use Zipline\Jobs\JobException;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Lock;
use Zipline\Jobs\Runner;
use Zipline\Jobs\StepInterface;
use Zipline\Support\Limits;
use Zipline\Tests\Support\CommittingStep;
use Zipline\Tests\Support\CountingStep;
use Zipline\Tests\Support\EndingStep;
use Zipline\Tests\Support\FatalStep;

/**
 * Job, JobStore, Runner, Lock, Limits and Logger.
 */
final class JobsTest extends TestCase {

	/**
	 * Jobs folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Store.
	 *
	 * @var JobStore
	 */
	private JobStore $store;

	/**
	 * Creates an empty jobs folder.
	 */
	protected function setUp(): void {
		$this->dir   = sys_get_temp_dir() . '/zipline-jobs-' . bin2hex( random_bytes( 4 ) );
		$this->store = new JobStore( $this->dir );
		mkdir( $this->dir, 0755, true );
	}

	/**
	 * Removes the jobs folder.
	 */
	protected function tearDown(): void {
		foreach ( $this->store->all() as $job ) {
			$this->store->delete( $job->id() );
		}
		foreach ( (array) glob( $this->dir . '/{,.}*', GLOB_BRACE ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		rmdir( $this->dir );
	}

	/**
	 * Steps run in order, in slices, until the job is done; progress only grows and the log records it.
	 */
	public function test_runs_steps_to_completion(): void {
		$runner          = $this->runner( array( new CountingStep( 'scan', 3 ), new CountingStep( 'pack', 4, 2 ) ) );
		[ $job, $token ] = $this->store->create( 'export', array( 'scan', 'pack' ), array( 'note' => 'x' ) );

		$this->assertSame( Job::QUEUED, $job->status() );
		$this->assertMatchesRegularExpression( Job::ID_PATTERN, $job->id() );
		$this->assertTrue( $job->verify_token( $token ) );
		$this->assertFalse( $job->verify_token( 'nope' ) );

		$progress = array();
		$ticks    = 0;
		do {
			$job        = $runner->tick( $job->id(), 0.0 );
			$progress[] = $job->progress();
			++$ticks;
		} while ( ! $job->is_finished() );

		$this->assertSame( Job::DONE, $job->status() );
		$this->assertSame( 5, $ticks, '3 scan slices and 2 pack slices.' );
		$this->assertSame( $progress, array_values( array_unique( $progress ) ) );
		$this->assertSame( 1.0, end( $progress ) );
		$this->assertSame(
			array(
				'n'        => 4,
				'failures' => 0,
			),
			$this->store->load( $job->id() )->state( 'pack' )
		);
		$this->assertSame( 'x', $job->option( 'note' ) );

		$log = implode( "\n", $runner->log( $job->id() )->tail() );
		$this->assertStringContainsString( 'INFO     Started export job', $log );
		$this->assertStringContainsString( 'scan: counted to 3', $log );
		$this->assertStringContainsString( 'Job finished.', $log );
		$this->assertSame( array(), glob( $this->store->dir( $job->id() ) . '/*.tmp' ), 'Saves leave no temporary files.' );
	}

	/**
	 * With time left, one tick runs many slices.
	 */
	public function test_tick_uses_its_time(): void {
		$runner  = $this->runner( array( new CountingStep( 'scan', 50 ) ) );
		[ $job ] = $this->store->create( 'export', array( 'scan' ) );

		$this->assertSame( Job::DONE, $runner->tick( $job->id(), microtime( true ) + 30 )->status() );
	}

	/**
	 * After a step that ends the request, the tick stops even with time left,
	 * and the next tick carries on.
	 */
	public function test_tick_stops_after_a_step_that_ends_the_request(): void {
		$runner  = $this->runner( array( new CountingStep( 'files', 1 ), new EndingStep( 'swap' ), new CountingStep( 'finish', 1 ) ) );
		[ $job ] = $this->store->create( 'import', array( 'files', 'swap', 'finish' ) );

		$job = $runner->tick( $job->id(), microtime( true ) + 30 );
		$this->assertSame( Job::RUNNING, $job->status() );
		$this->assertSame( 'finish', $job->current_step() );

		$this->assertSame( Job::DONE, $runner->tick( $job->id(), microtime( true ) + 30 )->status() );
	}

	/**
	 * Only one job may be active.
	 */
	public function test_one_active_job(): void {
		$runner  = $this->runner( array( new CountingStep( 'scan', 1 ) ) );
		[ $job ] = $this->store->create( 'export', array( 'scan' ) );

		try {
			$this->store->create( 'import', array( 'scan' ) );
			$this->fail( 'Expected a refusal.' );
		} catch ( JobException $e ) {
			$this->assertStringContainsString( 'Another export is still in progress', $e->getMessage() );
		}

		$runner->run( $job->id() );
		$this->assertInstanceOf( Job::class, $this->store->create( 'import', array( 'scan' ) )[0] );
	}

	/**
	 * A failing step is retried at a slower pace; after five failures in a row
	 * the job fails and steps clean up.
	 */
	public function test_retries_then_fails(): void {
		$flaky  = new CountingStep( 'flaky', 1, 1, 2 );
		$runner = $this->runner( array( $flaky ) );
		[ $ok ] = $this->store->create( 'export', array( 'flaky' ) );

		$this->assertSame( Job::RUNNING, $runner->tick( $ok->id() )->status() );
		$this->assertSame( 1, $this->store->load( $ok->id() )->attempts() );
		$this->assertSame( 0.5, $this->store->load( $ok->id() )->pace() );
		$this->assertSame( Job::DONE, $runner->run( $ok->id() )->status() );
		$this->assertSame( 0.25, $this->store->load( $ok->id() )->pace(), 'The pace stays low after the step recovers.' );
		$this->assertStringContainsString( 'flaky failed (attempt 1 of 5): flaky boom 1. Trying again with smaller batches.', implode( "\n", $runner->log( $ok->id() )->tail() ) );

		$first   = new CountingStep( 'first', 1 );
		$broken  = new CountingStep( 'broken', 1, 1, 99 );
		$runner  = $this->runner( array( $first, $broken ) );
		[ $job ] = $this->store->create( 'import', array( 'first', 'broken' ) );
		$job     = $runner->run( $job->id() );

		$this->assertSame( Job::FAILED, $job->status() );
		$this->assertSame( 'broken boom 5', $job->error() );
		$this->assertSame( Job::MIN_PACE, $job->pace() );
		$this->assertNull( $job->summary()['retry'], 'A failed job waits for nothing.' );
		$this->assertSame( 1, $first->cleanups );
		$this->assertSame( 1, $broken->cleanups );
		$this->assertStringContainsString( 'ERROR    broken failed (attempt 5 of 5)', implode( "\n", $runner->log( $job->id() )->tail() ) );
	}

	/**
	 * After a failure the job waits before trying again, twice as long each
	 * time; ticks in between do no work, and run() waits it out.
	 */
	public function test_backs_off_between_attempts(): void {
		$flaky   = new CountingStep( 'flaky', 1, 1, 2 );
		[ $job ] = $this->store->create( 'export', array( 'flaky' ) );
		$slow    = $this->runner( array( $flaky ), 20.0 );

		$job = $slow->tick( $job->id() );
		$this->assertSame(
			array(
				'attempt' => 1,
				'of'      => Runner::MAX_ATTEMPTS,
				'in'      => 20,
			),
			$job->summary()['retry']
		);
		$this->assertStringContainsString( 'Trying again in 20 s with smaller batches.', implode( "\n", $slow->log( $job->id() )->tail() ) );

		$job = $slow->tick( $job->id() );
		$this->assertSame( 1, $job->attempts(), 'A tick during the pause does not run the step.' );
		$this->assertSame( 1, $job->state( 'flaky' )['failures'] ?? null );

		$this->store->delete( $job->id() );
		[ $fast ] = $this->store->create( 'import', array( 'flaky' ) );
		$started  = microtime( true );
		$fast     = $this->runner( array( new CountingStep( 'flaky', 1, 1, 2 ) ), 0.1 )->run( $fast->id() );

		$this->assertSame( Job::DONE, $fast->status() );
		$this->assertGreaterThanOrEqual( 0.3, microtime( true ) - $started, 'Waited 0.1 s, then 0.2 s.' );
		$this->assertNull( $fast->summary()['retry'] );
	}

	/**
	 * A FatalStepException fails the job at once: retrying cannot help.
	 */
	public function test_fatal_step_errors_are_not_retried(): void {
		$fatal   = new FatalStep( 'validate' );
		$runner  = $this->runner( array( $fatal ) );
		[ $job ] = $this->store->create( 'import', array( 'validate' ) );

		$job = $runner->tick( $job->id() );

		$this->assertSame( Job::FAILED, $job->status() );
		$this->assertSame( 'The archive has no database.', $job->error() );
		$this->assertSame( 1, $fatal->runs );
		$this->assertSame( 1, $fatal->cleanups );
	}

	/**
	 * A slice whose request died (its mark is still in the job file) counts
	 * as a failed attempt; the job slows down and carries on.
	 */
	public function test_recovers_from_a_request_that_died(): void {
		$runner  = $this->runner( array( new CountingStep( 'database', 3 ) ) );
		[ $job ] = $this->store->create( 'export', array( 'database' ) );

		$job->start();
		$job->begin_slice();
		$this->store->save( $job );

		$job = $runner->tick( $job->id(), 0.0 );
		$log = implode( "\n", $runner->log( $job->id() )->tail() );

		$this->assertNull( $job->interrupted() );
		$this->assertSame( 0.5, $job->pace() );
		$this->assertStringContainsString( 'WARNING  database was interrupted (attempt 1 of 5): The server stopped the request before the step could save its progress', $log );
		$this->assertSame( Job::DONE, $runner->run( $job->id() )->status() );
	}

	/**
	 * When requests keep dying, the job fails with advice for the host.
	 */
	public function test_fails_after_repeated_crashes(): void {
		$step    = new CountingStep( 'archive', 3 );
		$runner  = $this->runner( array( $step ), 60.0 );
		[ $job ] = $this->store->create( 'export', array( 'archive' ) );

		for ( $i = 0; $i < Runner::MAX_ATTEMPTS; $i++ ) {
			$job = $this->store->load( $job->id() );
			$job->start();
			$job->begin_slice();
			$this->store->save( $job );
			file_put_contents( $this->store->path( $job->id(), 'crash.txt' ), 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)' );

			$job = $runner->tick( $job->id(), 0.0 );
		}

		$this->assertSame( Job::FAILED, $job->status() );
		$this->assertSame( 1, $step->cleanups );
		$this->assertStringStartsWith( 'The server stopped Zipline’s requests 5 times in a row during the archive step, even with smaller batches. PHP ran out of memory (memory_limit is 128M). Ask your host', (string) $job->error() );
		$this->assertFileDoesNotExist( $this->store->path( $job->id(), 'crash.txt' ) );
	}

	/**
	 * Real crashes, in a PHP process of their own: running out of memory,
	 * hitting the time limit, and being killed outright. The next tick
	 * explains each one and finishes the job.
	 *
	 * @param string $mode   How the worker dies.
	 * @param string $reason What the log should say.
	 */
	#[DataProvider( 'crashes' )]
	public function test_real_crashes( string $mode, string $reason ): void {
		[ $job ] = $this->store->create( 'export', array( 'hog' ) );
		$command = array( PHP_BINARY, '-d', 'memory_limit=32M', dirname( __DIR__ ) . '/Support/crash-worker.php', $this->dir, $job->id(), $mode );
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );

		if ( 'sleep' === $mode ) {
			// Kill it once its slice has started (the mark is saved).
			$waited = 0;
			while ( $waited++ < 100 && null === $this->store->load( $job->id() )->interrupted() ) {
				usleep( 50000 );
			}
			proc_terminate( $process, 9 );
		}

		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		$this->assertNotSame( 0, proc_close( $process ), 'The worker died.' );
		$this->assertSame( 'hog', $this->store->load( $job->id() )->interrupted() );

		$runner = $this->runner( array( new CountingStep( 'hog', 1 ) ) );
		$job    = $runner->run( $job->id() );

		$this->assertSame( Job::DONE, $job->status() );
		$this->assertStringContainsString( 'hog was interrupted (attempt 1 of 5): ' . $reason, implode( "\n", $runner->log( $job->id() )->tail() ) );
	}

	/**
	 * Ways to die, and how the log explains them.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function crashes(): array {
		return array(
			'out of memory' => array( 'memory', 'PHP ran out of memory (memory_limit is 32M).' ),
			'time limit'    => array( 'time', 'PHP’s time limit stopped the request (max_execution_time is 1 second' ),
			'killed'        => array( 'sleep', 'The server stopped the request before the step could save its progress' ),
		);
	}

	/**
	 * PHP's fatal errors, explained.
	 */
	public function test_crash_reasons(): void {
		$this->assertSame( 'PHP ran out of memory (memory_limit is 256M).', Runner::crash_reason( 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 65536 bytes)' ) );
		$this->assertSame( 'PHP’s time limit stopped the request (max_execution_time is 30 seconds).', Runner::crash_reason( 'Maximum execution time of 30 seconds exceeded' ) );
		$this->assertSame( 'PHP stopped with an error: Call to undefined function foo().', Runner::crash_reason( "Call to undefined function foo()\nStack trace: …" ) );
		$this->assertStringStartsWith( 'The server stopped the request', Runner::crash_reason( '' ) );
	}

	/**
	 * Old job files (without pace, retry or slice fields) load and run.
	 */
	public function test_loads_jobs_saved_by_older_versions(): void {
		[ $job ] = $this->store->create( 'export', array( 'scan' ) );
		$file    = $this->store->dir( $job->id() ) . '/job.json';
		$data    = json_decode( (string) file_get_contents( $file ), true );
		unset( $data['pace'], $data['retry_at'], $data['slice'] );
		file_put_contents( $file, (string) json_encode( $data ) );

		$job = $this->store->load( $job->id() );
		$this->assertSame( 1.0, $job->pace() );
		$this->assertSame( 0.0, $job->retry_in() );
		$this->assertNull( $job->interrupted() );
		$this->assertSame( Job::DONE, $this->runner( array( new CountingStep( 'scan', 2 ) ) )->run( $job->id() )->status() );
	}

	/**
	 * Cancelling stops the job and cleans up, even while another request holds the lock.
	 */
	public function test_cancel(): void {
		$step    = new CountingStep( 'scan', 100 );
		$runner  = $this->runner( array( $step ) );
		[ $job ] = $this->store->create( 'export', array( 'scan' ) );
		$runner->tick( $job->id(), 0.0 );

		$other = new Lock( $this->dir . '/.lock' );
		$this->assertTrue( $other->acquire() );

		try {
			$runner->tick( $job->id(), 0.0 );
			$this->fail( 'Expected the job to be busy.' );
		} catch ( JobBusyException $e ) {
			$this->assertStringContainsString( 'Another request', $e->getMessage() );
		}

		$this->assertSame( Job::RUNNING, $runner->cancel( $job->id() )->status(), 'Cancel is queued while the lock is held.' );
		$other->release();

		$job = $runner->tick( $job->id(), 0.0 );
		$this->assertSame( Job::CANCELLED, $job->status() );
		$this->assertSame( 1, $step->cleanups );
		$this->assertSame( Job::CANCELLED, $runner->tick( $job->id(), 0.0 )->status(), 'Finished jobs stay finished.' );
	}

	/**
	 * Once a job has begun a step it cannot back out of (the swap), a cancel
	 * is refused, and one that arrived just before is dropped: the job runs
	 * to its end instead of putting the old files back under the new database.
	 */
	public function test_no_cancel_past_the_point_of_no_return(): void {
		$files   = new CountingStep( 'files', 2 );
		$swap    = new CommittingStep( 'swap' );
		$finish  = new CountingStep( 'finish', 1 );
		$runner  = $this->runner( array( $files, $swap, $finish ) );
		[ $job ] = $this->store->create( 'import', array( 'files', 'swap', 'finish' ) );

		$runner->tick( $job->id(), 0.0 );
		$swap->begun = true;

		try {
			$runner->cancel( $job->id() );
			$this->fail( 'Expected the cancel to be refused.' );
		} catch ( JobCommittedException $e ) {
			$this->assertStringContainsString( 'can no longer be cancelled', $e->getMessage() );
		}

		// A cancel requested a moment before (by a request that saw no swap yet).
		touch( $this->store->path( $job->id(), 'cancel' ) );
		$job = $runner->run( $job->id() );

		$this->assertSame( Job::DONE, $job->status() );
		$this->assertSame( 0, $files->cleanups, 'Nothing was put back.' );
		$this->assertStringContainsString( 'Too late to cancel', implode( "\n", $runner->log( $job->id() )->tail() ) );
	}

	/**
	 * Steps this version does not know fail the job with a clear message.
	 */
	public function test_unknown_step(): void {
		$runner  = $this->runner( array() );
		[ $job ] = $this->store->create( 'export', array( 'teleport' ) );

		$job = $runner->tick( $job->id() );

		$this->assertSame( Job::FAILED, $job->status() );
		$this->assertSame( 'This version of Zipline cannot run the step "teleport".', $job->error() );
	}

	/**
	 * Job IDs are validated before touching the filesystem.
	 */
	public function test_rejects_bad_job_ids(): void {
		$this->expectException( JobException::class );
		$this->store->load( '../../wp-config' );
	}

	/**
	 * The summary for the admin screen leaves out the token hash and step internals.
	 */
	public function test_summary(): void {
		[ $job ] = $this->store->create( 'export', array( 'scan' ) );
		$summary = $job->summary();

		$this->assertArrayNotHasKey( 'token_hash', $summary );
		$this->assertArrayNotHasKey( 'state', $summary );
		$this->assertSame( 'scan', $summary['step'] );
	}

	/**
	 * Slices stop at 20 seconds, or half of max_execution_time when lower; memory stops them at 70%.
	 */
	public function test_limits(): void {
		$this->assertTrue( Limits::within( microtime( true ) + 10 ) );
		$this->assertFalse( Limits::within( microtime( true ) - 1 ) );
		$this->assertTrue( Limits::extend_time_limit(), 'The CLI has no time limit to extend.' );

		$this->assertSame( 1020.0, Limits::deadline( 1000.0, '0' ) );
		$this->assertSame( 1020.0, Limits::deadline( 1000.0, '300' ) );
		$this->assertSame( 1015.0, Limits::deadline( 1000.0, '30' ) );

		$this->assertTrue( Limits::memory_exhausted( 100 * 1048576, '128M' ) );
		$this->assertFalse( Limits::memory_exhausted( 80 * 1048576, '128M' ) );
		$this->assertFalse( Limits::memory_exhausted( PHP_INT_MAX, '-1' ) );
		$this->assertSame( 2147483648, Limits::to_bytes( '2G' ) );
		$this->assertSame( 65536, Limits::to_bytes( '64k' ) );
	}

	/**
	 * A runner over the given steps, sharing one lock file.
	 *
	 * @param StepInterface[] $steps   Steps.
	 * @param float           $backoff Pause before the first retry (none by default, to keep tests fast).
	 * @phpstan-param list<StepInterface> $steps
	 */
	private function runner( array $steps, float $backoff = 0.0 ): Runner {
		$by_name = array();
		foreach ( $steps as $step ) {
			$by_name[ $step->name() ] = $step;
		}

		return new Runner( $this->store, $by_name, new Lock( $this->dir . '/.lock' ), $backoff );
	}
}
