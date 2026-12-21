<?php
/**
 * Test step that cannot be backed out of once it begins, like SwapTables.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Jobs\Job;
use Zipline\Jobs\PointOfNoReturn;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

/**
 * Finishes in one run; says it has begun when told to.
 */
final class CommittingStep implements PointOfNoReturn {

	/**
	 * Whether reached() answers yes.
	 *
	 * @var bool
	 */
	public bool $begun = false;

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
		$this->begun = true;

		return StepResult::done( 'swapped' );
	}

	/**
	 * Whether the step has begun.
	 *
	 * @param Job $job Job.
	 */
	public function reached( Job $job ): bool {
		return $this->begun;
	}

	/**
	 * Nothing to clean up.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {}
}
