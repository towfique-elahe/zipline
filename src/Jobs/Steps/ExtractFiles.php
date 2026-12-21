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
use Zipline\Filesystem\FileSnapshot;
use Zipline\Filesystem\PathMap;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Backups;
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
 *
 * Every file it replaces is first moved aside into a snapshot, and every
 * file and folder it adds is noted there (see FileSnapshot). If the import
 * stops before the swap, cleanup() puts the files back; after the swap the
 * snapshot is kept with the database backup, for rollback.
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
		$state    += array(
			'journal'  => 0,
			'replaced' => 0,
			'added'    => 0,
			'kept'     => 0,
		);
		$reader    = new Reader( (string) $job->option( 'archive' ) );
		$map       = PathMap::site();
		$protected = Environment::protected_paths( Environment::current() );
		$snapshot  = Backups::snapshot( $job->id() );

		$snapshot->open( (int) $state['journal'] );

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
				$log->warning(
					sprintf(
						/* translators: %s: file path in the archive. */
						__( 'Skipped %s: it is outside wp-content.', 'zipline' ),
						$entry->path
					)
				);
				continue;
			}

			if ( self::is_protected( $target, $protected ) ) {
				$state['protected'] += $entry->is_last_part() ? 1 : 0;
				continue;
			}

			// A file where this site has a folder (wp-content/plugins, say) would
			// move the whole folder aside, Zipline and the database driver with it.
			if ( ! $entry->is_directory() && is_dir( $target ) && ! is_link( $target ) ) {
				if ( 0 === $entry->part_offset ) {
					$log->warning(
						sprintf(
							/* translators: %s: file path in the archive. */
							__( 'Skipped %s: this site has a folder there.', 'zipline' ),
							$entry->path
						)
					);
				}
				continue;
			}

			if ( 0 === $entry->part_offset ) {
				[ $kind, $kept ] = $snapshot->before_write( $target, $entry->path, $entry->is_directory() );

				$state['replaced'] += FileSnapshot::REPLACED === $kind ? 1 : 0;
				$state['added']    += FileSnapshot::ADDED === $kind ? 1 : 0;
				$state['kept']     += $kept;
			}

			$reader->extract( $entry, $target );
			$state['bytes'] += $entry->part_length;

			if ( $entry->is_last_part() && ! $entry->is_directory() ) {
				++$state['files'];
			}
		}

		$state['journal'] = $snapshot->size();
		$job->set_state( self::NAME, $state );

		if ( ! $state['done'] ) {
			return StepResult::more(
				min( 0.99, $state['bytes'] / $total ),
				sprintf(
					/* translators: 1: size written so far, such as 12.3 MB, 2: total size. */
					__( 'Writing files: %1$s of %2$s', 'zipline' ),
					Bytes::format( (int) $state['bytes'], 1 ),
					Bytes::format( $total, 1 )
				)
			);
		}

		if ( $state['protected'] > 0 ) {
			$log->info(
				sprintf(
					/* translators: %s: number of files. */
					_n( 'Kept %s of this site’s own environment files.', 'Kept %s of this site’s own environment files.', (int) $state['protected'], 'zipline' ),
					number_format_i18n( (int) $state['protected'] )
				)
			);
		}

		$snapshot->write_summary( (int) $state['replaced'], (int) $state['added'], (int) $state['kept'] );
		$log->info(
			sprintf(
				/* translators: 1: number of files replaced, 2: their size, such as 12.3 MB, 3: number of files added. */
				_n( 'Kept the %1$s file this import replaced (%2$s) and noted the %3$s it added, for rollback.', 'Kept the %1$s files this import replaced (%2$s) and noted the %3$s it added, for rollback.', (int) $state['replaced'], 'zipline' ),
				number_format_i18n( (int) $state['replaced'] ),
				Bytes::format( (int) $state['kept'], 1 ),
				number_format_i18n( (int) $state['added'] )
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: 1: number of files, 2: their size, such as 53.0 MB. */
				_n( 'Wrote %1$s file (%2$s).', 'Wrote %1$s files (%2$s).', (int) $state['files'], 'zipline' ),
				number_format_i18n( (int) $state['files'] ),
				Bytes::format( (int) $state['bytes'], 1 )
			)
		);
	}

	/**
	 * When the import stops before the swap, puts back every file it replaced
	 * and removes every file it added, so the site is as it was. After the
	 * swap the snapshot stays, for rollback.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$snapshot = Backups::snapshot( $job->id() );

		// The journal, not the saved progress, says what changed: a request
		// that died in this step's first slice saved no progress at all.
		if ( null !== $job->state( SwapTables::NAME ) || ! $snapshot->exists() ) {
			return;
		}

		$cursor = $snapshot->restore( FileSnapshot::start(), INF );

		$snapshot->delete();
		$log->info(
			sprintf(
				/* translators: 1: number of files put back, 2: number of files removed. */
				_n( 'Put back %1$s file the import had replaced and removed %2$s it had added.', 'Put back %1$s files the import had replaced and removed %2$s it had added.', (int) $cursor['restored'], 'zipline' ),
				number_format_i18n( (int) $cursor['restored'] ),
				number_format_i18n( (int) $cursor['removed'] )
			)
		);
	}

	/**
	 * Whether a destination path is, or is inside, a protected path.
	 *
	 * Compared without case: on macOS and Windows (where WordPress Studio
	 * runs) wp-content/Plugins/Zipline is the same folder as
	 * wp-content/plugins/zipline.
	 *
	 * @param string   $path  Absolute path.
	 * @param string[] $paths Protected absolute paths.
	 */
	private static function is_protected( string $path, array $paths ): bool {
		$path = strtolower( Environment::normalize( $path ) );

		foreach ( $paths as $item ) {
			$item = strtolower( Environment::normalize( $item ) );

			if ( $path === $item || str_starts_with( $path, $item . '/' ) ) {
				return true;
			}
		}

		return false;
	}
}
