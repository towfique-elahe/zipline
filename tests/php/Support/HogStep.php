<?php
/**
 * Test step that kills its own PHP process, the way a host limit would.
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
 * Never returns: uses memory until PHP runs out ("memory"), spins until
 * PHP's time limit stops it ("time"), or sleeps until it is killed ("sleep").
 */
final class HogStep implements StepInterface {

	/**
	 * Creates the step.
	 *
	 * @param string $name Step name.
	 * @param string $mode memory, time or sleep.
	 */
	public function __construct( private string $name, private string $mode ) {}

	/**
	 * Step name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Hogs until PHP stops.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws \RuntimeException If PHP never stops it.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$hog = array();

		if ( 'time' === $this->mode ) {
			set_time_limit( 1 );
		}

		for ( $i = 0; $i < 1000000000; $i++ ) {
			match ( $this->mode ) {
				'memory' => $hog[] = str_repeat( 'x', 1048576 ),
				'time'   => $hog   = array( hash( 'sha256', (string) $i ) ),
				default  => sleep( 1 ),
			};
		}

		throw new \RuntimeException( 'PHP did not stop.' );
	}

	/**
	 * Nothing to clean up.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {}
}
