<?php
/**
 * Test step that ends the request when it finishes, like SwapTables.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Jobs\EndsRequest;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

/**
 * Finishes in one run and asks the runner to stop the tick.
 */
final class EndingStep implements EndsRequest {

	/**
	 * Creates the step.
	 *
	 * @param string $name Step name.
	 */
	public function __construct( private string $name ) {}

	/**
	 * Step name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Done at once.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		return StepResult::done( 'swapped' );
	}

	/**
	 * Nothing to clean up.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {}
}
