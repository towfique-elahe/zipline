<?php
/**
 * Export step 3: dump the database to SQL.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\EngineDetector;
use Zipline\Database\Exporter;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Exporter into database.sql in the job's folder.
 *
 * @phpstan-import-type Cursor from Exporter as ExportCursor
 */
final class DumpDatabase extends AbstractStep {

	public const NAME = 'database';

	public const DUMP_FILE = 'database.sql';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Exports tables until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$cursor = $job->state( self::NAME );

		if ( null === $cursor ) {
			$preflight = $this->preflight( $job );
			$site      = (array) $preflight['site'];
			$filters   = (array) $preflight['database'];

			$cursor = Exporter::start(
				$this->work_file( $job, self::DUMP_FILE ),
				EngineDetector::detect(),
				array(
					'structure_only' => array_values( array_map( 'strval', (array) ( $filters['structure_only'] ?? array() ) ) ),
					'where'          => array_map( 'strval', (array) ( $filters['where'] ?? array() ) ),
					'meta'           => array(
						'Home URL'     => (string) $site['home'],
						'Site URL'     => (string) $site['siteurl'],
						'Path'         => (string) $site['path'],
						'Uploads path' => (string) $site['uploads_path'],
					),
				)
			);
		}

		/**
		 * Exporter cursor saved by an earlier slice.
		 *
		 * @phpstan-var ExportCursor $cursor
		 */
		$cursor = Exporter::step( $cursor, $deadline, $job->pace() );
		$job->set_state( self::NAME, $cursor );

		if ( ! $cursor['done'] ) {
			$table = $cursor['tables'][ $cursor['index'] ] ?? '';

			return StepResult::more( Exporter::progress( $cursor ), sprintf( 'Exporting %s (table %d of %d)', $table, $cursor['index'] + 1, count( $cursor['tables'] ) ) );
		}

		foreach ( $cursor['warnings'] as $warning ) {
			$log->warning( $warning );
		}

		return StepResult::done( sprintf( 'Exported %d tables and %s rows.', count( $cursor['tables'] ), number_format( array_sum( $cursor['rows'] ) ) ) );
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
