<?php
/**
 * Import step 5: make sure every exported row arrived.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\RowEscaper;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Compares each temporary table's row count with the count the export
 * recorded in the manifest. Any difference stops the import before anything
 * live changes.
 */
final class VerifyData extends AbstractStep {

	public const NAME = 'verify';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Counts rows in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When rows are missing.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$target   = Targets::current();
		$import   = (array) $job->state( ImportDatabase::NAME );
		$expected = (array) ( ValidateArchive::manifest( $job )['database']['counts'] ?? array() );
		$wrong    = array();
		$rows     = 0;

		$target->open( (string) ( $import['temp_prefix'] ?? '' ) );

		foreach ( (array) ( $import['tables'] ?? array() ) as $source => $names ) {
			$actual = (int) $target->value( 'SELECT COUNT(*) FROM ' . RowEscaper::identifier( (string) $names['temp'] ) );
			$rows  += $actual;

			if ( isset( $expected[ $source ] ) && (int) $expected[ $source ] !== $actual ) {
				$wrong[] = sprintf( '%s (%d of %d rows)', $source, $actual, (int) $expected[ $source ] );
			}
		}

		$missing = array_diff( array_keys( $expected ), array_keys( (array) ( $import['tables'] ?? array() ) ) );

		if ( array() !== $wrong || array() !== $missing ) {
			throw new FatalStepException( 'The imported database does not match the archive: ' . implode( ', ', array_merge( $wrong, array_map( static fn( $t ): string => $t . ' (missing)', $missing ) ) ) . '. Nothing on this site was changed.' );
		}

		$job->set_state( self::NAME, array( 'rows' => $rows ) );

		return StepResult::done( sprintf( 'Checked %s rows in %d tables: all present.', number_format( $rows ), count( (array) ( $import['tables'] ?? array() ) ) ) );
	}
}
