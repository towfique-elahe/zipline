<?php
/**
 * Export step 4: pack the listed files and the SQL dump into the archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Format;
use Zipline\Archive\Writer;
use Zipline\Filesystem\PathMap;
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

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

/**
 * Walks files.jsonl and appends every file to the .zipline archive, then the
 * SQL dump. The state records the archive's committed size, the position in
 * the list, and the offset inside a file being split into parts, so a big
 * file can span several requests and a crash resumes exactly.
 */
final class ArchiveFiles extends AbstractStep {

	public const NAME = 'archive';

	private const MAX_WARNINGS = 50;

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Archives until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the file list or dump is missing.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$archive = (string) $this->preflight( $job )['archive'];
		$scan    = (array) $job->state( ScanFiles::NAME );
		$roots   = (array) ( $scan['roots'] ?? array() );
		$dump    = $this->work_file( $job, DumpDatabase::DUMP_FILE );
		$state   = $job->state( self::NAME );

		if ( null === $state ) {
			$writer = Writer::create( $archive );
			$state  = array(
				'offset'      => $writer->offset(),
				'list_offset' => 0,
				'from'        => 0,
				'phase'       => 'files',
				'files'       => 0,
				'bytes'       => 0,
				'total'       => (int) ( $scan['bytes'] ?? 0 ) + (int) @filesize( $dump ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing dump is reported below.
				'warnings'    => array(),
			);
		} else {
			$writer = Writer::resume( $archive, (int) $state['offset'] );
		}

		try {
			$worked = false;

			if ( 'files' === $state['phase'] ) {
				$before = (int) $state['offset'];
				$state  = $this->add_files( $writer, $state, $roots, $this->work_file( $job, ScanFiles::LIST_FILE ), $deadline );
				$worked = (int) $state['offset'] !== $before;
			}

			if ( 'database' === $state['phase'] && ( ! $worked || Limits::within( $deadline ) ) ) {
				if ( ! is_file( $dump ) ) {
					throw new FatalStepException( __( 'The database dump is missing.', 'zipline' ) );
				}

				do {
					$result          = $writer->add_file( $dump, Format::DATABASE_PATH, (int) $state['from'] );
					$state['bytes'] += $result['next'] - (int) $state['from'];
					$state['from']   = $result['done'] ? 0 : $result['next'];
					$state['offset'] = $writer->offset();
				} while ( ! $result['done'] && Limits::within( $deadline ) );

				if ( $result['done'] ) {
					$state['phase'] = 'done';
				}
			}
		} finally {
			$writer->close();
			$job->set_state( self::NAME, $state );
		}

		if ( 'done' !== $state['phase'] ) {
			return StepResult::more(
				$state['total'] > 0 ? min( 0.99, $state['bytes'] / $state['total'] ) : 0.5,
				sprintf(
					/* translators: 1: size packed so far, such as 12.3 MB, 2: total size. */
					__( 'Packing files: %1$s of %2$s', 'zipline' ),
					Bytes::format( (int) $state['bytes'], 1 ),
					Bytes::format( (int) $state['total'], 1 )
				)
			);
		}

		foreach ( (array) $state['warnings'] as $warning ) {
			$log->warning( (string) $warning );
		}

		return StepResult::done(
			sprintf(
				/* translators: 1: number of files, 2: archive size, such as 53.0 MB. */
				_n( 'Packed %1$s file and the database (%2$s).', 'Packed %1$s files and the database (%2$s).', (int) $state['files'], 'zipline' ),
				number_format_i18n( (int) $state['files'] ),
				Bytes::format( (int) $state['bytes'], 1 )
			)
		);
	}

	/**
	 * Deletes the archive if it was never finished. A finished archive is
	 * kept even when a later step fails (sending it in a push, say), so it
	 * can still be downloaded and imported by hand.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$preflight = $job->state( Preflight::NAME );

		if ( null !== $preflight && null === $job->state( WriteManifest::NAME ) ) {
			self::remove( (string) $preflight['archive'] );
		}
	}

	/**
	 * Adds files from the list, one part at a time, until the list ends or the deadline.
	 *
	 * @param Writer               $writer   Archive writer.
	 * @param array<string, mixed> $state    Step state.
	 * @param array                $roots    Scan roots (path, as).
	 * @param string               $list_file File list path.
	 * @param float                $deadline Deadline.
	 * @return array<string, mixed>
	 * @throws FatalStepException When the file list cannot be read.
	 * @phpstan-param list<array{path: string, as: string}> $roots
	 */
	private function add_files( Writer $writer, array $state, array $roots, string $list_file, float $deadline ): array {
		$handle = is_file( $list_file ) ? fopen( $list_file, 'rb' ) : false;

		if ( false === $handle ) {
			throw new FatalStepException( __( 'The file list is missing.', 'zipline' ) );
		}

		$map = new PathMap( $roots );

		try {
			fseek( $handle, (int) $state['list_offset'] );

			// One file part always goes in, so every slice makes progress.
			$first = true;

			while ( $first || Limits::within( $deadline ) ) {
				$first = false;

				$line_start = (int) ftell( $handle );
				$line       = fgets( $handle );

				if ( false === $line ) {
					$state['phase']       = 'database';
					$state['from']        = 0;
					$state['list_offset'] = $line_start;
					break;
				}

				$entry = json_decode( $line, true );
				$next  = (int) ftell( $handle );

				if ( ! is_array( $entry ) || ! isset( $entry['p'], $entry['t'] ) ) {
					$state['list_offset'] = $next;
					continue;
				}

				$path = (string) $entry['p'];

				if ( 'd' === $entry['t'] ) {
					$writer->add_directory( $path, (int) ( $entry['m'] ?? 0 ) );
					$state['list_offset'] = $next;
					$state['offset']      = $writer->offset();
					continue;
				}

				$source = $map->absolute( $path );

				if ( null === $source || ! is_file( $source ) || ! is_readable( $source ) ) {
					$state = self::warn(
						$state,
						sprintf(
							/* translators: %s: file path. */
							__( 'Skipped %s: it was deleted or became unreadable after the scan.', 'zipline' ),
							$path
						)
					);
					$state['list_offset'] = $next;
					$state['from']        = 0;
					continue;
				}

				// Add parts of this file until it is done or time runs out.
				do {
					$from            = (int) $state['from'];
					$result          = $writer->add_file( $source, $path, $from );
					$state['bytes'] += $result['next'] - $from;
					$state['from']   = $result['done'] ? 0 : $result['next'];
					$state['offset'] = $writer->offset();
				} while ( ! $result['done'] && Limits::within( $deadline ) );

				if ( $result['done'] ) {
					++$state['files'];
					$state['list_offset'] = $next;
				} else {
					$state['list_offset'] = $line_start;
				}
			}
		} finally {
			fclose( $handle );
		}

		return $state;
	}

	/**
	 * Adds a warning, up to a limit.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $message Warning.
	 * @return array<string, mixed>
	 */
	private static function warn( array $state, string $message ): array {
		if ( count( (array) $state['warnings'] ) < self::MAX_WARNINGS ) {
			$state['warnings'][] = $message;
		}

		return $state;
	}
}
