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

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
				$wrong[] = sprintf(
					/* translators: 1: table name, 2: number of rows imported, 3: number of rows in the archive. */
					_n( '%1$s (%2$d of %3$d row)', '%1$s (%2$d of %3$d rows)', (int) $expected[ $source ], 'zipline' ),
					$source,
					$actual,
					(int) $expected[ $source ]
				);
			}
		}

		$missing = array_diff( array_keys( $expected ), array_keys( (array) ( $import['tables'] ?? array() ) ) );

		if ( array() !== $wrong || array() !== $missing ) {
			foreach ( $missing as $table ) {
				$wrong[] = sprintf(
					/* translators: %s: table name. */
					__( '%s (missing)', 'zipline' ),
					$table
				);
			}

			throw new FatalStepException(
				sprintf(
					/* translators: %s: comma-separated list of tables, each with what is wrong, such as "wp_posts (10 of 12 rows)". */
					__( 'The imported database does not match the archive: %s. Nothing on this site was changed.', 'zipline' ),
					implode( ', ', $wrong )
				)
			);
		}

		$job->set_state( self::NAME, array( 'rows' => $rows ) );

		return StepResult::done(
			sprintf(
				/* translators: 1: number of rows, 2: number of tables. */
				_n( 'Checked %1$s row in %2$d tables: all present.', 'Checked %1$s rows in %2$d tables: all present.', $rows, 'zipline' ),
				number_format_i18n( $rows ),
				count( (array) ( $import['tables'] ?? array() ) )
			)
		);
	}
}
