<?php
/**
 * Test step that counts to a number, optionally failing first.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Jobs\Job;
use Zipline\Jobs\StepInterface;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

/**
 * Counts from 0 to $total, $per_slice at a time, keeping the count in the job.
 */
final class CountingStep implements StepInterface {

	/**
	 * How many times cleanup() ran.
	 *
	 * @var int
	 */
	public int $cleanups = 0;

	/**
	 * Creates the step.
	 *
	 * @param string $name       Step name.
	 * @param int    $total      Number to count to.
	 * @param int    $per_slice  Count added per run() call.
	 * @param int    $fail_times How many run() calls throw before counting starts.
	 */
	public function __construct( private string $name, private int $total, private int $per_slice = 1, private int $fail_times = 0 ) {}

	/**
	 * Step name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Counts, or fails while failures remain.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws \RuntimeException While failures remain.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$state = $job->state( $this->name ) ?? array(
			'n'        => 0,
			'failures' => 0,
		);

		if ( $state['failures'] < $this->fail_times ) {
			++$state['failures'];
			$job->set_state( $this->name, $state );
			throw new \RuntimeException( "{$this->name} boom {$state['failures']}" );
		}

		$state['n'] = min( $this->total, $state['n'] + $this->per_slice );
		$job->set_state( $this->name, $state );

		return $state['n'] >= $this->total
			? StepResult::done( "counted to {$this->total}" )
			: StepResult::more( $state['n'] / $this->total, "counting {$state['n']}" );
	}

	/**
	 * Records the cleanup.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		++$this->cleanups;
	}
}
