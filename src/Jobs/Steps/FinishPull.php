<?php
/**
 * Pull step: tidy up after the import.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the downloaded archive, unless the pull asked to keep it. (The
 * copy on the other site went as soon as the download was complete.)
 */
final class FinishPull extends AbstractStep {

	public const NAME = 'finish_pull';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Tidies up in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$archive = (string) $job->option( 'archive', '' );
		$keep    = (bool) $job->option( 'keep_archive', false );
		$where   = $job->state( ConnectRemote::NAME )['home'] ?? null;

		if ( ! $keep && '' !== $archive ) {
			self::remove( $archive );
		}

		$job->set_state( self::NAME, array( 'kept' => $keep && is_file( $archive ) ) );

		if ( null === $where ) {
			return StepResult::done( __( 'Pulled the other site into this site. Log in with that site’s user names and passwords.', 'zipline' ) );
		}

		return StepResult::done(
			sprintf(
				/* translators: %s: the other site's address. */
				__( 'Pulled %s into this site. Log in with that site’s user names and passwords.', 'zipline' ),
				(string) $where
			)
		);
	}
}
