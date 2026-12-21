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

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
			throw new FatalStepException( __( 'The archive to import cannot be found.', 'zipline' ) );
		}

		if ( is_multisite() ) {
			throw new FatalStepException( __( 'Zipline 1.0 imports into single sites only; this is a multisite network.', 'zipline' ) );
		}

		$reader   = new Reader( $archive );
		$manifest = $reader->manifest();

		if ( ! is_array( $manifest->get( 'site' ) ) || ! is_string( $manifest->get( 'site.home' ) ) ) {
			throw new FatalStepException( __( 'This archive does not describe a site. It may come from an older Zipline build.', 'zipline' ) );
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
			throw new FatalStepException( __( 'The archive has no database.', 'zipline' ) );
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.

		if ( false !== $free && $free < $bytes ) {
			throw new FatalStepException(
				sprintf(
					/* translators: 1: size of the site's files, such as 2.1 GB, 2: free disk space. */
					__( 'The site’s files need %1$s, but only %2$s of disk space is free here.', 'zipline' ),
					Bytes::format( $bytes ),
					Bytes::format( (int) $free )
				)
			);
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
				/* translators: 1: source site address, 2: its database engine and version, such as MySQL 8.0, 3: its WordPress version, 4: this site's address, 5: this site's database engine and version. */
				__( 'Archive from %1$s (%2$s, WordPress %3$s) into %4$s (%5$s).', 'zipline' ),
				(string) $manifest->get( 'site.home' ),
				(string) $manifest->get( 'site.engine.label', '?' ),
				$source,
				home_url(),
				EngineDetector::detect()->label()
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: 1: number of files, 2: their size, such as 53.0 MB, 3: number of database tables. */
				_n( 'Archive checked: %1$s file (%2$s) and %3$d tables.', 'Archive checked: %1$s files (%2$s) and %3$d tables.', $files, 'zipline' ),
				number_format_i18n( $files ),
				Bytes::format( $bytes, 1 ),
				(int) $manifest->get( 'database.tables', 0 )
			)
		);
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
			throw new FatalStepException( __( 'The archive has not been validated for this job.', 'zipline' ) );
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
			$warnings[] = sprintf(
				/* translators: 1: the archive's WordPress version, 2: this site's WordPress version. */
				__( 'The archive comes from WordPress %1$s, but this site runs %2$s. Update WordPress here soon after the import.', 'zipline' ),
				$source,
				$wp_version
			);
		}

		$php = (string) $manifest->get( 'site.php_version', '' );
		if ( '' !== $php && version_compare( PHP_VERSION, $php, '<' ) && version_compare( PHP_VERSION, (string) preg_replace( '/^(\d+\.\d+).*$/', '$1', $php ), '<' ) ) {
			$warnings[] = sprintf(
				/* translators: 1: the source's PHP version, 2: this server's PHP version. */
				__( 'The source ran PHP %1$s; this server runs PHP %2$s. Plugins that need newer PHP may stop working.', 'zipline' ),
				$php,
				PHP_VERSION
			);
		}

		$constants = array_values( array_map( 'strval', (array) $manifest->get( 'site.wp_config', array() ) ) );
		if ( array() !== $constants ) {
			$warnings[] = sprintf(
				/* translators: %s: comma-separated names of PHP constants, such as WP_MEMORY_LIMIT. */
				__( 'The source’s wp-config.php sets %s. wp-config.php is never moved; add any you need to this site’s wp-config.php.', 'zipline' ),
				implode( ', ', $constants )
			);
		}

		return $warnings;
	}
}
