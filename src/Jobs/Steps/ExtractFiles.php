<?php
/**
 * Import step 6: write the site's files into place.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Reader;
use Zipline\Filesystem\Environment;
use Zipline\Filesystem\PathMap;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Limits;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts every site file from the archive into this site's content
 * folders, one part at a time.
 *
 * This runs after the database is imported, rewritten and verified, right
 * before the swap, so files and database change as close together as
 * possible. Files the archive does not contain are left in place. This
 * site's environment files (wp-config.php, the SQLite drop-in and
 * mu-plugins, host caching drop-ins, Zipline and its storage folder) are
 * never overwritten.
 */
final class ExtractFiles extends AbstractStep {

	public const NAME = 'files';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Extracts until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$validated = (array) $job->state( ValidateArchive::NAME );
		$total     = max( 1, (int) ( $validated['bytes'] ?? 0 ) );
		$state     = $job->state( self::NAME ) ?? array(
			'offset'    => Reader::first_offset(),
			'files'     => 0,
			'bytes'     => 0,
			'protected' => 0,
			'done'      => false,
		);
		$reader    = new Reader( (string) $job->option( 'archive' ) );
		$map       = PathMap::site();
		$protected = Environment::protected_paths( Environment::current() );

		$state['done'] = true;
		$first         = true;

		foreach ( $reader->entries( (int) $state['offset'] ) as $entry ) {
			if ( ! $first && ! Limits::within( $deadline ) ) {
				$state['done'] = false;
				break;
			}

			$first = false;

			$state['offset'] = $entry->end_offset();

			if ( $entry->is_internal() ) {
				continue;
			}

			$target = $map->absolute( $entry->path );

			if ( null === $target ) {
				$log->warning( sprintf( 'Skipped %s: it is outside wp-content.', $entry->path ) );
				continue;
			}

			if ( self::is_protected( $target, $protected ) ) {
				$state['protected'] += $entry->is_last_part() ? 1 : 0;
				continue;
			}

			$reader->extract( $entry, $target );
			$state['bytes'] += $entry->part_length;

			if ( $entry->is_last_part() && ! $entry->is_directory() ) {
				++$state['files'];
			}
		}

		$job->set_state( self::NAME, $state );

		if ( ! $state['done'] ) {
			return StepResult::more( min( 0.99, $state['bytes'] / $total ), sprintf( 'Writing files: %s of %s', Bytes::format( (int) $state['bytes'], 1 ), Bytes::format( $total, 1 ) ) );
		}

		if ( $state['protected'] > 0 ) {
			$log->info( sprintf( 'Kept %d of this site’s own environment files.', $state['protected'] ) );
		}

		return StepResult::done( sprintf( 'Wrote %s files (%s).', number_format( (int) $state['files'] ), Bytes::format( (int) $state['bytes'], 1 ) ) );
	}

	/**
	 * Files cannot be put back yet (destination file backups arrive later); say so.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		if ( null !== $job->state( self::NAME ) && null === $job->state( SwapTables::NAME ) ) {
			$log->warning( 'Files already written from the archive were left in place; the database was not changed.' );
		}
	}

	/**
	 * Whether a destination path is, or is inside, a protected path.
	 *
	 * @param string   $path  Absolute path.
	 * @param string[] $paths Protected absolute paths.
	 */
	private static function is_protected( string $path, array $paths ): bool {
		$path = Environment::normalize( $path );

		foreach ( $paths as $item ) {
			if ( $path === $item || str_starts_with( $path, $item . '/' ) ) {
				return true;
			}
		}

		return false;
	}
}
