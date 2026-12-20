<?php
/**
 * Test step that fails in a way retrying cannot fix.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepInterface;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

/**
 * Throws a FatalStepException every time.
 */
final class FatalStep implements StepInterface {

	/**
	 * How many times run() ran.
	 *
	 * @var int
	 */
	public int $runs = 0;

	/**
	 * How many times cleanup() ran.
	 *
	 * @var int
	 */
	public int $cleanups = 0;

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
	 * Fails for good.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException Always.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		++$this->runs;
		throw new FatalStepException( 'The archive has no database.' );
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
