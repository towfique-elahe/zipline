<?php
/**
 * Jobs: storage, runner, retries, cancellation, locks and limits.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobBusyException;
use Zipline\Jobs\JobException;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Lock;
use Zipline\Jobs\Runner;
use Zipline\Jobs\StepInterface;
use Zipline\Support\Limits;
use Zipline\Tests\Support\CountingStep;
use Zipline\Tests\Support\EndingStep;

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
	 * A failing step is retried; after three failures in a row the job fails and steps clean up.
	 */
	public function test_retries_then_fails(): void {
		$flaky  = new CountingStep( 'flaky', 1, 1, 2 );
		$runner = $this->runner( array( $flaky ) );
		[ $ok ] = $this->store->create( 'export', array( 'flaky' ) );

		$this->assertSame( Job::RUNNING, $runner->tick( $ok->id() )->status() );
		$this->assertSame( 1, $this->store->load( $ok->id() )->attempts() );
		$this->assertSame( Job::DONE, $runner->run( $ok->id() )->status() );

		$first   = new CountingStep( 'first', 1 );
		$broken  = new CountingStep( 'broken', 1, 1, 99 );
		$runner  = $this->runner( array( $first, $broken ) );
		[ $job ] = $this->store->create( 'import', array( 'first', 'broken' ) );
		$job     = $runner->run( $job->id() );

		$this->assertSame( Job::FAILED, $job->status() );
		$this->assertSame( 'broken boom 3', $job->error() );
		$this->assertSame( 1, $first->cleanups );
		$this->assertSame( 1, $broken->cleanups );
		$this->assertStringContainsString( 'broken failed (attempt 3 of 3)', implode( "\n", $runner->log( $job->id() )->tail() ) );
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
	 * @param StepInterface[] $steps Steps.
	 * @phpstan-param list<StepInterface> $steps
	 */
	private function runner( array $steps ): Runner {
		$by_name = array();
		foreach ( $steps as $step ) {
			$by_name[ $step->name() ] = $step;
		}

		return new Runner( $this->store, $by_name, new Lock( $this->dir . '/.lock' ) );
	}
}
