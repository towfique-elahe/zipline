<?php
/**
 * Import step 2: copy the SQL dump out of the archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Format;
use Zipline\Archive\Reader;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Limits;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Extracts the database entry into database.sql in the job's folder, one part
 * at a time. Re-extracting a part after a crash simply writes the same bytes
 * at the same place again.
 */
final class UnpackDatabase extends AbstractStep {

	public const NAME = 'unpack';

	public const DUMP_FILE = 'database.sql';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Extracts parts until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When validation has not run.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$validated = (array) $job->state( ValidateArchive::NAME );
		$state     = $job->state( self::NAME ) ?? array(
			'offset' => (int) ( $validated['database_entry'] ?? 0 ),
			'bytes'  => 0,
		);
		$reader    = new Reader( (string) $job->option( 'archive' ) );
		$dump      = $this->work_file( $job, self::DUMP_FILE );
		$done      = false;
		$paused    = false;

		foreach ( $reader->entries( (int) $state['offset'] ) as $entry ) {
			if ( Format::DATABASE_PATH !== $entry->path ) {
				throw new FatalStepException( __( 'The archive’s database is not where its index says.', 'zipline' ) );
			}

			$reader->extract( $entry, $dump );
			$state['offset'] = $entry->end_offset();
			$state['bytes'] += $entry->part_length;

			if ( $entry->is_last_part() ) {
				$done = true;
				break;
			}

			if ( ! Limits::within( $deadline ) ) {
				$paused = true;
				break;
			}
		}

		// The entries ran out before the database's last part: waiting longer
		// would only find the same end again.
		if ( ! $done && ! $paused ) {
			throw new FatalStepException( __( 'The archive is damaged: its database ends before its last part.', 'zipline' ) );
		}

		$job->set_state( self::NAME, $state );

		return $done
			? StepResult::done(
				sprintf(
					/* translators: %s: size of the database, such as 12.3 MB. */
					__( 'Unpacked the database (%s).', 'zipline' ),
					Bytes::format( (int) $state['bytes'], 1 )
				)
			)
			: StepResult::more(
				0.5,
				sprintf(
					/* translators: %s: size unpacked so far, such as 12.3 MB. */
					__( 'Unpacking the database: %s', 'zipline' ),
					Bytes::format( (int) $state['bytes'], 1 )
				)
			);
	}

	/**
	 * Removes the dump.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		self::remove( $this->work_file( $job, self::DUMP_FILE ) );
	}
}
