<?php
/**
 * A remote step whose work follows a script, for testing waits and failures.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Jobs\Steps\RemoteStep;
use Zipline\Support\Logger;

/**
 * Each run takes the next entry: a RemoteException to throw, or a result.
 */
final class ScriptedRemoteStep extends RemoteStep {

	/**
	 * What each run does, in order.
	 *
	 * @var list<\Throwable|StepResult>
	 */
	public array $script = array();

	/**
	 * Step name.
	 */
	public function name(): string {
		return 'scripted';
	}

	/**
	 * Plays the next entry.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws \Throwable The scripted exception.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$next = array_shift( $this->script );

		if ( $next instanceof \Throwable ) {
			throw $next;
		}

		return $next ?? StepResult::done( 'Done.' );
	}
}
