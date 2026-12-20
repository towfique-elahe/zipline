<?php
/**
 * Import step 1: check the archive and whether this site can take it.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Format;
use Zipline\Archive\Manifest;
use Zipline\Archive\Reader;
use Zipline\Database\EngineDetector;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Compatibility;
use Zipline\Support\Logger;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Opens the archive given in the job's "archive" option, reads its manifest,
 * finds where the database starts, and compares source and destination.
 *
 * Refuses: incomplete or damaged archives, multisite destinations, and
 * destinations without room for the files. Warns (and carries on): an older
 * WordPress or PHP here than at the source, and wp-config.php constants the
 * source set that this site may need too.
 */
final class ValidateArchive extends AbstractStep {

	public const NAME = 'validate';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Validates in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the archive cannot be imported here.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$archive = (string) $job->option( 'archive', '' );

		if ( '' === $archive || ! is_readable( $archive ) ) {
			throw new FatalStepException( 'The archive to import cannot be found.' );
		}

		if ( is_multisite() ) {
			throw new FatalStepException( 'Zipline 1.0 imports into single sites only; this is a multisite network.' );
		}

		$reader   = new Reader( $archive );
		$manifest = $reader->manifest();

		if ( ! is_array( $manifest->get( 'site' ) ) || ! is_string( $manifest->get( 'site.home' ) ) ) {
			throw new FatalStepException( 'This archive does not describe a site. It may come from an older Zipline build.' );
		}

		$database = null;
		$files    = 0;
		$bytes    = 0;

		foreach ( $reader->entries() as $entry ) {
			if ( Format::DATABASE_PATH === $entry->path ) {
				$database = $database ?? $entry->data_offset - Format::HEADER_SIZE - strlen( $entry->path );
			} elseif ( ! $entry->is_internal() && ! $entry->is_directory() ) {
				$bytes += $entry->part_length;
				$files += $entry->is_last_part() ? 1 : 0;
			}
		}

		if ( null === $database ) {
			throw new FatalStepException( 'The archive has no database.' );
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.

		if ( false !== $free && $free < $bytes ) {
			throw new FatalStepException( sprintf( 'The site’s files need %s, but only %s of disk space is free here.', Bytes::format( $bytes ), Bytes::format( (int) $free ) ) );
		}

		$warnings = self::warnings( $manifest );
		$source   = (string) $manifest->get( 'site.wp_version', '' );

		foreach ( $warnings as $warning ) {
			$log->warning( $warning );
		}

		Compatibility::log_warnings( $log );

		$job->set_state(
			self::NAME,
			array(
				'manifest'       => $manifest->to_array(),
				'database_entry' => $database,
				'files'          => $files,
				'bytes'          => $bytes,
				'warnings'       => $warnings,
			)
		);

		$log->info(
			sprintf(
				'Archive from %s (%s, WordPress %s) into %s (%s).',
				(string) $manifest->get( 'site.home' ),
				(string) $manifest->get( 'site.engine.label', '?' ),
				$source,
				home_url(),
				EngineDetector::detect()->label()
			)
		);

		return StepResult::done( sprintf( 'Archive checked: %s files (%s) and %d tables.', number_format( $files ), Bytes::format( $bytes, 1 ), (int) $manifest->get( 'database.tables', 0 ) ) );
	}

	/**
	 * The validated manifest, for later steps.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 * @throws FatalStepException When validation has not run.
	 */
	public static function manifest( Job $job ): array {
		$state = $job->state( self::NAME );

		if ( null === $state || ! is_array( $state['manifest'] ?? null ) ) {
			throw new FatalStepException( 'The archive has not been validated for this job.' );
		}

		return $state['manifest'];
	}

	/**
	 * Things about an archive worth knowing before importing it here: an
	 * older WordPress or PHP on this server, and wp-config.php settings the
	 * source had (wp-config.php itself never travels).
	 *
	 * @param Manifest $manifest Archive manifest.
	 * @return list<string>
	 */
	public static function warnings( Manifest $manifest ): array {
		global $wp_version;

		$warnings = array();
		$source   = (string) $manifest->get( 'site.wp_version', '' );

		if ( '' !== $source && version_compare( (string) $wp_version, $source, '<' ) ) {
			$warnings[] = sprintf( 'The archive comes from WordPress %s, but this site runs %s. Update WordPress here soon after the import.', $source, $wp_version );
		}

		$php = (string) $manifest->get( 'site.php_version', '' );
		if ( '' !== $php && version_compare( PHP_VERSION, $php, '<' ) && version_compare( PHP_VERSION, (string) preg_replace( '/^(\d+\.\d+).*$/', '$1', $php ), '<' ) ) {
			$warnings[] = sprintf( 'The source ran PHP %s; this server runs PHP %s. Plugins that need newer PHP may stop working.', $php, PHP_VERSION );
		}

		$constants = array_values( array_map( 'strval', (array) $manifest->get( 'site.wp_config', array() ) ) );
		if ( array() !== $constants ) {
			$warnings[] = sprintf( 'The source’s wp-config.php sets %s. wp-config.php is never moved; add any you need to this site’s wp-config.php.', implode( ', ', $constants ) );
		}

		return $warnings;
	}
}
