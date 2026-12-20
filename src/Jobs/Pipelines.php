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
			default      => throw new JobException( sprintf( 'Unknown job type "%s".', $type ) ),
		};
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
		);

		foreach ( $all as $step ) {
			$steps[ $step->name() ] = $step;
		}

		return new Runner( $store, $steps, new Lock( Storage::path( 'jobs/.lock' ) ) );
	}
}
