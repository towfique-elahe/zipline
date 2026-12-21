<?php
/**
 * Marks a step after which a job can no longer be cancelled.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Once a step like this has begun, cancelling would leave the site half
 * changed: swapping tables puts the imported database live, and the steps
 * before it would then put the old files back under it. From that point
 * the runner refuses to cancel and the job runs to its end; undoing it is
 * a rollback.
 */
interface PointOfNoReturn extends StepInterface {

	/**
	 * Whether the step has begun for this job, even in a request that died
	 * before the job was saved.
	 *
	 * @param Job $job Job.
	 */
	public function reached( Job $job ): bool;
}
