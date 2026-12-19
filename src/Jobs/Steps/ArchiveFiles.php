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
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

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
	 * @throws \RuntimeException When the file list or dump is missing.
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
			if ( 'files' === $state['phase'] ) {
				$state = $this->add_files( $writer, $state, $roots, $this->work_file( $job, ScanFiles::LIST_FILE ), $deadline );
			}

			if ( 'database' === $state['phase'] && microtime( true ) < $deadline ) {
				if ( ! is_file( $dump ) ) {
					throw new \RuntimeException( 'The database dump is missing.' );
				}

				do {
					$result          = $writer->add_file( $dump, Format::DATABASE_PATH, (int) $state['from'] );
					$state['bytes'] += $result['next'] - (int) $state['from'];
					$state['from']   = $result['done'] ? 0 : $result['next'];
					$state['offset'] = $writer->offset();
				} while ( ! $result['done'] && microtime( true ) < $deadline );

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
				sprintf( 'Packing files: %s of %s', size_format( (int) $state['bytes'], 1 ), size_format( (int) $state['total'], 1 ) )
			);
		}

		foreach ( (array) $state['warnings'] as $warning ) {
			$log->warning( (string) $warning );
		}

		return StepResult::done( sprintf( 'Packed %s files and the database (%s).', number_format( (int) $state['files'] ), size_format( (int) $state['bytes'], 1 ) ) );
	}

	/**
	 * Deletes the unfinished archive.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$preflight = $job->state( Preflight::NAME );

		if ( null !== $preflight && $job->status() !== Job::DONE ) {
			self::remove( (string) $preflight['archive'] );
		}
	}

	/**
	 * Adds files from the list, one part at a time, until the list ends or the deadline.
	 *
	 * @param Writer               $writer   Archive writer.
	 * @param array<string, mixed> $state    Step state.
	 * @param array<int, mixed>    $roots    Scan roots (path, as).
	 * @param string               $list_file File list path.
	 * @param float                $deadline Deadline.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file list cannot be read.
	 */
	private function add_files( Writer $writer, array $state, array $roots, string $list_file, float $deadline ): array {
		$handle = is_file( $list_file ) ? fopen( $list_file, 'rb' ) : false;

		if ( false === $handle ) {
			throw new \RuntimeException( 'The file list is missing.' );
		}

		try {
			fseek( $handle, (int) $state['list_offset'] );

			while ( microtime( true ) < $deadline ) {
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

				$source = self::absolute( $path, $roots );

				if ( null === $source || ! is_file( $source ) || ! is_readable( $source ) ) {
					$state                = self::warn( $state, sprintf( 'Skipped %s: it was deleted or became unreadable after the scan.', $path ) );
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
				} while ( ! $result['done'] && microtime( true ) < $deadline );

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
	 * The absolute path of an archive path, using the scan roots (longest match wins).
	 *
	 * @param string            $path  Archive path.
	 * @param array<int, mixed> $roots Scan roots.
	 */
	private static function absolute( string $path, array $roots ): ?string {
		$best = null;

		foreach ( $roots as $root ) {
			$as = (string) ( $root['as'] ?? '' );

			if ( ( $path === $as || str_starts_with( $path, $as . '/' ) ) && ( null === $best || strlen( $as ) > strlen( (string) $best['as'] ) ) ) {
				$best = $root;
			}
		}

		return null === $best ? null : $best['path'] . substr( $path, strlen( (string) $best['as'] ) );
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
