<?php
/**
 * WP-CLI commands: wp zipline … (in WordPress Studio: studio wp zipline …).
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Cli;

use Zipline\Database\EngineDetector;
use Zipline\Database\Exporter;
use Zipline\Database\Importer;
use Zipline\Database\PrefixRewriter;
use Zipline\Database\TableSwapper;
use Zipline\Database\Target\TargetInterface;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\ImportPreview;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobException;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\Steps\ArchiveFiles;
use Zipline\Jobs\Steps\SwapTables;
use Zipline\Jobs\Steps\WriteManifest;
use Zipline\Remote\Client;
use Zipline\Remote\ConnectionKey;
use Zipline\Remote\Connections;
use Zipline\Remote\RemoteException;
use Zipline\Remote\SiteKey;
use Zipline\Replace\ReplacePairs;
use Zipline\Replace\TableReplacer;
use Zipline\Support\Archives;
use Zipline\Support\Backups;
use Zipline\Support\Bytes;
use Zipline\Support\Compatibility;
use Zipline\Support\DownloadLinks;
use Zipline\Support\Settings;
use Zipline\Support\Storage;
use Zipline\Support\SwapRecords;

defined( 'ABSPATH' ) || exit;

/**
 * Move a WordPress site to any host: between WordPress Studio (SQLite),
 * MySQL and MariaDB, as one .zipline archive.
 *
 * ## EXAMPLES
 *
 *     # In WordPress Studio, export the whole site
 *     $ studio wp zipline export
 *
 *     # On the live site, check the archive, then import it
 *     $ wp zipline import furnible.zipline --dry-run
 *     $ wp zipline import furnible.zipline
 *
 *     # Undo the last import
 *     $ wp zipline rollback
 *
 *     # Or move it directly: create a key on the live site…
 *     $ wp zipline connection create-key
 *     # …add it in Studio, then push (or pull)
 *     $ studio wp zipline connection add --label=live < key.txt
 *     $ studio wp zipline push live
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 * @phpstan-import-type Cursor from TableReplacer as ReplaceCursor
 */
final class Command {

	/**
	 * Seconds of work per step. The CLI has no request timeout, but steps keep
	 * progress output moving and mirror how the admin screen runs jobs.
	 */
	private const STEP_SECONDS = 5.0;

	/**
	 * Export flags, which map to job options (skip-media → skip_media).
	 */
	private const EXPORT_FLAGS = array( 'skip-media', 'skip-inactive-plugins', 'skip-inactive-themes', 'skip-spam', 'skip-revisions', 'skip-transients' );

	/**
	 * Exports the whole site (database and wp-content) as one .zipline archive.
	 *
	 * Works the same on SQLite (WordPress Studio), MySQL and MariaDB: the
	 * database travels as standard SQL, so the archive imports into any of
	 * them. wp-config.php, WordPress itself and this server's own setup
	 * (Studio's SQLite files, cache drop-ins, Zipline) never travel.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to put the archive (a file, or a folder). Default: Zipline's storage folder, where the admin screen lists it.
	 *
	 * [--skip-media]
	 * : Leave out wp-content/uploads.
	 *
	 * [--skip-inactive-plugins]
	 * : Leave out plugins that are switched off.
	 *
	 * [--skip-inactive-themes]
	 * : Leave out themes other than the active one and its parent.
	 *
	 * [--skip-spam]
	 * : Leave out spam and trashed comments.
	 *
	 * [--skip-revisions]
	 * : Leave out post revisions.
	 *
	 * [--skip-transients]
	 * : Leave out cached transients (the import clears them anyway).
	 *
	 * [--exclude-paths=<patterns>]
	 * : Comma-separated paths to leave out: a folder ends with a slash (wp-content/uploads/2019/); a file name such as *.mp4 matches anywhere.
	 *
	 * [--db-only]
	 * : Export only the database, as a .sql file (for `wp zipline import --db-only`).
	 *
	 * [--exclude=<tables>]
	 * : With --db-only: comma-separated tables to leave out.
	 *
	 * [--include=<tables>]
	 * : With --db-only: comma-separated tables without the site's table prefix to export too.
	 *
	 * [--structure-only=<tables>]
	 * : With --db-only: comma-separated tables to export without their rows.
	 *
	 * ## EXAMPLES
	 *
	 *     $ studio wp zipline export
	 *     $ wp zipline export ~/backups/ --skip-revisions --skip-transients
	 *     $ wp zipline export --exclude-paths=wp-content/uploads/2019/,*.mp4
	 *     $ wp zipline export site.sql --db-only
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function export( array $args, array $assoc_args ): void {
		if ( ! empty( $assoc_args['db-only'] ) ) {
			$this->export_database( $args, $assoc_args );
			return;
		}

		foreach ( array( 'exclude', 'include', 'structure-only' ) as $option ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				\WP_CLI::error(
					sprintf(
						/* translators: %s: a command-line option name, such as exclude. */
						__( '--%s picks database tables and works with --db-only. To leave files out, use --exclude-paths.', 'zipline' ),
						$option
					)
				);
			}
		}

		$options = array( 'exclude' => isset( $assoc_args['exclude-paths'] ) ? self::list_option( $assoc_args, 'exclude-paths' ) : Settings::get()['exclude'] );
		foreach ( self::EXPORT_FLAGS as $flag ) {
			$options[ str_replace( '-', '_', $flag ) ] = ! empty( $assoc_args[ $flag ] );
		}

		$started = microtime( true );
		$job     = self::follow( self::start( Pipelines::EXPORT, $options ) );

		self::report( $job, $started, $args[0] ?? null );
	}

	/**
	 * Replaces this site with the one in a .zipline archive.
	 *
	 * The database is loaded into temporary tables first, so the site keeps
	 * working while it imports. The table prefix, the old address and the old
	 * folders are updated everywhere (serialized and page-builder data
	 * included), row counts are checked, the archive's wp-content files are
	 * written, and the new tables are swapped in at once. The tables they
	 * replace are kept as a backup: undo with `wp zipline rollback`.
	 *
	 * This site's wp-config.php and server setup stay as they are. Files the
	 * archive doesn't have stay too; files it does have are overwritten, and
	 * the ones they replace are kept with the backup.
	 *
	 * After the import, log in with a user account from the imported site.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : A .zipline archive (or, with --db-only, an SQL file from `wp zipline export --db-only`).
	 *
	 * [--dry-run]
	 * : Check the archive: import, rewrite and count everything in temporary tables, then throw them away. Writes no files and changes nothing.
	 *
	 * [--replace-guids]
	 * : Also update post GUIDs. WordPress treats them as permanent IDs, so they are left alone by default.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--db-only]
	 * : The file is an SQL dump: replace the database only.
	 *
	 * [--old-url=<url>]
	 * : With --db-only: the exported site's URL, if the file does not record it.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline import furnible.zipline --dry-run
	 *     $ wp zipline import furnible.zipline --yes
	 *     $ wp zipline import furnible.sql --db-only
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function import( array $args, array $assoc_args ): void {
		if ( ! empty( $assoc_args['db-only'] ) ) {
			$this->import_database( $args, $assoc_args );
			return;
		}

		if ( isset( $assoc_args['old-url'] ) ) {
			\WP_CLI::error( __( '--old-url works with --db-only. Archives record their own address.', 'zipline' ) );
		}

		$path = realpath( $args[0] );

		if ( false === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot read %s.', 'zipline' ),
					$args[0]
				)
			);
		}

		if ( str_ends_with( strtolower( $path ), '.sql' ) ) {
			\WP_CLI::error( __( 'This looks like a database dump. Import it with --db-only.', 'zipline' ) );
		}

		$preview = ImportPreview::of( $path );

		if ( empty( $preview['importable'] ) || ! isset( $preview['source'], $preview['destination'] ) ) {
			\WP_CLI::error( (string) ( $preview['problem'] ?? __( 'This archive cannot be imported here.', 'zipline' ) ) );
		}

		self::print_preview( $preview );

		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( ! $dry_run ) {
			\WP_CLI::confirm(
				sprintf(
					/* translators: 1: this site's address, 2: the address of the site in the archive. */
					__( 'Replace %1$s with the site from %2$s? The database is replaced and wp-content files are overwritten; the current database and the replaced files are kept as a backup.', 'zipline' ),
					home_url(),
					(string) $preview['source']['home']
				),
				$assoc_args
			);
		}

		$started = microtime( true );
		$job     = self::follow(
			self::start(
				$dry_run ? Pipelines::CHECK : Pipelines::IMPORT,
				array(
					'archive'       => $path,
					'replace_guids' => ! empty( $assoc_args['replace-guids'] ),
				)
			),
			array_map( 'strval', (array) $preview['warnings'] )
		);

		self::report( $job, $started, null );
	}

	/**
	 * Lists Zipline jobs (exports, imports, checks, pushes, pulls, rollbacks), newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline jobs
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function jobs( array $args, array $assoc_args ): void {
		unset( $args );

		$items = array();
		foreach ( ( new JobStore() )->all() as $job ) {
			$data    = $job->to_array();
			$items[] = array(
				'id'       => $job->id(),
				'type'     => $job->type(),
				'status'   => $job->status(),
				'step'     => $job->current_step() ?? '-',
				'progress' => sprintf( '%d%%', (int) floor( $job->progress() * 100 ) ),
				'updated'  => gmdate( 'Y-m-d H:i', (int) $data['updated'] ) . ' UTC',
				'message'  => $job->error() ?? $job->message(),
			);
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( array() === $items && 'table' === $format ) {
			\WP_CLI::log( __( 'No jobs.', 'zipline' ) );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $items, array( 'id', 'type', 'status', 'step', 'progress', 'updated', 'message' ) );
	}

	/**
	 * Carries on with a job that stopped part-way.
	 *
	 * Use it after Ctrl+C, a lost SSH session or a closed admin tab: the job
	 * continues from its last saved step.
	 *
	 * ## OPTIONS
	 *
	 * [<job>]
	 * : Job ID, as `wp zipline jobs` lists. Default: the job in progress.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline resume
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function resume( array $args, array $assoc_args ): void {
		unset( $assoc_args );

		$job = self::find_job( $args[0] ?? null );

		if ( $job->is_finished() ) {
			\WP_CLI::log(
				sprintf(
					/* translators: 1: job ID, 2: job status, such as done or cancelled. */
					__( 'Job %1$s has already stopped (%2$s).', 'zipline' ),
					$job->id(),
					$job->status()
				)
			);
			return;
		}

		\WP_CLI::log(
			sprintf(
				/* translators: 1: job type, such as export or pull, 2: job ID, 3: step name, such as archive_files. */
				__( 'Resuming %1$s job %2$s at "%3$s".', 'zipline' ),
				Pipelines::label( $job->type() ),
				$job->id(),
				$job->current_step()
			)
		);

		$started = microtime( true );
		self::report( self::follow( $job ), $started, null );
	}

	/**
	 * Cancels a job in progress and cleans up after it.
	 *
	 * Before an import switches databases, cancelling leaves this site's
	 * database untouched; files the import already wrote stay.
	 *
	 * ## OPTIONS
	 *
	 * [<job>]
	 * : Job ID, as `wp zipline jobs` lists. Default: the job in progress.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline cancel
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function cancel( array $args, array $assoc_args ): void {
		unset( $assoc_args );

		$job = self::find_job( $args[0] ?? null );

		if ( $job->is_finished() ) {
			\WP_CLI::log(
				sprintf(
					/* translators: 1: job ID, 2: job status, such as done or cancelled. */
					__( 'Job %1$s has already stopped (%2$s).', 'zipline' ),
					$job->id(),
					$job->status()
				)
			);
			return;
		}

		if ( SwapTables::begun( $job ) ) {
			\WP_CLI::error( __( 'This import has already switched databases, so there is nothing to cancel. Let it finish with `wp zipline resume`, or undo it with `wp zipline rollback`.', 'zipline' ) );
		}

		try {
			$job = Pipelines::runner()->cancel( $job->id() );
		} catch ( JobException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		if ( $job->is_finished() ) {
			\WP_CLI::success(
				sprintf(
					/* translators: 1: job type, such as export or pull, 2: job ID. */
					__( 'Cancelled %1$s job %2$s and cleaned up after it.', 'zipline' ),
					Pipelines::label( $job->type() ),
					$job->id()
				)
			);
		} else {
			\WP_CLI::success(
				sprintf(
					/* translators: %s: job ID. */
					__( 'Asked the request working on %s to stop. It stops after its current piece of work.', 'zipline' ),
					$job->id()
				)
			);
		}
	}

	/**
	 * `wp zipline export --db-only`: the database as one MySQL-dialect SQL file.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	private function export_database( array $args, array $assoc_args ): void {

		$path    = $args[0] ?? Storage::path( 'archives/' . self::site_slug() . '-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.sql' );
		$started = microtime( true );
		$uploads = wp_upload_dir( null, false );

		if ( ! Storage::ensure() ) {
			\WP_CLI::error( __( 'Zipline cannot create its storage folder. Check that wp-content is writable.', 'zipline' ) );
		}

		try {
			$cursor = Exporter::start(
				$path,
				EngineDetector::detect(),
				array(
					'include'        => self::list_option( $assoc_args, 'include' ),
					'exclude'        => self::list_option( $assoc_args, 'exclude' ),
					'structure_only' => self::list_option( $assoc_args, 'structure-only' ),
					'meta'           => array(
						'Home URL'     => home_url(),
						'Site URL'     => site_url(),
						'Path'         => ABSPATH,
						'Uploads path' => (string) $uploads['basedir'],
					),
				)
			);

			$bar = \WP_CLI\Utils\make_progress_bar(
				sprintf(
					/* translators: %s: number of tables. */
					_n( 'Exporting %s table', 'Exporting %s tables', count( $cursor['tables'] ), 'zipline' ),
					number_format_i18n( count( $cursor['tables'] ) )
				),
				count( $cursor['tables'] )
			);
			$done = 0;

			while ( ! $cursor['done'] ) {
				$cursor = Exporter::step( $cursor, microtime( true ) + self::STEP_SECONDS );
				$bar->tick( $cursor['index'] - $done );
				$done = $cursor['index'];
			}

			$bar->finish();
		} catch ( \Throwable $e ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: error message. */
					__( 'Export failed: %s', 'zipline' ),
					$e->getMessage()
				)
			);
		}

		foreach ( $cursor['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of tables, 2: number of rows, 3: file size, such as 12.5 MB, 4: time taken, such as 2.4s, 5: file path. */
				__( 'Exported %1$s tables and %2$s rows (%3$s) in %4$s to %5$s', 'zipline' ),
				number_format_i18n( count( $cursor['tables'] ) ),
				number_format_i18n( array_sum( $cursor['rows'] ) ),
				Bytes::format( (int) filesize( $path ), 1 ),
				self::elapsed( $started ),
				$path
			)
		);
	}

	/**
	 * `wp zipline import <file.sql> --db-only`: replaces the database only,
	 * through temporary tables and a swap, keeping the old tables as a backup.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	private function import_database( array $args, array $assoc_args ): void {
		global $wpdb;

		$file    = $args[0];
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$started = microtime( true );

		if ( ! is_readable( $file ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot read %s.', 'zipline' ),
					$file
				)
			);
		}

		$header   = Importer::read_header( $file );
		$old_home = (string) ( $assoc_args['old-url'] ?? $header['Home URL'] ?? '' );
		$old_site = (string) ( $header['Site URL'] ?? $old_home );
		$target   = Targets::current();

		if ( '' === $old_home ) {
			\WP_CLI::error( __( 'This file does not record the exported site’s URL. Pass it with --old-url=<url>.', 'zipline' ) );
		}

		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:" and "To:" line up. 1: site address, 2: database engine, such as MySQL 8.0, 3: table prefix, such as wp_. */
				__( 'From: %1$s (%2$s, prefix %3$s)', 'zipline' ),
				$old_home,
				$header['Source engine'] ?? __( 'unknown engine', 'zipline' ),
				$header['Table prefix'] ?? '?'
			)
		);
		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:" and "To:" line up. 1: site address, 2: database engine, such as MySQL 8.0, 3: table prefix, such as wp_. */
				__( 'To:   %1$s (%2$s, prefix %3$s)', 'zipline' ),
				home_url(),
				$target->engine()->label(),
				$wpdb->prefix
			)
		);

		if ( ! $dry_run ) {
			\WP_CLI::confirm(
				sprintf(
					/* translators: %s: this site's address. */
					__( 'Replace the database of %s? Its current tables are kept as a backup.', 'zipline' ),
					home_url()
				),
				$assoc_args
			);
		}

		$cursor  = null;
		$swapped = false;

		try {
			$cursor = Importer::start( $file, $target, array( 'dest_prefix' => $wpdb->prefix ) );
			$cursor = self::run_import( $cursor, $target );

			$renamed = PrefixRewriter::for_import( $cursor, $target );
			if ( $renamed['options'] + $renamed['usermeta'] > 0 ) {
				\WP_CLI::log(
					sprintf(
						/* translators: 1: number of options, 2: number of user settings. */
						__( 'Renamed the table prefix in %1$s option(s) and %2$s user setting(s).', 'zipline' ),
						number_format_i18n( $renamed['options'] ),
						number_format_i18n( $renamed['usermeta'] )
					)
				);
			}

			$replace = self::run_replace( $cursor, $target, $old_home, $old_site, $header, ! empty( $assoc_args['replace-guids'] ) );

			foreach ( array_slice( array_merge( $cursor['warnings'], $replace['warnings'] ), 0, 20 ) as $warning ) {
				\WP_CLI::warning( $warning );
			}

			if ( $dry_run ) {
				Importer::discard( $cursor, $target );
				\WP_CLI::success(
					sprintf(
						/* translators: 1: time taken, such as 2.4s, 2: number of tables, 3: number of rows imported, 4: number of rows updated. */
						__( 'Dry run finished in %1$s: %2$s tables and %3$s rows would be imported, %4$s rows updated for the new URL. Nothing on this site changed.', 'zipline' ),
						self::elapsed( $started ),
						number_format_i18n( count( $cursor['tables'] ) ),
						number_format_i18n( array_sum( $cursor['rows'] ) ),
						number_format_i18n( array_sum( $replace['rows_changed'] ) )
					)
				);
				return;
			}

			\WP_CLI::log( __( 'Swapping the new tables in…', 'zipline' ) );
			$swap    = TableSwapper::swap( $cursor, $target, ZIPLINE_BASENAME );
			$swapped = true;

			SwapRecords::save( $swap, $old_home );
			Importer::discard( $cursor, $target );
		} catch ( \Throwable $e ) {
			if ( null !== $cursor && ! $swapped ) {
				try {
					Importer::discard( $cursor, $target );
				} catch ( \Throwable $cleanup ) {
					\WP_CLI::warning(
						sprintf(
							/* translators: %s: error message. */
							__( 'Could not remove the temporary tables: %s', 'zipline' ),
							$cleanup->getMessage()
						)
					);
				}
			}

			\WP_CLI::error(
				$swapped
					? sprintf(
						/* translators: %s: error message. */
						__( 'The new database is in place, but finishing up failed: %s', 'zipline' ),
						$e->getMessage()
					)
					: sprintf(
						/* translators: %s: error message. */
						__( 'Import failed; this site was not changed: %s', 'zipline' ),
						$e->getMessage()
					)
			);
		}

		wp_cache_flush();
		delete_option( 'rewrite_rules' );

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of tables, 2: number of rows, 3: time taken, such as 2.4s. */
				__( 'Imported %1$s tables and %2$s rows in %3$s. Log in with a user account from the imported site.', 'zipline' ),
				number_format_i18n( count( $cursor['tables'] ) ),
				number_format_i18n( array_sum( $cursor['rows'] ) ),
				self::elapsed( $started )
			)
		);
		\WP_CLI::log(
			sprintf(
				/* translators: %s: backup table prefix, such as zlb_ab12cd_. */
				__( 'The previous database is kept as %1$s*. Undo with: wp zipline rollback %1$s', 'zipline' ),
				$swap['backup_prefix']
			)
		);
	}

	/**
	 * Sends this site to another Zipline site and has it imported there.
	 *
	 * Checks the other site first, exports this one, sends the archive in
	 * signed pieces (an interrupted push carries on with `wp zipline resume`),
	 * then runs the import there and follows it. The other site keeps a backup:
	 * undo with `wp zipline undo-push`.
	 *
	 * ## OPTIONS
	 *
	 * <connection>
	 * : The other site: a connection id, name or host, as `wp zipline connection list` shows.
	 *
	 * [--skip-media]
	 * : Leave out wp-content/uploads.
	 *
	 * [--skip-inactive-plugins]
	 * : Leave out plugins that are switched off.
	 *
	 * [--skip-inactive-themes]
	 * : Leave out themes other than the active one and its parent.
	 *
	 * [--skip-spam]
	 * : Leave out spam and trashed comments.
	 *
	 * [--skip-revisions]
	 * : Leave out post revisions.
	 *
	 * [--skip-transients]
	 * : Leave out cached transients.
	 *
	 * [--exclude-paths=<patterns>]
	 * : Comma-separated paths to leave out. Default: the exclusions from Settings.
	 *
	 * [--replace-guids]
	 * : Also update post GUIDs on the other site.
	 *
	 * [--keep-archive]
	 * : Keep the archive on this site afterwards.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ studio wp zipline push live
	 *     $ studio wp zipline push example.com --skip-revisions --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function push( array $args, array $assoc_args ): void {
		$this->remote_job( Pipelines::PUSH, (string) ( $args[0] ?? '' ), $assoc_args );
	}

	/**
	 * Replaces this site with another Zipline site.
	 *
	 * Checks the other site first, has it export itself, downloads the
	 * archive in signed pieces (an interrupted pull carries on with
	 * `wp zipline resume`), then imports it here like `wp zipline import`.
	 * This site's database and replaced files are kept as a backup: undo with
	 * `wp zipline rollback`.
	 *
	 * ## OPTIONS
	 *
	 * <connection>
	 * : The other site: a connection id, name or host, as `wp zipline connection list` shows.
	 *
	 * [--skip-media]
	 * : Leave out the other site's wp-content/uploads.
	 *
	 * [--skip-inactive-plugins]
	 * : Leave out its plugins that are switched off.
	 *
	 * [--skip-inactive-themes]
	 * : Leave out its themes other than the active one and its parent.
	 *
	 * [--skip-spam]
	 * : Leave out its spam and trashed comments.
	 *
	 * [--skip-revisions]
	 * : Leave out its post revisions.
	 *
	 * [--skip-transients]
	 * : Leave out its cached transients.
	 *
	 * [--exclude-paths=<patterns>]
	 * : Comma-separated paths to leave out, besides the other site's own default exclusions.
	 *
	 * [--replace-guids]
	 * : Also update post GUIDs here.
	 *
	 * [--keep-archive]
	 * : Keep the downloaded archive afterwards.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ studio wp zipline pull live
	 *     $ studio wp zipline pull example.com --skip-media --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function pull( array $args, array $assoc_args ): void {
		$this->remote_job( Pipelines::PULL, (string) ( $args[0] ?? '' ), $assoc_args );
	}

	/**
	 * Undoes a push: the other site gets back its previous database and files.
	 *
	 * ## OPTIONS
	 *
	 * [<job>]
	 * : The push job, as `wp zipline jobs` lists. Default: the newest finished push.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ studio wp zipline undo-push
	 *
	 * @subcommand undo-push
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function undo_push( array $args, array $assoc_args ): void {
		$push = null;

		if ( isset( $args[0] ) ) {
			$push = self::find_job( $args[0] );
		} else {
			foreach ( ( new JobStore() )->all() as $candidate ) {
				if ( Pipelines::PUSH === $candidate->type() && Job::DONE === $candidate->status() ) {
					$push = $candidate;
					break;
				}
			}
		}

		$result = null === $push ? array() : Pipelines::result( $push );

		if ( null === $push || Pipelines::PUSH !== $push->type() || Job::DONE !== $push->status() || empty( $result['swapped'] ) || ! is_string( $result['remoteJob'] ?? null ) ) {
			\WP_CLI::error( __( 'There is no finished push to undo. See: wp zipline jobs', 'zipline' ) );
		}

		$connection = (string) $push->option( 'connection', '' );

		if ( null === Connections::get( $connection ) ) {
			\WP_CLI::error( __( 'The connection this push used has been removed. Add the other site again, or undo the import there with `wp zipline rollback`.', 'zipline' ) );
		}

		$home = (string) ( $result['remote']['home'] ?? '' );
		$when = gmdate( 'Y-m-d H:i', (int) $push->summary()['created'] ) . ' UTC';

		\WP_CLI::confirm(
			'' === $home
				? sprintf(
					/* translators: %s: date and time of the push, such as 2026-12-20 10:15 UTC. */
					__( 'Undo the push to the other site from %s? It gets back its previous database and files; anything changed there since is lost.', 'zipline' ),
					$when
				)
				: sprintf(
					/* translators: 1: the other site's address, 2: date and time of the push, such as 2026-12-20 10:15 UTC. */
					__( 'Undo the push to %1$s from %2$s? It gets back its previous database and files; anything changed there since is lost.', 'zipline' ),
					$home,
					$when
				),
			$assoc_args
		);

		$started = microtime( true );
		$job     = self::follow(
			self::start(
				Pipelines::UNDO_PUSH,
				array(
					'connection' => $connection,
					'remote_job' => (string) $result['remoteJob'],
				)
			)
		);

		self::report( $job, $started, null );
	}

	/**
	 * Manages this site's connection key and the sites it pushes to and pulls from.
	 *
	 * The site that can be reached (usually the live one) creates a key; the
	 * site that starts pushes and pulls (usually WordPress Studio) adds it.
	 * A key gives full control over the site that made it: pass it on STDIN
	 * rather than as an argument, so it stays out of your shell history.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : What to do.
	 * ---
	 * default: list
	 * options:
	 *   - list
	 *   - add
	 *   - check
	 *   - remove
	 *   - create-key
	 *   - revoke-key
	 * ---
	 *
	 * [<value>]
	 * : For add: the key, or - (the default) to read it from STDIN. For check and remove: a connection id, name or host.
	 *
	 * [--label=<name>]
	 * : For add: a name for the connection. Default: the other site's name.
	 *
	 * [--expires=<lifetime>]
	 * : For create-key: when the key stops working.
	 * ---
	 * default: never
	 * options:
	 *   - never
	 *   - 1h
	 *   - 1d
	 *   - 7d
	 *   - 30d
	 * ---
	 *
	 * [--porcelain]
	 * : For create-key: print only the key.
	 *
	 * [--yes]
	 * : Do not ask for confirmation when replacing or revoking the key, or removing a connection.
	 *
	 * ## EXAMPLES
	 *
	 *     # On the live site
	 *     $ wp zipline connection create-key --expires=1d
	 *
	 *     # In Studio
	 *     $ pbpaste | studio wp zipline connection add --label=live
	 *     $ studio wp zipline connection check live
	 *     $ studio wp zipline connection list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function connection( array $args, array $assoc_args ): void {
		$action = $args[0] ?? 'list';
		$value  = $args[1] ?? null;

		switch ( $action ) {
			case 'create-key':
				self::create_key( $assoc_args );
				return;

			case 'revoke-key':
				if ( null === SiteKey::get() ) {
					\WP_CLI::log( __( 'This site has no key: no other site can connect to it.', 'zipline' ) );
					return;
				}
				\WP_CLI::confirm( __( 'Revoke this site’s key? No other site can push to or pull from it until you create a new one.', 'zipline' ), $assoc_args );
				SiteKey::revoke();
				\WP_CLI::success( __( 'Revoked. No other site can connect to this one.', 'zipline' ) );
				return;

			case 'add':
				$text = null === $value || '-' === $value ? (string) file_get_contents( 'php://stdin' ) : $value; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the key from STDIN.

				try {
					$key = ConnectionKey::decode( $text );
				} catch ( RemoteException $e ) {
					\WP_CLI::error( $e->getMessage() );
				}

				if ( $key->expired() ) {
					\WP_CLI::error( __( 'This key has expired. Create a new one on the other site.', 'zipline' ) );
				}

				$hello = self::handshake( new Client( $key ) );

				if ( untrailingslashit( (string) ( $hello['site']['home'] ?? '' ) ) === untrailingslashit( home_url() ) ) {
					\WP_CLI::error( __( 'This is this site’s own key. Add the key of the other site.', 'zipline' ) );
				}

				$connection = Connections::save( $key, $hello, (string) ( $assoc_args['label'] ?? '' ) );

				self::print_remote( $hello );
				\WP_CLI::success(
					sprintf(
						/* translators: 1: connection name, 2: connection ID, such as 1a2b3c4d. */
						__( 'Added %1$s (%2$s). Push with `wp zipline push %2$s`, pull with `wp zipline pull %2$s`.', 'zipline' ),
						Connections::present( $connection )['label'],
						$connection['id']
					)
				);

				if ( ! str_starts_with( strtolower( $key->api ), 'https://' ) ) {
					\WP_CLI::warning( __( 'This connection is not encrypted (http). Requests are signed, so nobody can change them, but the site’s data could be read on the way.', 'zipline' ) );
				}
				return;

			case 'check':
				$connection = self::find_connection( (string) $value );
				$hello      = self::handshake( new Client( self::key_of( $connection ) ) );

				Connections::touch( $connection['id'], $hello );
				self::print_remote( $hello );

				if ( is_array( $hello['job'] ?? null ) ) {
					\WP_CLI::warning(
						sprintf(
							/* translators: 1: job type, such as export or pull, 2: job ID. */
							__( 'It is busy with a %1$s (%2$s).', 'zipline' ),
							Pipelines::label( (string) ( $hello['job']['type'] ?? '?' ) ),
							(string) ( $hello['job']['id'] ?? '' )
						)
					);
				}

				\WP_CLI::success( __( 'Connected: the other site answered with a valid signature.', 'zipline' ) );
				return;

			case 'remove':
				$connection = self::find_connection( (string) $value );
				$label      = (string) Connections::present( $connection )['label'];

				\WP_CLI::confirm(
					sprintf(
						/* translators: %s: connection name. */
						__( 'Remove %s? This site forgets its key; the other site is not changed.', 'zipline' ),
						$label
					),
					$assoc_args
				);
				Connections::remove( $connection['id'] );
				\WP_CLI::success(
					sprintf(
						/* translators: %s: connection name. */
						__( 'Removed %s.', 'zipline' ),
						$label
					)
				);
				return;

			default:
				$key = SiteKey::describe( SiteKey::get() );

				if ( ! $key['exists'] ) {
					\WP_CLI::log( __( 'This site’s key: none (no other site can connect to it).', 'zipline' ) );
				} elseif ( null === $key['expires'] ) {
					\WP_CLI::log(
						sprintf(
							/* translators: %s: key ID. */
							__( 'This site’s key: %s, never expires.', 'zipline' ),
							(string) $key['id']
						)
					);
				} elseif ( $key['expired'] ) {
					\WP_CLI::log(
						sprintf(
							/* translators: 1: key ID, 2: date and time, such as 2026-12-20 10:15. */
							__( 'This site’s key: %1$s, expired %2$s UTC.', 'zipline' ),
							(string) $key['id'],
							gmdate( 'Y-m-d H:i', (int) $key['expires'] )
						)
					);
				} else {
					\WP_CLI::log(
						sprintf(
							/* translators: 1: key ID, 2: date and time, such as 2026-12-20 10:15. */
							__( 'This site’s key: %1$s, expires %2$s UTC.', 'zipline' ),
							(string) $key['id'],
							gmdate( 'Y-m-d H:i', (int) $key['expires'] )
						)
					);
				}

				$items = array();

				foreach ( Connections::all() as $connection ) {
					$shown   = Connections::present( $connection );
					$items[] = array(
						'id'        => $shown['id'],
						'name'      => $shown['label'],
						'site'      => '' !== (string) ( $shown['site']['home'] ?? '' ) ? (string) $shown['site']['home'] : $shown['api'],
						'engine'    => (string) ( $shown['site']['engine'] ?? '' ),
						'zipline'   => (string) ( $shown['site']['zipline'] ?? '' ),
						'encrypted' => $shown['secure'] ? _x( 'yes', 'table cell', 'zipline' ) : _x( 'no', 'table cell', 'zipline' ),
						'checked'   => $shown['checked'] ? gmdate( 'Y-m-d H:i', (int) $shown['checked'] ) . ' UTC' : '-',
					);
				}

				if ( array() === $items ) {
					\WP_CLI::log( __( 'No connections. Add one with: wp zipline connection add', 'zipline' ) );
					return;
				}

				\WP_CLI\Utils\format_items( 'table', $items, array( 'id', 'name', 'site', 'engine', 'zipline', 'encrypted', 'checked' ) );
		}
	}

	/**
	 * Undoes the most recent import or pull, restoring the database and files.
	 *
	 * Puts back the files it replaced, removes the files it added, and
	 * restores the database from before it.
	 *
	 * Only the newest backup can be rolled back to; roll back later imports
	 * first. Runs as a job, so an interrupted rollback continues with
	 * `wp zipline resume`.
	 *
	 * ## OPTIONS
	 *
	 * [<backup>]
	 * : Backup prefix such as zlb_ab12cd_, as `wp zipline backups` lists. Default: the newest.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline rollback
	 *     $ wp zipline rollback zlb_ab12cd_ --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function rollback( array $args, array $assoc_args ): void {
		$records = SwapRecords::all();
		$prefix  = $args[0] ?? (string) array_key_first( $records );

		if ( '' === $prefix ) {
			\WP_CLI::error( __( 'There is no import to roll back.', 'zipline' ) );
		}

		$problem = Backups::rollback_problem( Targets::current(), $prefix );

		if ( null !== $problem ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: why the backup cannot be rolled back to, a full sentence. */
					__( '%s See: wp zipline backups', 'zipline' ),
					$problem
				)
			);
		}

		$record = $records[ $prefix ];
		$files  = null === $record['job'] ? null : Backups::snapshot( $record['job'] )->summary();

		$when     = gmdate( 'Y-m-d H:i', $record['created'] ) . ' UTC';
		$question = '' === $record['source']
			? sprintf(
				/* translators: %s: date and time of the import, such as 2026-12-20 10:15 UTC. */
				__( 'Undo the import of an archive from %s?', 'zipline' ),
				$when
			)
			: sprintf(
				/* translators: 1: address of the imported site, 2: date and time of the import, such as 2026-12-20 10:15 UTC. */
				__( 'Undo the import of %1$s from %2$s?', 'zipline' ),
				$record['source'],
				$when
			);
		$detail = null === $files
			? __( 'Only the database can be restored: this import kept no copies of the files it replaced.', 'zipline' )
			: sprintf(
				/* translators: 1: number of replaced files, 2: number of added files. */
				__( 'This restores the database, puts back %1$s replaced files and removes %2$s added ones.', 'zipline' ),
				number_format_i18n( $files['replaced'] ),
				number_format_i18n( $files['added'] )
			);

		\WP_CLI::confirm( $question . ' ' . $detail, $assoc_args );

		$started = microtime( true );
		$job     = self::follow( self::start( Pipelines::ROLLBACK, array( 'backup' => $prefix ) ) );

		self::report( $job, $started, null );
	}

	/**
	 * Lists, links to and deletes archives in Zipline's storage folder.
	 *
	 * A link downloads the archive without logging in until it expires, for
	 * example with wget on the new server. Revoking makes every link stop
	 * working.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : What to do.
	 * ---
	 * default: list
	 * options:
	 *   - list
	 *   - link
	 *   - delete
	 *   - revoke-links
	 * ---
	 *
	 * [<name>]
	 * : Archive file name, for link and delete.
	 *
	 * [--ttl=<seconds>]
	 * : How long a link works.
	 * ---
	 * default: 3600
	 * ---
	 *
	 * [--yes]
	 * : Do not ask for confirmation when deleting or revoking.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline archives
	 *     $ wp zipline archives link example-com-20261220-101500.zipline --ttl=900
	 *     $ wp zipline archives delete example-com-20261220-101500.zipline --yes
	 *     $ wp zipline archives revoke-links
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function archives( array $args, array $assoc_args ): void {
		$action = $args[0] ?? 'list';

		if ( 'revoke-links' === $action ) {
			\WP_CLI::confirm( __( 'Make every download link handed out so far stop working?', 'zipline' ), $assoc_args );
			DownloadLinks::rotate();
			\WP_CLI::success( __( 'Every earlier download link has stopped working.', 'zipline' ) );
			return;
		}

		if ( 'list' === $action ) {
			$items = array();

			foreach ( Archives::all() as $archive ) {
				$items[] = array(
					'name'     => $archive['name'],
					'origin'   => 'archives' === $archive['folder'] ? _x( 'export', 'archive origin', 'zipline' ) : _x( 'upload', 'archive origin', 'zipline' ),
					'size'     => Bytes::format( $archive['size'], 1 ),
					'modified' => gmdate( 'Y-m-d H:i', $archive['modified'] ) . ' UTC',
				);
			}

			if ( array() === $items ) {
				\WP_CLI::log( __( 'No archives.', 'zipline' ) );
				return;
			}

			\WP_CLI\Utils\format_items( 'table', $items, array( 'name', 'origin', 'size', 'modified' ) );
			return;
		}

		$name    = (string) ( $args[1] ?? '' );
		$archive = null;

		foreach ( Archives::all() as $candidate ) {
			if ( $candidate['name'] === $name ) {
				$archive = $candidate;
			}
		}

		if ( null === $archive ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: archive file name. */
					__( 'No archive named "%s". See: wp zipline archives', 'zipline' ),
					$name
				)
			);
		}

		if ( 'delete' === $action ) {
			\WP_CLI::confirm(
				sprintf(
					/* translators: 1: archive file name, 2: file size, such as 53.0 MB. */
					__( 'Delete %1$s (%2$s)?', 'zipline' ),
					$archive['name'],
					Bytes::format( $archive['size'], 1 )
				),
				$assoc_args
			);

			try {
				Archives::delete( $archive['path'] );
			} catch ( \RuntimeException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}

			\WP_CLI::success(
				sprintf(
					/* translators: %s: archive file name. */
					__( 'Deleted %s.', 'zipline' ),
					$archive['name']
				)
			);
			return;
		}

		$ttl  = max( DownloadLinks::MIN_TTL, min( DownloadLinks::MAX_TTL, (int) ( $assoc_args['ttl'] ?? DownloadLinks::DEFAULT_TTL ) ) );
		$link = DownloadLinks::site()->create( $archive, $ttl );
		$url  = add_query_arg(
			array(
				'expires'   => $link['expires'],
				'signature' => $link['signature'],
			),
			rest_url( 'zipline/v1/archives/' . rawurlencode( $archive['name'] ) . '/download' )
		);

		\WP_CLI::log( $url );
		\WP_CLI::log(
			sprintf(
				/* translators: 1: date and time, such as 2026-12-20 10:15, 2: archive file name, 3: download URL. */
				__( 'Works without logging in until %1$s UTC. Download it with: wget -c -O %2$s \'%3$s\'', 'zipline' ),
				gmdate( 'Y-m-d H:i', $link['expires'] ),
				$archive['name'],
				$url
			)
		);
	}

	/**
	 * Lists the backups imports keep (tables and replaced files), or deletes one.
	 *
	 * ## OPTIONS
	 *
	 * [--delete=<backup>]
	 * : Backup prefix to delete, such as zlb_ab12cd_. You can no longer roll back to it.
	 *
	 * [--yes]
	 * : Do not ask for confirmation when deleting.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline backups
	 *     $ wp zipline backups --delete=zlb_ab12cd_
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function backups( array $args, array $assoc_args ): void {
		unset( $args );

		$target = Targets::current();

		if ( isset( $assoc_args['delete'] ) ) {
			$prefix = (string) $assoc_args['delete'];

			\WP_CLI::confirm(
				sprintf(
					/* translators: %s: backup table prefix, such as zlb_ab12cd_. */
					__( 'Delete backup %s? You will no longer be able to roll back to it.', 'zipline' ),
					$prefix
				),
				$assoc_args
			);

			try {
				$dropped = Backups::delete( $target, $prefix );
			} catch ( \Throwable $e ) {
				\WP_CLI::error( $e->getMessage() );
			}

			\WP_CLI::success(
				sprintf(
					/* translators: %s: number of tables. */
					_n( 'Deleted %s backup table and the files kept with it.', 'Deleted %s backup tables and the files kept with them.', $dropped, 'zipline' ),
					number_format_i18n( $dropped )
				)
			);
			return;
		}

		$items = array();

		foreach ( Backups::all( $target ) as $backup ) {
			$files   = $backup['files'];
			$items[] = array(
				'backup'   => $backup['backup'],
				'created'  => null !== $backup['created'] ? gmdate( 'Y-m-d H:i', $backup['created'] ) . ' UTC' : '-',
				'imported' => $backup['source'] ?? '-',
				'tables'   => $backup['tables'],
				'files'    => null === $files ? '-' : sprintf(
					/* translators: 1: number of replaced files, 2: their size, such as 53.0 MB, 3: number of added files. */
					__( '%1$s replaced (%2$s), %3$s added', 'zipline' ),
					number_format_i18n( $files['replaced'] ),
					Bytes::format( $files['bytes'], 1 ),
					number_format_i18n( $files['added'] )
				),
				'rollback' => $backup['restorable'] ? _x( 'yes', 'table cell', 'zipline' ) : ( null === $backup['created'] ? __( 'no record', 'zipline' ) : __( 'newer import first', 'zipline' ) ),
			);
		}

		if ( array() === $items ) {
			\WP_CLI::log( __( 'No backups.', 'zipline' ) );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $items, array( 'backup', 'created', 'imported', 'tables', 'files', 'rollback' ) );
	}

	/**
	 * Runs the import to completion with a progress bar.
	 *
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination.
	 * @return array
	 * @phpstan-param ImportCursor $cursor
	 * @phpstan-return ImportCursor
	 */
	private static function run_import( array $cursor, TargetInterface $target ): array {
		$bar  = \WP_CLI\Utils\make_progress_bar( __( 'Importing into temporary tables', 'zipline' ), 100 );
		$done = 0;

		while ( ! $cursor['done'] ) {
			$cursor  = Importer::step( $cursor, $target, microtime( true ) + self::STEP_SECONDS );
			$percent = (int) floor( Importer::progress( $cursor ) * 100 );
			$bar->tick( max( 0, $percent - $done ) );
			$done = $percent;
		}

		$bar->finish();

		return $cursor;
	}

	/**
	 * Builds the URL and path pairs and runs search-replace with a progress bar.
	 *
	 * @param array                 $cursor        Import cursor.
	 * @param TargetInterface       $target        Destination.
	 * @param string                $old_home      Exported home URL.
	 * @param string                $old_site      Exported site URL.
	 * @param array<string, string> $header        Dump header.
	 * @param bool                  $replace_guids Whether to update GUIDs.
	 * @return array
	 * @phpstan-param ImportCursor $cursor
	 * @phpstan-return ReplaceCursor
	 */
	private static function run_replace( array $cursor, TargetInterface $target, string $old_home, string $old_site, array $header, bool $replace_guids ): array {
		$uploads = wp_upload_dir( null, false );
		$paths   = array();

		if ( isset( $header['Path'] ) ) {
			$paths[] = array( $header['Path'], ABSPATH );
		}
		if ( isset( $header['Uploads path'] ) ) {
			$paths[] = array( $header['Uploads path'], (string) $uploads['basedir'] );
		}

		$pairs = ReplacePairs::build( array( array( $old_home, home_url() ), array( $old_site, site_url() ) ), $paths );

		if ( array() === $pairs ) {
			\WP_CLI::log( __( 'The URL and path are unchanged; nothing to replace.', 'zipline' ) );
		}

		$replace = TableReplacer::for_import( $cursor, $target, $pairs, $replace_guids );
		$bar     = \WP_CLI\Utils\make_progress_bar(
			sprintf(
				/* translators: %s: number of search patterns. */
				_n( 'Updating URLs and paths (%s pattern)', 'Updating URLs and paths (%s patterns)', count( $pairs ), 'zipline' ),
				number_format_i18n( count( $pairs ) )
			),
			100
		);
		$done = 0;

		while ( ! $replace['done'] ) {
			$replace = TableReplacer::step( $replace, $target, microtime( true ) + self::STEP_SECONDS );
			$percent = (int) floor( TableReplacer::progress( $replace ) * 100 );
			$bar->tick( max( 0, $percent - $done ) );
			$done = $percent;
		}

		$bar->finish();

		if ( $replace['skipped_serialized'] > 0 ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: %s: number of stored values. */
					_n( '%s stored value looked like PHP serialized data but was already damaged, so it was left unchanged.', '%s stored values looked like PHP serialized data but were already damaged, so they were left unchanged.', $replace['skipped_serialized'], 'zipline' ),
					number_format_i18n( $replace['skipped_serialized'] )
				)
			);
		}

		return $replace;
	}

	/**
	 * Runs a push or pull: checks the other site, says what will happen,
	 * asks, then runs the job.
	 *
	 * @param string                     $type       Pipelines::PUSH or Pipelines::PULL.
	 * @param string                     $name       Connection id, name or host.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private function remote_job( string $type, string $name, array $assoc_args ): void {
		$blocker = Compatibility::blocker();

		if ( null !== $blocker ) {
			\WP_CLI::error( $blocker );
		}

		$connection = self::find_connection( $name );
		$hello      = self::handshake( new Client( self::key_of( $connection ) ) );
		$remote     = (string) ( $hello['site']['home'] ?? $connection['key']['api'] );
		$here       = sprintf( '%s (%s)', home_url(), EngineDetector::detect()->label() );
		$there      = sprintf( '%s (%s)', $remote, (string) ( $hello['engine']['label'] ?? '?' ) );

		Connections::touch( $connection['id'], $hello );

		foreach ( (array) ( $hello['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && 'error' === ( $check['level'] ?? '' ) ) {
				\WP_CLI::error(
					sprintf(
						/* translators: 1: the other site's address, 2: the reason, a full sentence. */
						__( 'Zipline cannot move sites on %1$s: %2$s', 'zipline' ),
						$remote,
						(string) ( $check['message'] ?? '' )
					)
				);
			}
		}

		if ( is_array( $hello['job'] ?? null ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: 1: the other site's address, 2: job type, such as export or pull, 3: job ID. */
					__( '%1$s is busy with a %2$s (%3$s). Wait for it to finish, or cancel it there.', 'zipline' ),
					$remote,
					Pipelines::label( (string) ( $hello['job']['type'] ?? '?' ) ),
					(string) ( $hello['job']['id'] ?? '' )
				)
			);
		}

		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:" and "To:" line up. %s: site address and database engine, such as https://example.com (MySQL 8.0). */
				__( 'From: %s', 'zipline' ),
				Pipelines::PUSH === $type ? $here : $there
			)
		);
		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:" and "To:" line up. %s: site address and database engine, such as https://example.com (MySQL 8.0). */
				__( 'To:   %s', 'zipline' ),
				Pipelines::PUSH === $type ? $there : $here
			)
		);

		\WP_CLI::confirm(
			Pipelines::PUSH === $type
				? sprintf(
					/* translators: %s: the other site's address. */
					__( 'Replace %s with this site? Its database is replaced and its wp-content files are overwritten; it keeps a backup (undo with `wp zipline undo-push`).', 'zipline' ),
					$remote
				)
				: sprintf(
					/* translators: %s: the other site's address. */
					__( 'Replace this site with %s? The database is replaced and wp-content files are overwritten; this site keeps a backup (undo with `wp zipline rollback`).', 'zipline' ),
					$remote
				),
			$assoc_args
		);

		$options = array(
			'connection'    => $connection['id'],
			'replace_guids' => ! empty( $assoc_args['replace-guids'] ),
			'keep_archive'  => ! empty( $assoc_args['keep-archive'] ),
			'exclude'       => isset( $assoc_args['exclude-paths'] ) ? self::list_option( $assoc_args, 'exclude-paths' ) : ( Pipelines::PUSH === $type ? Settings::get()['exclude'] : array() ),
		);

		foreach ( self::EXPORT_FLAGS as $flag ) {
			$options[ str_replace( '-', '_', $flag ) ] = ! empty( $assoc_args[ $flag ] );
		}

		if ( Pipelines::PULL === $type ) {
			$options['archive'] = Archives::pull_path( $remote );
		}

		$started = microtime( true );
		$job     = self::follow( self::start( $type, $options ) );

		self::report( $job, $started, null );
	}

	/**
	 * Creates this site's key and prints it.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private static function create_key( array $assoc_args ): void {
		$lifetimes = array(
			'never' => 0,
			'1h'    => 3600,
			'1d'    => 86400,
			'7d'    => 604800,
			'30d'   => 2592000,
		);
		$expires   = (string) ( $assoc_args['expires'] ?? 'never' );

		if ( ! isset( $lifetimes[ $expires ] ) ) {
			\WP_CLI::error( __( 'Use --expires=never, 1h, 1d, 7d or 30d.', 'zipline' ) );
		}

		if ( null !== SiteKey::get() ) {
			\WP_CLI::confirm( __( 'Replace this site’s key? Sites using the current key can no longer connect until you add the new one there.', 'zipline' ), $assoc_args );
		}

		$key = SiteKey::create( $lifetimes[ $expires ] );

		if ( ! empty( $assoc_args['porcelain'] ) ) {
			\WP_CLI::line( $key->encode() );
			return;
		}

		\WP_CLI::line( $key->encode() );
		\WP_CLI::success(
			null === $key->expires
				? sprintf(
					/* translators: %s: key ID. */
					__( 'Created key %s. Add it on the other site (Connections screen, or `wp zipline connection add`). It is not shown again, and whoever has it can replace this site.', 'zipline' ),
					$key->id
				)
				: sprintf(
					/* translators: 1: key ID, 2: date and time, such as 2026-12-20 10:15. */
					__( 'Created key %1$s, which stops working at %2$s UTC. Add it on the other site (Connections screen, or `wp zipline connection add`). It is not shown again, and whoever has it can replace this site.', 'zipline' ),
					$key->id,
					gmdate( 'Y-m-d H:i', $key->expires )
				)
		);
	}

	/**
	 * A connection by id, name or host, or stops with the list.
	 *
	 * @param string $name Id, name or host.
	 * @return array<string, mixed>
	 * @phpstan-return array{id: string, label: string, key: array{api: string, id: string, secret: string, expires: int|null, created: int}, added: int, checked: int, site: array<string, mixed>}
	 */
	private static function find_connection( string $name ): array {
		$all  = Connections::all();
		$name = strtolower( trim( $name ) );

		if ( array() === $all ) {
			\WP_CLI::error( __( 'There are no connections. Add one with: wp zipline connection add', 'zipline' ) );
		}

		$found = array();

		foreach ( $all as $connection ) {
			$shown = Connections::present( $connection );
			$home  = (string) ( $connection['site']['home'] ?? '' );
			$names = array(
				$connection['id'],
				strtolower( (string) $shown['label'] ),
				strtolower( (string) wp_parse_url( '' !== $home ? $home : $connection['key']['api'], PHP_URL_HOST ) ),
				strtolower( untrailingslashit( $home ) ),
			);

			$port = wp_parse_url( '' !== $home ? $home : $connection['key']['api'], PHP_URL_PORT );
			if ( is_int( $port ) ) {
				$names[] = $names[2] . ':' . $port;
			}

			if ( '' !== $name && in_array( $name, $names, true ) ) {
				$found[ $connection['id'] ] = $connection;
			}
		}

		if ( array() === $found ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: the connection name, ID or host that was looked for. */
					__( 'No connection matches "%s". See: wp zipline connection list', 'zipline' ),
					$name
				)
			);
		}

		if ( 1 !== count( $found ) ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: the connection name, ID or host that was looked for. */
					__( 'More than one connection matches "%s"; use its id. See: wp zipline connection list', 'zipline' ),
					$name
				)
			);
		}

		return array_values( $found )[0];
	}

	/**
	 * A connection's key.
	 *
	 * @param array<string, mixed> $connection Connection, as find_connection() returns it.
	 */
	private static function key_of( array $connection ): ConnectionKey {
		$key = ConnectionKey::from_array( $connection['key'] ?? null );

		if ( null === $key ) {
			\WP_CLI::error( __( 'This connection’s key is damaged. Remove it and add the other site again.', 'zipline' ) );
		}

		return $key;
	}

	/**
	 * A handshake, or stops with the reason (and the file fallback when the
	 * other site cannot be reached as a Zipline site).
	 *
	 * @param Client $client Client.
	 * @return array<string, mixed>
	 */
	private static function handshake( Client $client ): array {
		try {
			return $client->handshake();
		} catch ( RemoteException $e ) {
			$fallback = in_array( $e->error, array( 'zipline_remote_unreachable', 'zipline_remote_unexpected', 'zipline_remote_unsigned_answer', 'zipline_remote_missing', 'zipline_remote_moved', 'zipline_remote_protocol' ), true );
			$reason   = rtrim( $e->getMessage(), '.' ) . '.';

			if ( $fallback ) {
				\WP_CLI::error(
					sprintf(
						/* translators: %s: why the other site cannot be reached, a full sentence. */
						__( '%s You can still move the site with a file: `wp zipline export` on one side, `wp zipline import` on the other.', 'zipline' ),
						$reason
					)
				);
			}

			\WP_CLI::error( $reason );
		}
	}

	/**
	 * Prints what a handshake says about the other site.
	 *
	 * @param array<string, mixed> $hello Handshake.
	 */
	private static function print_remote( array $hello ): void {
		$free = $hello['storage']['free'] ?? null;

		$home    = (string) ( $hello['site']['home'] ?? '' );
		$engine  = (string) ( $hello['engine']['label'] ?? '?' );
		$wp      = (string) ( $hello['wordpress'] ?? '?' );
		$php     = (string) ( $hello['php'] ?? '?' );
		$zipline = (string) ( $hello['zipline'] ?? '?' );

		\WP_CLI::log(
			is_int( $free )
				? sprintf(
					/* translators: 1: site address, 2: database engine, such as MySQL 8.0, 3: WordPress version, 4: PHP version, 5: Zipline version, 6: free disk space, such as 12.5 GB. */
					__( 'Other site: %1$s (%2$s, WordPress %3$s, PHP %4$s, Zipline %5$s, %6$s free)', 'zipline' ),
					'' === $home ? '?' : $home,
					$engine,
					$wp,
					$php,
					$zipline,
					Bytes::format( $free )
				)
				: sprintf(
					/* translators: 1: site address, 2: database engine, such as MySQL 8.0, 3: WordPress version, 4: PHP version, 5: Zipline version. */
					__( 'Other site: %1$s (%2$s, WordPress %3$s, PHP %4$s, Zipline %5$s)', 'zipline' ),
					'' === $home ? '?' : $home,
					$engine,
					$wp,
					$php,
					$zipline
				)
		);

		foreach ( (array) ( $hello['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && is_string( $check['message'] ?? null ) ) {
				\WP_CLI::warning(
					'' === $home
						? sprintf(
							/* translators: %s: a compatibility warning, a full sentence. */
							__( 'On the other site: %s', 'zipline' ),
							$check['message']
						)
						: sprintf(
							/* translators: 1: the other site's address, 2: a message from or about that site, a full sentence. */
							__( 'On %1$s: %2$s', 'zipline' ),
							$home,
							$check['message']
						)
				);
			}
		}
	}

	/**
	 * Creates a job, or stops with advice when another one is in progress.
	 *
	 * @param string               $type    Job type.
	 * @param array<string, mixed> $options Options.
	 */
	private static function start( string $type, array $options ): Job {
		$blocker = Compatibility::blocker();

		if ( null !== $blocker ) {
			\WP_CLI::error( $blocker );
		}

		if ( ! Storage::ensure() ) {
			\WP_CLI::error( __( 'Zipline cannot create its storage folder. Check that wp-content is writable.', 'zipline' ) );
		}

		try {
			[ $job ] = ( new JobStore() )->create( $type, Pipelines::steps_for( $type ), $options );
		} catch ( JobException $e ) {
			\WP_CLI::error(
				sprintf(
					/* translators: %s: why the job cannot start, a full sentence. */
					__( '%s Carry on with `wp zipline resume`, or stop it with `wp zipline cancel`.', 'zipline' ),
					$e->getMessage()
				)
			);
		}

		return $job;
	}

	/**
	 * Runs a job to the end, printing its log as it goes and the current
	 * step's progress whenever it changes.
	 *
	 * @param Job      $job   Job.
	 * @param string[] $shown Warnings already printed (by the preview), not to repeat.
	 */
	private static function follow( Job $job, array $shown = array() ): Job {
		$runner  = Pipelines::runner();
		$log     = $runner->log( $job->id() );
		$seen    = count( $log->entries( PHP_INT_MAX ) );
		$last    = '';
		$waiting = false;

		$print = static function ( Job $job ) use ( $log, $shown, &$seen, &$last, &$waiting ): void {
			$entries = $log->entries( PHP_INT_MAX );

			foreach ( array_slice( $entries, $seen ) as $entry ) {
				if ( 'info' === $entry['level'] ) {
					\WP_CLI::log( '  ' . $entry['message'] );
				} elseif ( ! in_array( $entry['message'], $shown, true ) ) {
					\WP_CLI::warning( $entry['message'] );
				}
			}

			$seen    = count( $entries );
			$waiting = false;

			// After a failed attempt, the message is the error the log just printed.
			if ( $job->attempts() > 0 ) {
				return;
			}

			$line = $job->is_finished() ? '' : sprintf( '[%d/%d] %s', $job->step_index() + 1, count( $job->steps() ), $job->message() );

			if ( '' !== $line && $line !== $last && '' !== $job->message() ) {
				\WP_CLI::log( $line );
			}

			$last = $line;
		};

		$busy = static function () use ( &$waiting ): void {
			if ( ! $waiting ) {
				\WP_CLI::log( __( 'Another request (the admin screen?) is working on this job; following along…', 'zipline' ) );
				$waiting = true;
			}
		};

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'zipline' );
		}

		try {
			return $runner->run( $job->id(), $print, $busy );
		} catch ( JobException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Says how a job ended, and where its results are.
	 *
	 * @param Job         $job     Finished job.
	 * @param float       $started microtime(true) when this command started.
	 * @param string|null $move_to Where to move an export's archive, if asked.
	 */
	private static function report( Job $job, float $started, ?string $move_to ): void {
		if ( Job::FAILED === $job->status() ) {
			$swapped = null !== $job->state( SwapTables::NAME );
			$kept    = Pipelines::PUSH === $job->type() ? ( Pipelines::result( $job )['archive'] ?? null ) : null;

			if ( is_array( $kept ) ) {
				\WP_CLI::log(
					sprintf(
						/* translators: %s: archive file path. */
						__( 'The archive is kept here, so you can still move the site by file: %s', 'zipline' ),
						(string) Archives::find( (string) $kept['name'] )
					)
				);
			}

			\WP_CLI::error( self::failed( $job, $swapped ) );
		}

		if ( Job::CANCELLED === $job->status() ) {
			\WP_CLI::error( self::cancelled( $job ) );
		}

		$result = Pipelines::result( $job );

		if ( Pipelines::EXPORT === $job->type() ) {
			$manifest = (array) $job->state( WriteManifest::NAME );
			$archive  = (string) ( $manifest['archive'] ?? '' );
			$packed   = (array) $job->state( ArchiveFiles::NAME );

			if ( null !== $move_to && '' !== $archive ) {
				$archive = self::move_archive( $archive, $move_to );
			}

			\WP_CLI::success(
				sprintf(
					/* translators: 1: number of files, 2: archive size, such as 53.0 MB, 3: time taken, such as 2.4s, 4: archive file path. */
					_n( 'Exported %1$s file and the database (%2$s) in %3$s: %4$s', 'Exported %1$s files and the database (%2$s) in %3$s: %4$s', (int) ( $packed['files'] ?? 0 ), 'zipline' ),
					number_format_i18n( (int) ( $packed['files'] ?? 0 ) ),
					Bytes::format( (int) ( $manifest['size'] ?? 0 ) ),
					self::elapsed( $started ),
					$archive
				)
			);
			return;
		}

		$remote = (string) ( $result['remote']['home'] ?? '' );

		if ( Pipelines::PUSH === $job->type() ) {
			if ( '' === $remote ) {
				\WP_CLI::success(
					sprintf(
						/* translators: %s: time taken, such as 2.4s. */
						__( 'Pushed to the other site in %s. Log in there with this site’s accounts.', 'zipline' ),
						self::elapsed( $started )
					)
				);
				\WP_CLI::log(
					sprintf(
						/* translators: %s: job ID. */
						__( 'The other site kept its previous database and the files the push replaced. Undo with: wp zipline undo-push %s', 'zipline' ),
						$job->id()
					)
				);
				return;
			}

			\WP_CLI::success(
				sprintf(
					/* translators: 1: the other site's address, 2: time taken, such as 2.4s. */
					__( 'Pushed to %1$s in %2$s. Log in there with this site’s accounts.', 'zipline' ),
					$remote,
					self::elapsed( $started )
				)
			);
			\WP_CLI::log(
				sprintf(
					/* translators: 1: the other site's address, 2: job ID. */
					__( '%1$s kept its previous database and the files the push replaced. Undo with: wp zipline undo-push %2$s', 'zipline' ),
					$remote,
					$job->id()
				)
			);
			return;
		}

		if ( Pipelines::UNDO_PUSH === $job->type() ) {
			\WP_CLI::success(
				'' === $remote
					? sprintf(
						/* translators: 1: time taken, such as 2.4s, 2: number of files put back, 3: number of files removed. */
						__( 'Undid the push in %1$s: the other site has its previous database back, %2$s files put back and %3$s removed. Log in there with its own accounts.', 'zipline' ),
						self::elapsed( $started ),
						number_format_i18n( (int) $result['restored'] ),
						number_format_i18n( (int) $result['removed'] )
					)
					: sprintf(
						/* translators: 1: time taken, such as 2.4s, 2: the other site's address, 3: number of files put back, 4: number of files removed. */
						__( 'Undid the push in %1$s: %2$s has its previous database back, %3$s files put back and %4$s removed. Log in there with its own accounts.', 'zipline' ),
						self::elapsed( $started ),
						$remote,
						number_format_i18n( (int) $result['restored'] ),
						number_format_i18n( (int) $result['removed'] )
					)
			);
			return;
		}

		if ( Pipelines::PULL === $job->type() ) {
			\WP_CLI::success(
				'' === $remote
					? sprintf(
						/* translators: %s: time taken, such as 2.4s. */
						__( 'Pulled the other site in %s. Log in with a user account from that site.', 'zipline' ),
						self::elapsed( $started )
					)
					: sprintf(
						/* translators: 1: the other site's address, 2: time taken, such as 2.4s. */
						__( 'Pulled %1$s in %2$s. Log in with a user account from that site.', 'zipline' ),
						$remote,
						self::elapsed( $started )
					)
			);
			self::report_backup( $result );
			return;
		}

		if ( Pipelines::ROLLBACK === $job->type() ) {
			\WP_CLI::success(
				sprintf(
					/* translators: 1: time taken, such as 2.4s, 2: number of files put back, 3: number of files removed. */
					__( 'Rolled back in %1$s: put back %2$s files, removed %3$s and restored the database. Log in with this site’s own accounts.', 'zipline' ),
					self::elapsed( $started ),
					number_format_i18n( (int) $result['restored'] ),
					number_format_i18n( (int) $result['removed'] )
				)
			);
			return;
		}

		$source = (string) ( $result['source'] ?? '' );

		if ( Pipelines::CHECK === $job->type() ) {
			\WP_CLI::success(
				'' === $source
					? sprintf(
						/* translators: %s: time taken, such as 2.4s. */
						__( 'Check passed in %s: the database from the archive imports cleanly here. Nothing on this site changed.', 'zipline' ),
						self::elapsed( $started )
					)
					: sprintf(
						/* translators: 1: time taken, such as 2.4s, 2: address of the site in the archive. */
						__( 'Check passed in %1$s: the database from %2$s imports cleanly here. Nothing on this site changed.', 'zipline' ),
						self::elapsed( $started ),
						$source
					)
			);
			return;
		}

		\WP_CLI::success(
			'' === $source
				? sprintf(
					/* translators: %s: time taken, such as 2.4s. */
					__( 'Imported the archive in %s. Log in with a user account from that site.', 'zipline' ),
					self::elapsed( $started )
				)
				: sprintf(
					/* translators: 1: address of the imported site, 2: time taken, such as 2.4s. */
					__( 'Imported %1$s in %2$s. Log in with a user account from that site.', 'zipline' ),
					$source,
					self::elapsed( $started )
				)
		);
		self::report_backup( $result );
	}

	/**
	 * Where an import or pull kept the backup, and how to undo it.
	 *
	 * @param array<string, mixed> $result Pipelines::result() of the job.
	 */
	private static function report_backup( array $result ): void {
		if ( empty( $result['backup'] ) ) {
			return;
		}

		\WP_CLI::log(
			sprintf(
				/* translators: %s: backup table prefix, such as zlb_ab12cd_. */
				__( 'The previous database and the replaced files are kept as backup %1$s. Undo with: wp zipline rollback %1$s', 'zipline' ),
				(string) $result['backup']
			)
		);
	}

	/**
	 * Why a job failed, as one message.
	 *
	 * @param Job  $job     Failed job.
	 * @param bool $swapped Whether an import had already switched databases.
	 */
	private static function failed( Job $job, bool $swapped ): string {
		$error = (string) $job->error();

		return match ( $job->type() ) {
			Pipelines::EXPORT    => sprintf(
				/* translators: %s: error message. */
				__( 'Export failed: %s', 'zipline' ),
				$error
			),
			Pipelines::IMPORT    => sprintf(
				$swapped
					/* translators: %s: error message. */
					? __( 'Import failed: %s', 'zipline' )
					/* translators: %s: error message. */
					: __( 'Import failed: %s This site’s database was not changed.', 'zipline' ),
				$error
			),
			Pipelines::CHECK     => sprintf(
				/* translators: %s: error message. */
				__( 'Check failed: %s', 'zipline' ),
				$error
			),
			Pipelines::ROLLBACK  => sprintf(
				/* translators: %s: error message. */
				__( 'Rollback failed: %s', 'zipline' ),
				$error
			),
			Pipelines::PUSH      => sprintf(
				/* translators: %s: error message. */
				__( 'Push failed: %s', 'zipline' ),
				$error
			),
			Pipelines::PULL      => sprintf(
				$swapped
					/* translators: %s: error message. */
					? __( 'Pull failed: %s', 'zipline' )
					/* translators: %s: error message. */
					: __( 'Pull failed: %s This site’s database was not changed.', 'zipline' ),
				$error
			),
			Pipelines::UNDO_PUSH => sprintf(
				/* translators: %s: error message. */
				__( 'Undo push failed: %s', 'zipline' ),
				$error
			),
			default              => sprintf(
				/* translators: 1: job type, 2: error message. */
				__( 'The %1$s job failed: %2$s', 'zipline' ),
				Pipelines::label( $job->type() ),
				$error
			),
		};
	}

	/**
	 * That a job was cancelled, as one message.
	 *
	 * @param Job $job Cancelled job.
	 */
	private static function cancelled( Job $job ): string {
		return match ( $job->type() ) {
			Pipelines::EXPORT    => __( 'Export was cancelled.', 'zipline' ),
			Pipelines::IMPORT    => __( 'Import was cancelled.', 'zipline' ),
			Pipelines::CHECK     => __( 'Check was cancelled.', 'zipline' ),
			Pipelines::ROLLBACK  => __( 'Rollback was cancelled.', 'zipline' ),
			Pipelines::PUSH      => __( 'Push was cancelled.', 'zipline' ),
			Pipelines::PULL      => __( 'Pull was cancelled.', 'zipline' ),
			Pipelines::UNDO_PUSH => __( 'Undo push was cancelled.', 'zipline' ),
			default              => sprintf(
				/* translators: %s: job type. */
				__( 'The %s job was cancelled.', 'zipline' ),
				Pipelines::label( $job->type() )
			),
		};
	}

	/**
	 * Prints what an import is about to do.
	 *
	 * @param array<string, mixed> $preview ImportPreview::of() result.
	 */
	private static function print_preview( array $preview ): void {
		$site = static fn( array $facts ): string => sprintf(
			/* translators: 1: site address, 2: database engine, such as MySQL 8.0, 3: WordPress version, 4: PHP version, 5: table prefix, such as wp_. */
			__( '%1$s (%2$s, WordPress %3$s, PHP %4$s, prefix %5$s)', 'zipline' ),
			(string) $facts['home'],
			(string) $facts['engine']['label'],
			(string) $facts['wpVersion'],
			(string) $facts['phpVersion'],
			(string) $facts['prefix']
		);

		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:", "To:", "Contents:" and "Rewrites:" line up, 10 characters wide. %s: site details. */
				__( 'From:     %s', 'zipline' ),
				$site( (array) $preview['source'] )
			)
		);
		\WP_CLI::log(
			sprintf(
				/* translators: Keep the spaces after the label: "From:", "To:", "Contents:" and "Rewrites:" line up, 10 characters wide. %s: site details. */
				__( 'To:       %s', 'zipline' ),
				$site( (array) $preview['destination'] )
			)
		);
		\WP_CLI::log(
			sprintf(
				/* translators: Keep the space after the label: "From:", "To:", "Contents:" and "Rewrites:" line up, 10 characters wide. 1: number of tables, 2: number of rows, 3: number of files, 4: their size, such as 53.0 MB. */
				__( 'Contents: %1$s tables, %2$s rows; %3$s files (%4$s)', 'zipline' ),
				number_format_i18n( (int) $preview['database']['tables'] ),
				number_format_i18n( (int) $preview['database']['rows'] ),
				number_format_i18n( (int) $preview['files']['count'] ),
				Bytes::format( (int) $preview['files']['bytes'] )
			)
		);

		foreach ( (array) $preview['replacements'] as $index => $pair ) {
			// Label padded to 10 characters, then "old → new".
			\WP_CLI::log( sprintf( '%-10s%s → %s', 0 === $index ? __( 'Rewrites:', 'zipline' ) : '', $pair['from'], $pair['to'] ) );
		}

		foreach ( (array) $preview['warnings'] as $warning ) {
			\WP_CLI::warning( (string) $warning );
		}
	}

	/**
	 * Moves an exported archive where the user asked.
	 *
	 * @param string $archive Archive in storage.
	 * @param string $target  File or folder.
	 * @return string Where it is now.
	 */
	private static function move_archive( string $archive, string $target ): string {
		if ( is_dir( $target ) || str_ends_with( $target, '/' ) ) {
			$target = rtrim( $target, '/' ) . '/' . basename( $archive );
		}

		if ( ! is_dir( dirname( $target ) ) ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: 1: the path asked for, 2: the archive's current path. */
					__( 'The folder for %1$s does not exist; the archive stays at %2$s.', 'zipline' ),
					$target,
					$archive
				)
			);
			return $archive;
		}

		// rename() fails across file systems; copy then delete instead.
		if ( ! @rename( $archive, $target ) && ( ! copy( $archive, $target ) || ! unlink( $archive ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- Moving a file the user asked for; the fallback reports failure.
			\WP_CLI::warning(
				sprintf(
					/* translators: 1: the path asked for, 2: the archive's current path. */
					__( 'Could not move the archive to %1$s; it stays at %2$s.', 'zipline' ),
					$target,
					$archive
				)
			);
			return $archive;
		}

		return $target;
	}

	/**
	 * A job by ID, or the one in progress.
	 *
	 * @param string|null $id Job ID.
	 */
	private static function find_job( ?string $id ): Job {
		$store = new JobStore();

		try {
			$job = null === $id ? $store->active() : $store->load( $id );
		} catch ( JobException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		if ( null === $job ) {
			\WP_CLI::error( __( 'No job is in progress. See: wp zipline jobs', 'zipline' ) );
		}

		return $job;
	}

	/**
	 * A comma-separated option as a list.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 * @param string                     $name       Option name.
	 * @return list<string>
	 */
	private static function list_option( array $assoc_args, string $name ): array {
		$value = $assoc_args[ $name ] ?? '';

		return is_string( $value ) ? array_values( array_filter( array_map( 'trim', explode( ',', $value ) ) ) ) : array();
	}

	/**
	 * This site's host, safe for a file name, such as "localhost-8886".
	 */
	private static function site_slug(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );

		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $host . ( $port ? '-' . $port : '' ) ) ), '-' );
	}

	/**
	 * Seconds since a start time, such as "2.4s".
	 *
	 * @param float $started microtime(true) at the start.
	 */
	private static function elapsed( float $started ): string {
		return sprintf(
			/* translators: %s: number of seconds with one decimal, such as 2.4. */
			__( '%ss', 'zipline' ),
			number_format_i18n( microtime( true ) - $started, 1 )
		);
	}
}
