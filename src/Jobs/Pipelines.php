<?php
/**
 * Which steps each kind of job runs.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

use Zipline\Jobs\Steps\ArchiveFiles;
use Zipline\Jobs\Steps\DiscardImport;
use Zipline\Jobs\Steps\DumpDatabase;
use Zipline\Jobs\Steps\ExtractFiles;
use Zipline\Jobs\Steps\FinishImport;
use Zipline\Jobs\Steps\ImportDatabase;
use Zipline\Jobs\Steps\Preflight;
use Zipline\Jobs\Steps\RewriteData;
use Zipline\Jobs\Steps\ScanFiles;
use Zipline\Jobs\Steps\SwapTables;
use Zipline\Jobs\Steps\UnpackDatabase;
use Zipline\Jobs\Steps\ValidateArchive;
use Zipline\Jobs\Steps\VerifyData;
use Zipline\Jobs\Steps\WriteManifest;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Job types, their steps in order, and the runner that knows every step.
 */
final class Pipelines {

	public const EXPORT = 'export';

	public const IMPORT = 'import';

	/**
	 * A dry-run import: everything up to the row-count check, in temporary
	 * tables, then thrown away. Files are not written.
	 */
	public const CHECK = 'check';

	/**
	 * Step names for a job type.
	 *
	 * @param string $type Job type.
	 * @return list<string>
	 * @throws JobException When the type is unknown.
	 */
	public static function steps_for( string $type ): array {
		return match ( $type ) {
			self::EXPORT => array( Preflight::NAME, ScanFiles::NAME, DumpDatabase::NAME, ArchiveFiles::NAME, WriteManifest::NAME ),
			self::IMPORT => array( ValidateArchive::NAME, UnpackDatabase::NAME, ImportDatabase::NAME, RewriteData::NAME, VerifyData::NAME, ExtractFiles::NAME, SwapTables::NAME, FinishImport::NAME ),
			self::CHECK  => array( ValidateArchive::NAME, UnpackDatabase::NAME, ImportDatabase::NAME, RewriteData::NAME, VerifyData::NAME, DiscardImport::NAME ),
			default      => throw new JobException( sprintf( 'Unknown job type "%s".', $type ) ),
		};
	}

	/**
	 * What a job has produced so far, for people: the archive an export wrote,
	 * or where an import came from, its warnings and whether the swap happened
	 * (after which everyone must log in again with the source site's accounts).
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 */
	public static function result( Job $job ): array {
		if ( self::EXPORT === $job->type() ) {
			$manifest = $job->state( WriteManifest::NAME );

			return array(
				'archive' => null === $manifest ? null : array(
					'name' => basename( (string) ( $manifest['archive'] ?? '' ) ),
					'size' => (int) ( $manifest['size'] ?? 0 ),
				),
			);
		}

		if ( self::IMPORT === $job->type() || self::CHECK === $job->type() ) {
			$validate = $job->state( ValidateArchive::NAME ) ?? array();
			$manifest = is_array( $validate['manifest'] ?? null ) ? $validate['manifest'] : array();
			$site     = is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array();
			$swap     = $job->state( SwapTables::NAME );

			return array(
				'archive'  => basename( (string) $job->option( 'archive', '' ) ),
				'source'   => isset( $site['home'] ) ? (string) $site['home'] : null,
				'files'    => isset( $validate['files'] ) ? (int) $validate['files'] : null,
				'bytes'    => isset( $validate['bytes'] ) ? (int) $validate['bytes'] : null,
				'warnings' => array_values( array_map( 'strval', (array) ( $validate['warnings'] ?? array() ) ) ),
				'swapped'  => null !== $swap,
				'backup'   => null === $swap ? null : (string) ( $swap['backup_prefix'] ?? '' ),
			);
		}

		return array();
	}

	/**
	 * A runner that knows every step.
	 *
	 * @param JobStore|null $store Job storage (default: the storage folder's jobs/).
	 */
	public static function runner( ?JobStore $store = null ): Runner {
		$store = $store ?? new JobStore();
		$steps = array();

		$all = array(
			new Preflight( $store ),
			new ScanFiles( $store ),
			new DumpDatabase( $store ),
			new ArchiveFiles( $store ),
			new WriteManifest( $store ),
			new ValidateArchive( $store ),
			new UnpackDatabase( $store ),
			new ImportDatabase( $store ),
			new RewriteData( $store ),
			new VerifyData( $store ),
			new ExtractFiles( $store ),
			new SwapTables( $store ),
			new FinishImport( $store ),
			new DiscardImport( $store ),
		);

		foreach ( $all as $step ) {
			$steps[ $step->name() ] = $step;
		}

		return new Runner( $store, $steps, new Lock( Storage::path( 'jobs/.lock' ) ) );
	}
}
