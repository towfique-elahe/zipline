<?php
/**
 * Check step: throw away a trial import.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\Importer;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Last step of a check (a dry-run import): the archive has been unpacked,
 * imported into temporary tables, rewritten and verified; this drops those
 * tables and the unpacked dump, so the site is exactly as before.
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 */
final class DiscardImport extends AbstractStep {

	public const NAME = 'discard';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Discards in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$import = $job->state( ImportDatabase::NAME );

		if ( null !== $import ) {
			/**
			 * Importer cursor.
			 *
			 * @phpstan-var ImportCursor $import
			 */
			Importer::discard( $import, Targets::current() );
		}

		self::remove( $this->work_file( $job, UnpackDatabase::DUMP_FILE ) );

		return StepResult::done( __( 'Check complete. The archive imports cleanly here; nothing on this site changed.', 'zipline' ) );
	}
}
