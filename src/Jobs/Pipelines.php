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
use Zipline\Jobs\Steps\ConnectRemote;
use Zipline\Jobs\Steps\DiscardImport;
use Zipline\Jobs\Steps\DownloadArchive;
use Zipline\Jobs\Steps\DumpDatabase;
use Zipline\Jobs\Steps\ExtractFiles;
use Zipline\Jobs\Steps\FinishImport;
use Zipline\Jobs\Steps\FinishPull;
use Zipline\Jobs\Steps\FinishPush;
use Zipline\Jobs\Steps\ImportDatabase;
use Zipline\Jobs\Steps\Preflight;
use Zipline\Jobs\Steps\RemoteExport;
use Zipline\Jobs\Steps\RemoteImport;
use Zipline\Jobs\Steps\RemoteRollback;
use Zipline\Jobs\Steps\FinishRollback;
use Zipline\Jobs\Steps\RestoreDatabase;
use Zipline\Jobs\Steps\RestoreFiles;
use Zipline\Jobs\Steps\RewriteData;
use Zipline\Jobs\Steps\ScanFiles;
use Zipline\Jobs\Steps\SwapTables;
use Zipline\Jobs\Steps\UnpackDatabase;
use Zipline\Jobs\Steps\UploadArchive;
use Zipline\Jobs\Steps\ValidateArchive;
use Zipline\Jobs\Steps\VerifyData;
use Zipline\Jobs\Steps\WriteManifest;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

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
	 * Undoes the newest import: puts its replaced files back, then its
	 * backed-up database (option "backup": the zlb_ prefix).
	 */
	public const ROLLBACK = 'rollback';

	/**
	 * Sends this site to another one over a connection (option "connection")
	 * and has it imported there: checks the other site first, exports, sends
	 * the archive, follows the remote import, then tidies up.
	 */
	public const PUSH = 'push';

	/**
	 * Brings another site here over a connection (option "connection"):
	 * checks it, has it export itself, downloads the archive (to option
	 * "archive"), then imports it like an uploaded one.
	 */
	public const PULL = 'pull';

	/**
	 * Undoes a push on the other site (options "connection" and
	 * "remote_job", the import the push started there).
	 */
	public const UNDO_PUSH = 'undo_push';

	/**
	 * A job type as words for the middle of a sentence ("Another export is
	 * still in progress"), in the admin's language. Unknown types come back
	 * as they are.
	 *
	 * @param string $type Job type.
	 */
	public static function label( string $type ): string {
		return match ( $type ) {
			self::EXPORT    => _x( 'export', 'job type, in a sentence', 'zipline' ),
			self::IMPORT    => _x( 'import', 'job type, in a sentence', 'zipline' ),
			self::CHECK     => _x( 'check', 'job type, in a sentence', 'zipline' ),
			self::ROLLBACK  => _x( 'rollback', 'job type, in a sentence', 'zipline' ),
			self::PUSH      => _x( 'push', 'job type, in a sentence', 'zipline' ),
			self::PULL      => _x( 'pull', 'job type, in a sentence', 'zipline' ),
			self::UNDO_PUSH => _x( 'undo of a push', 'job type, in a sentence', 'zipline' ),
			default         => $type,
		};
	}

	/**
	 * Step names for a job type.
	 *
	 * @param string $type Job type.
	 * @return list<string>
	 * @throws JobException When the type is unknown.
	 */
	public static function steps_for( string $type ): array {
		return match ( $type ) {
			self::EXPORT   => array( Preflight::NAME, ScanFiles::NAME, DumpDatabase::NAME, ArchiveFiles::NAME, WriteManifest::NAME ),
			self::IMPORT   => array( ValidateArchive::NAME, UnpackDatabase::NAME, ImportDatabase::NAME, RewriteData::NAME, VerifyData::NAME, ExtractFiles::NAME, SwapTables::NAME, FinishImport::NAME ),
			self::CHECK    => array( ValidateArchive::NAME, UnpackDatabase::NAME, ImportDatabase::NAME, RewriteData::NAME, VerifyData::NAME, DiscardImport::NAME ),
			self::ROLLBACK => array( RestoreFiles::NAME, RestoreDatabase::NAME, FinishRollback::NAME ),
			self::UNDO_PUSH => array( ConnectRemote::NAME, RemoteRollback::NAME ),
			self::PULL     => array( ConnectRemote::NAME, RemoteExport::NAME, DownloadArchive::NAME, ValidateArchive::NAME, UnpackDatabase::NAME, ImportDatabase::NAME, RewriteData::NAME, VerifyData::NAME, ExtractFiles::NAME, SwapTables::NAME, FinishImport::NAME, FinishPull::NAME ),
			self::PUSH     => array( ConnectRemote::NAME, Preflight::NAME, ScanFiles::NAME, DumpDatabase::NAME, ArchiveFiles::NAME, WriteManifest::NAME, UploadArchive::NAME, RemoteImport::NAME, FinishPush::NAME ),
			default        => throw new JobException(
				sprintf(
					/* translators: %s: job type. */
					__( 'Unknown job type "%s".', 'zipline' ),
					$type
				)
			),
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

		if ( self::PUSH === $job->type() ) {
			$connect  = $job->state( ConnectRemote::NAME ) ?? array();
			$manifest = $job->state( WriteManifest::NAME );
			$remote   = $job->state( RemoteImport::NAME ) ?? array();
			$imported = is_array( $remote['result'] ?? null ) ? $remote['result'] : array();
			$finish   = $job->state( FinishPush::NAME );
			$local    = null === $manifest ? '' : (string) ( $manifest['archive'] ?? '' );

			return array(
				'connection' => (string) $job->option( 'connection', '' ),
				'remote'     => isset( $connect['home'] ) ? array(
					'home'   => (string) $connect['home'],
					'name'   => (string) ( $connect['name'] ?? '' ),
					'engine' => (string) ( $connect['engine'] ?? '' ),
				) : null,
				// The local archive, while it exists: after a failed push it can be downloaded instead.
				'archive'    => '' !== $local && is_file( $local ) ? array(
					'name' => basename( $local ),
					'size' => (int) ( $manifest['size'] ?? 0 ),
				) : null,
				'sent'       => (int) ( $job->state( UploadArchive::NAME )['offset'] ?? 0 ),
				'remoteJob'  => isset( $remote['job'] ) ? (string) $remote['job'] : null,
				'swapped'    => ! empty( $imported['swapped'] ),
				'backup'     => isset( $imported['backup'] ) ? (string) $imported['backup'] : null,
				'warnings'   => array_values( array_map( 'strval', (array) ( $imported['warnings'] ?? array() ) ) ),
				'done'       => null !== $finish,
			);
		}

		if ( self::IMPORT === $job->type() || self::CHECK === $job->type() ) {
			return self::import_result( $job );
		}

		if ( self::UNDO_PUSH === $job->type() ) {
			$connect  = $job->state( ConnectRemote::NAME ) ?? array();
			$rollback = $job->state( RemoteRollback::NAME ) ?? array();
			$result   = is_array( $rollback['result'] ?? null ) ? $rollback['result'] : array();

			return array(
				'connection' => (string) $job->option( 'connection', '' ),
				'remote'     => isset( $connect['home'] ) ? array(
					'home'   => (string) $connect['home'],
					'name'   => (string) ( $connect['name'] ?? '' ),
					'engine' => (string) ( $connect['engine'] ?? '' ),
				) : null,
				'remoteJob'  => isset( $rollback['job'] ) ? (string) $rollback['job'] : null,
				'restored'   => (int) ( $result['restored'] ?? 0 ),
				'removed'    => (int) ( $result['removed'] ?? 0 ),
				'database'   => ! empty( $result['database'] ),
			);
		}

		if ( self::PULL === $job->type() ) {
			$connect  = $job->state( ConnectRemote::NAME ) ?? array();
			$download = $job->state( DownloadArchive::NAME ) ?? array();

			return array(
				'connection' => (string) $job->option( 'connection', '' ),
				'remote'     => isset( $connect['home'] ) ? array(
					'home'   => (string) $connect['home'],
					'name'   => (string) ( $connect['name'] ?? '' ),
					'engine' => (string) ( $connect['engine'] ?? '' ),
				) : null,
				'remoteJob'  => isset( $job->state( RemoteExport::NAME )['job'] ) ? (string) $job->state( RemoteExport::NAME )['job'] : null,
				'downloaded' => (int) ( $download['offset'] ?? 0 ),
				'size'       => RemoteExport::archive( $job )['size'] ?? null,
				'kept'       => ! empty( $job->state( FinishPull::NAME )['kept'] ),
			) + self::import_result( $job );
		}

		if ( self::ROLLBACK === $job->type() ) {
			$files = $job->state( RestoreFiles::NAME ) ?? array();

			return array(
				'backup'   => (string) $job->option( 'backup', '' ),
				'restored' => (int) ( $files['restored'] ?? 0 ),
				'removed'  => (int) ( $files['removed'] ?? 0 ),
				'database' => null !== $job->state( RestoreDatabase::NAME ),
			);
		}

		return array();
	}

	/**
	 * What an import (or the import part of a pull) has done so far.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 */
	private static function import_result( Job $job ): array {
			$validate = $job->state( ValidateArchive::NAME ) ?? array();
			$manifest = is_array( $validate['manifest'] ?? null ) ? $validate['manifest'] : array();
			$site     = is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array();
			$swap     = $job->state( SwapTables::NAME );
			$written  = $job->state( ExtractFiles::NAME ) ?? array();

			return array(
				'archive'  => basename( (string) $job->option( 'archive', '' ) ),
				'source'   => isset( $site['home'] ) ? (string) $site['home'] : null,
				'files'    => isset( $validate['files'] ) ? (int) $validate['files'] : null,
				'bytes'    => isset( $validate['bytes'] ) ? (int) $validate['bytes'] : null,
				'warnings' => array_values( array_map( 'strval', (array) ( $validate['warnings'] ?? array() ) ) ),
				'swapped'  => null !== $swap,
				'backup'   => null === $swap ? null : (string) ( $swap['backup_prefix'] ?? '' ),
				'replaced' => (int) ( $written['replaced'] ?? 0 ),
				'added'    => (int) ( $written['added'] ?? 0 ),
			);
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
			new RestoreFiles( $store ),
			new RestoreDatabase( $store ),
			new FinishRollback( $store ),
			new ConnectRemote( $store ),
			new UploadArchive( $store ),
			new RemoteImport( $store ),
			new FinishPush( $store ),
			new RemoteExport( $store ),
			new DownloadArchive( $store ),
			new FinishPull( $store ),
			new RemoteRollback( $store ),
		);

		foreach ( $all as $step ) {
			$steps[ $step->name() ] = $step;
		}

		return new Runner( $store, $steps, new Lock( Storage::path( 'jobs/.lock' ) ) );
	}
}
