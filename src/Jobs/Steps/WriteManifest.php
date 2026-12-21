<?php
/**
 * Export step 5: write the manifest, seal the archive and tidy up.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Format;
use Zipline\Archive\Manifest;
use Zipline\Archive\Reader;
use Zipline\Archive\Writer;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the manifest and footer, reads the archive back to make sure it is
 * complete, and deletes the working files (file list and SQL dump).
 *
 * If the request dies after sealing but before the job is saved, the next
 * run reopens the archive at the pre-manifest offset (which cuts the
 * manifest off) and seals it again.
 */
final class WriteManifest extends AbstractStep {

	public const NAME = 'manifest';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Seals the archive in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$preflight = $this->preflight( $job );
		$scan      = (array) $job->state( ScanFiles::NAME );
		$export    = (array) $job->state( DumpDatabase::NAME );
		$packed    = (array) $job->state( ArchiveFiles::NAME );
		$archive   = (string) $preflight['archive'];
		$rows      = array_map( 'intval', (array) ( $export['rows'] ?? array() ) );

		$manifest = new Manifest(
			array(
				'generator'  => 'Zipline ' . ( defined( 'ZIPLINE_VERSION' ) ? ZIPLINE_VERSION : 'dev' ),
				'created'    => gmdate( 'c' ),
				'site'       => $preflight['site'],
				'database'   => array(
					'entry'  => Format::DATABASE_PATH,
					'tables' => count( $rows ),
					'rows'   => array_sum( $rows ),
					'counts' => $rows,
				),
				'files'      => array(
					'count'   => (int) ( $packed['files'] ?? 0 ),
					'folders' => (int) ( $scan['folders'] ?? 0 ),
					'bytes'   => (int) ( $scan['bytes'] ?? 0 ),
				),
				'exclusions' => $preflight['exclude'],
				'warnings'   => array_values(
					array_merge(
						(array) ( $scan['warnings'] ?? array() ),
						(array) ( $export['warnings'] ?? array() ),
						(array) ( $packed['warnings'] ?? array() )
					)
				),
			)
		);

		$writer = Writer::resume( $archive, (int) $packed['offset'] );
		$writer->finish( $manifest );
		$writer->close();

		$reader = new Reader( $archive );
		$reader->manifest();

		self::remove( $this->work_file( $job, ScanFiles::LIST_FILE ) );
		self::remove( $this->work_file( $job, DumpDatabase::DUMP_FILE ) );

		$size = (int) filesize( $archive );
		$job->set_state(
			self::NAME,
			array(
				'archive' => $archive,
				'size'    => $size,
			)
		);

		$log->info(
			sprintf(
				/* translators: %s: archive file path. */
				__( 'Archive: %s', 'zipline' ),
				$archive
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: 1: archive file name, 2: archive size, such as 53.0 MB. */
				__( 'Archive ready: %1$s (%2$s).', 'zipline' ),
				basename( $archive ),
				Bytes::format( $size, 1 )
			)
		);
	}
}
