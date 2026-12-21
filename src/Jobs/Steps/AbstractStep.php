<?php
/**
 * Shared plumbing for job steps.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\StepInterface;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Base class: access to the job's working folder and to earlier steps' state.
 */
abstract class AbstractStep implements StepInterface {

	/**
	 * Creates the step.
	 *
	 * @param JobStore $store Job storage, for working files.
	 */
	public function __construct( protected readonly JobStore $store ) {}

	/**
	 * Nothing to clean up by default.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {}

	/**
	 * A file in the job's working folder.
	 *
	 * @param Job    $job  Job.
	 * @param string $name File name.
	 */
	protected function work_file( Job $job, string $name ): string {
		return $this->store->path( $job->id(), $name );
	}

	/**
	 * The preflight step's findings, which every later step relies on.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 * @throws FatalStepException When preflight has not run.
	 */
	protected function preflight( Job $job ): array {
		$state = $job->state( Preflight::NAME );

		if ( null === $state ) {
			throw new FatalStepException( __( 'The preflight check has not run for this job.', 'zipline' ) );
		}

		return $state;
	}

	/**
	 * Deletes a file if it exists.
	 *
	 * @param string $file Path.
	 */
	protected static function remove( string $file ): void {
		if ( '' !== $file && is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Zipline's own working files.
		}
	}
}
