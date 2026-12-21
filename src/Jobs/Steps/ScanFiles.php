<?php
/**
 * Export step 2: list the files to archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Filesystem\Environment;
use Zipline\Filesystem\Exclusions;
use Zipline\Filesystem\Scanner;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Scanner over the content folder into files.jsonl.
 *
 * @phpstan-import-type Cursor from Scanner as ScanCursor
 */
final class ScanFiles extends AbstractStep {

	public const NAME = 'scan';

	public const LIST_FILE = 'files.jsonl';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Scans folders until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$cursor = $job->state( self::NAME );

		if ( null === $cursor ) {
			$roots     = Scanner::site_roots();
			$protected = Scanner::archive_paths( Environment::protected_paths( Environment::current() ), $roots );
			$patterns  = array_values( array_map( 'strval', (array) ( $this->preflight( $job )['exclude'] ?? array() ) ) );
			$cursor    = Scanner::start( $this->work_file( $job, self::LIST_FILE ), $roots, new Exclusions( $patterns, $protected ) );
		}

		/**
		 * Scanner cursor saved by an earlier slice.
		 *
		 * @phpstan-var ScanCursor $cursor
		 */
		$cursor = Scanner::step( $cursor, $deadline );
		$job->set_state( self::NAME, $cursor );

		if ( ! $cursor['done'] ) {
			return StepResult::more(
				0.5,
				sprintf(
					/* translators: %s: number of files found. */
					__( 'Listing files: %s found so far', 'zipline' ),
					number_format_i18n( $cursor['files'] )
				)
			);
		}

		foreach ( $cursor['warnings'] as $warning ) {
			$log->warning( $warning );
		}

		return StepResult::done(
			sprintf(
				/* translators: 1: number of files, 2: their size, such as 53.0 MB. */
				_n( 'Found %1$s file (%2$s).', 'Found %1$s files (%2$s).', (int) $cursor['files'], 'zipline' ),
				number_format_i18n( $cursor['files'] ),
				Bytes::format( $cursor['bytes'], 1 )
			)
		);
	}

	/**
	 * Removes the file list.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		self::remove( $this->work_file( $job, self::LIST_FILE ) );
	}
}
