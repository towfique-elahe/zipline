<?php
/**
 * One stage of a job, such as dumping the database or extracting files.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * A resumable unit of work. The runner calls run() repeatedly, in time-boxed
 * slices across requests, until it reports done.
 */
interface StepInterface {

	/**
	 * Machine name, also the key of the step's state in the job.
	 */
	public function name(): string;

	/**
	 * Works until done or the deadline, saving its cursor with $job->set_state().
	 *
	 * Must leave the job consistent if the request dies at any point: work
	 * already saved in the job must never be applied twice.
	 *
	 * @param Job    $job      The job; read options and state, save state.
	 * @param float  $deadline microtime(true) value after which no new unit of work should start.
	 * @param Logger $log      The job's log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult;

	/**
	 * Undoes or removes this step's side effects when the job is cancelled or fails.
	 *
	 * @param Job    $job The job.
	 * @param Logger $log The job's log.
	 */
	public function cleanup( Job $job, Logger $log ): void;
}
