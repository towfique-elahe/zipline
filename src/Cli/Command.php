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
				\WP_CLI::error( sprintf( '--%s picks database tables and works with --db-only. To leave files out, use --exclude-paths.', $option ) );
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
	 * archive doesn't have stay too; files it does have are overwritten and
	 * are not backed up yet.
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
			\WP_CLI::error( '--old-url works with --db-only. Archives record their own address.' );
		}

		$path = realpath( $args[0] );

		if ( false === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			\WP_CLI::error( sprintf( 'Cannot read %s.', $args[0] ) );
		}

		if ( str_ends_with( strtolower( $path ), '.sql' ) ) {
			\WP_CLI::error( 'This looks like a database dump. Import it with --db-only.' );
		}

		$preview = ImportPreview::of( $path );

		if ( empty( $preview['importable'] ) || ! isset( $preview['source'], $preview['destination'] ) ) {
			\WP_CLI::error( (string) ( $preview['problem'] ?? 'This archive cannot be imported here.' ) );
		}

		self::print_preview( $preview );

		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( ! $dry_run ) {
			\WP_CLI::confirm(
				sprintf(
					'Replace %s with the site from %s? The database is replaced (the current one is kept as a backup) and wp-content files are overwritten (not backed up).',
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
			\WP_CLI::log( 'No jobs.' );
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
			\WP_CLI::log( sprintf( 'Job %s has already stopped (%s).', $job->id(), $job->status() ) );
			return;
		}

		\WP_CLI::log( sprintf( 'Resuming %s job %s at "%s".', $job->type(), $job->id(), $job->current_step() ) );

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
			\WP_CLI::log( sprintf( 'Job %s has already stopped (%s).', $job->id(), $job->status() ) );
			return;
		}

		if ( null !== $job->state( SwapTables::NAME ) ) {
			\WP_CLI::error( 'This import has already switched databases, so there is nothing to cancel. Let it finish with `wp zipline resume`, or undo it with `wp zipline rollback`.' );
		}

		try {
			$job = Pipelines::runner()->cancel( $job->id() );
		} catch ( JobException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		if ( $job->is_finished() ) {
			\WP_CLI::success( sprintf( 'Cancelled %s job %s and cleaned up after it.', $job->type(), $job->id() ) );
		} else {
			\WP_CLI::success( sprintf( 'Asked the request working on %s to stop. It stops after its current piece of work.', $job->id() ) );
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

		$path    = $args[0] ?? Storage::path( 'archives/' . self::site_slug() . '-' . gmdate( 'Ymd-His' ) . '.sql' );
		$started = microtime( true );
		$uploads = wp_upload_dir( null, false );

		if ( ! Storage::ensure() ) {
			\WP_CLI::error( 'Zipline cannot create its storage folder. Check that wp-content is writable.' );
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

			$bar  = \WP_CLI\Utils\make_progress_bar( sprintf( 'Exporting %d tables', count( $cursor['tables'] ) ), count( $cursor['tables'] ) );
			$done = 0;

			while ( ! $cursor['done'] ) {
				$cursor = Exporter::step( $cursor, microtime( true ) + self::STEP_SECONDS );
				$bar->tick( $cursor['index'] - $done );
				$done = $cursor['index'];
			}

			$bar->finish();
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Export failed: ' . $e->getMessage() );
		}

		foreach ( $cursor['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}

		\WP_CLI::success(
			sprintf(
				'Exported %d tables and %s rows (%s) in %s to %s',
				count( $cursor['tables'] ),
				number_format( array_sum( $cursor['rows'] ) ),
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
			\WP_CLI::error( sprintf( 'Cannot read %s.', $file ) );
		}

		$header   = Importer::read_header( $file );
		$old_home = (string) ( $assoc_args['old-url'] ?? $header['Home URL'] ?? '' );
		$old_site = (string) ( $header['Site URL'] ?? $old_home );
		$target   = Targets::current();

		if ( '' === $old_home ) {
			\WP_CLI::error( 'This file does not record the exported site’s URL. Pass it with --old-url=<url>.' );
		}

		\WP_CLI::log( sprintf( 'From: %s (%s, prefix %s)', $old_home, $header['Source engine'] ?? 'unknown engine', $header['Table prefix'] ?? '?' ) );
		\WP_CLI::log( sprintf( 'To:   %s (%s, prefix %s)', home_url(), $target->engine()->label(), $wpdb->prefix ) );

		if ( ! $dry_run ) {
			\WP_CLI::confirm( sprintf( 'Replace the database of %s? Its current tables are kept as a backup.', home_url() ), $assoc_args );
		}

		$cursor  = null;
		$swapped = false;

		try {
			$cursor = Importer::start( $file, $target, array( 'dest_prefix' => $wpdb->prefix ) );
			$cursor = self::run_import( $cursor, $target );

			$renamed = PrefixRewriter::for_import( $cursor, $target );
			if ( $renamed['options'] + $renamed['usermeta'] > 0 ) {
				\WP_CLI::log( sprintf( 'Renamed the table prefix in %d option(s) and %d user setting(s).', $renamed['options'], $renamed['usermeta'] ) );
			}

			$replace = self::run_replace( $cursor, $target, $old_home, $old_site, $header, ! empty( $assoc_args['replace-guids'] ) );

			foreach ( array_slice( array_merge( $cursor['warnings'], $replace['warnings'] ), 0, 20 ) as $warning ) {
				\WP_CLI::warning( $warning );
			}

			if ( $dry_run ) {
				Importer::discard( $cursor, $target );
				\WP_CLI::success(
					sprintf(
						'Dry run finished in %s: %d tables and %s rows would be imported, %s rows updated for the new URL. Nothing on this site changed.',
						self::elapsed( $started ),
						count( $cursor['tables'] ),
						number_format( array_sum( $cursor['rows'] ) ),
						number_format( array_sum( $replace['rows_changed'] ) )
					)
				);
				return;
			}

			\WP_CLI::log( 'Swapping the new tables in…' );
			$swap    = TableSwapper::swap( $cursor, $target, ZIPLINE_BASENAME );
			$swapped = true;

			SwapRecords::save( $swap, $old_home );
			Importer::discard( $cursor, $target );
		} catch ( \Throwable $e ) {
			if ( null !== $cursor && ! $swapped ) {
				try {
					Importer::discard( $cursor, $target );
				} catch ( \Throwable $cleanup ) {
					\WP_CLI::warning( 'Could not remove the temporary tables: ' . $cleanup->getMessage() );
				}
			}

			\WP_CLI::error( ( $swapped ? 'The new database is in place, but finishing up failed: ' : 'Import failed; this site was not changed: ' ) . $e->getMessage() );
		}

		wp_cache_flush();
		delete_option( 'rewrite_rules' );

		\WP_CLI::success(
			sprintf(
				'Imported %d tables and %s rows in %s. Log in with a user account from the imported site.',
				count( $cursor['tables'] ),
				number_format( array_sum( $cursor['rows'] ) ),
				self::elapsed( $started )
			)
		);
		\WP_CLI::log( sprintf( 'The previous database is kept as %s*. Undo with: wp zipline rollback %s', $swap['backup_prefix'], $swap['backup_prefix'] ) );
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
			\WP_CLI::error( 'There is no finished push to undo. See: wp zipline jobs' );
		}

		$connection = (string) $push->option( 'connection', '' );

		if ( null === Connections::get( $connection ) ) {
			\WP_CLI::error( 'The connection this push used has been removed. Add the other site again, or undo the import there with `wp zipline rollback`.' );
		}

		$home = (string) ( $result['remote']['home'] ?? 'the other site' );

		\WP_CLI::confirm( sprintf( 'Undo the push to %s from %s? It gets back its previous database and files; anything changed there since is lost.', $home, gmdate( 'Y-m-d H:i', (int) $push->summary()['created'] ) . ' UTC' ), $assoc_args );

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
					\WP_CLI::log( 'This site has no key: no other site can connect to it.' );
					return;
				}
				\WP_CLI::confirm( 'Revoke this site’s key? No other site can push to or pull from it until you create a new one.', $assoc_args );
				SiteKey::revoke();
				\WP_CLI::success( 'Revoked. No other site can connect to this one.' );
				return;

			case 'add':
				$text = null === $value || '-' === $value ? (string) file_get_contents( 'php://stdin' ) : $value; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the key from STDIN.

				try {
					$key = ConnectionKey::decode( $text );
				} catch ( RemoteException $e ) {
					\WP_CLI::error( $e->getMessage() );
				}

				if ( $key->expired() ) {
					\WP_CLI::error( 'This key has expired. Create a new one on the other site.' );
				}

				$hello = self::handshake( new Client( $key ) );

				if ( untrailingslashit( (string) ( $hello['site']['home'] ?? '' ) ) === untrailingslashit( home_url() ) ) {
					\WP_CLI::error( 'This is this site’s own key. Add the key of the other site.' );
				}

				$connection = Connections::save( $key, $hello, (string) ( $assoc_args['label'] ?? '' ) );

				self::print_remote( $hello );
				\WP_CLI::success( sprintf( 'Added %s (%s). Push with `wp zipline push %s`, pull with `wp zipline pull %s`.', Connections::present( $connection )['label'], $connection['id'], $connection['id'], $connection['id'] ) );

				if ( ! str_starts_with( strtolower( $key->api ), 'https://' ) ) {
					\WP_CLI::warning( 'This connection is not encrypted (http). Requests are signed, so nobody can change them, but the site’s data could be read on the way.' );
				}
				return;

			case 'check':
				$connection = self::find_connection( (string) $value );
				$hello      = self::handshake( new Client( self::key_of( $connection ) ) );

				Connections::touch( $connection['id'], $hello );
				self::print_remote( $hello );

				if ( is_array( $hello['job'] ?? null ) ) {
					\WP_CLI::warning( sprintf( 'It is busy with a %s (%s).', (string) ( $hello['job']['type'] ?? 'job' ), (string) ( $hello['job']['id'] ?? '' ) ) );
				}

				\WP_CLI::success( 'Connected: the other site answered with a valid signature.' );
				return;

			case 'remove':
				$connection = self::find_connection( (string) $value );
				$label      = (string) Connections::present( $connection )['label'];

				\WP_CLI::confirm( sprintf( 'Remove %s? This site forgets its key; the other site is not changed.', $label ), $assoc_args );
				Connections::remove( $connection['id'] );
				\WP_CLI::success( sprintf( 'Removed %s.', $label ) );
				return;

			default:
				$key = SiteKey::describe( SiteKey::get() );

				\WP_CLI::log(
					! $key['exists'] ? 'This site’s key: none (no other site can connect to it).' : sprintf(
						'This site’s key: %s, %s.',
						(string) $key['id'],
						null === $key['expires'] ? 'never expires' : sprintf( '%s %s UTC', $key['expired'] ? 'expired' : 'expires', gmdate( 'Y-m-d H:i', (int) $key['expires'] ) )
					)
				);

				$items = array();

				foreach ( Connections::all() as $connection ) {
					$shown   = Connections::present( $connection );
					$items[] = array(
						'id'        => $shown['id'],
						'name'      => $shown['label'],
						'site'      => '' !== (string) ( $shown['site']['home'] ?? '' ) ? (string) $shown['site']['home'] : $shown['api'],
						'engine'    => (string) ( $shown['site']['engine'] ?? '' ),
						'zipline'   => (string) ( $shown['site']['zipline'] ?? '' ),
						'encrypted' => $shown['secure'] ? 'yes' : 'no',
						'checked'   => $shown['checked'] ? gmdate( 'Y-m-d H:i', (int) $shown['checked'] ) . ' UTC' : '-',
					);
				}

				if ( array() === $items ) {
					\WP_CLI::log( 'No connections. Add one with: wp zipline connection add' );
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
			\WP_CLI::error( 'There is no import to roll back.' );
		}

		$problem = Backups::rollback_problem( Targets::current(), $prefix );

		if ( null !== $problem ) {
			\WP_CLI::error( $problem . ' See: wp zipline backups' );
		}

		$record = $records[ $prefix ];
		$files  = null === $record['job'] ? null : Backups::snapshot( $record['job'] )->summary();

		\WP_CLI::confirm(
			sprintf(
				'Undo the import of %s from %s? %s',
				'' === $record['source'] ? 'an archive' : $record['source'],
				gmdate( 'Y-m-d H:i', $record['created'] ) . ' UTC',
				null === $files
					? 'Only the database can be restored: this import kept no copies of the files it replaced.'
					: sprintf( 'This restores the database, puts back %s replaced files and removes %s added ones.', number_format( $files['replaced'] ), number_format( $files['added'] ) )
			),
			$assoc_args
		);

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
			\WP_CLI::confirm( 'Make every download link handed out so far stop working?', $assoc_args );
			DownloadLinks::rotate();
			\WP_CLI::success( 'Every earlier download link has stopped working.' );
			return;
		}

		if ( 'list' === $action ) {
			$items = array();

			foreach ( Archives::all() as $archive ) {
				$items[] = array(
					'name'     => $archive['name'],
					'origin'   => 'archives' === $archive['folder'] ? 'export' : 'upload',
					'size'     => Bytes::format( $archive['size'], 1 ),
					'modified' => gmdate( 'Y-m-d H:i', $archive['modified'] ) . ' UTC',
				);
			}

			if ( array() === $items ) {
				\WP_CLI::log( 'No archives.' );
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
			\WP_CLI::error( sprintf( 'No archive named "%s". See: wp zipline archives', $name ) );
		}

		if ( 'delete' === $action ) {
			\WP_CLI::confirm( sprintf( 'Delete %s (%s)?', $archive['name'], Bytes::format( $archive['size'], 1 ) ), $assoc_args );

			try {
				Archives::delete( $archive['path'] );
			} catch ( \RuntimeException $e ) {
				\WP_CLI::error( $e->getMessage() );
			}

			\WP_CLI::success( sprintf( 'Deleted %s.', $archive['name'] ) );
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
		\WP_CLI::log( sprintf( 'Works without logging in until %s UTC. Download it with: wget -c -O %s \'%s\'', gmdate( 'Y-m-d H:i', $link['expires'] ), $archive['name'], $url ) );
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

			\WP_CLI::confirm( sprintf( 'Delete backup %s? You will no longer be able to roll back to it.', $prefix ), $assoc_args );

			try {
				$dropped = Backups::delete( $target, $prefix );
			} catch ( \Throwable $e ) {
				\WP_CLI::error( $e->getMessage() );
			}

			\WP_CLI::success( sprintf( 'Deleted %d backup tables and the files kept with them.', $dropped ) );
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
				'files'    => null === $files ? '-' : sprintf( '%s replaced (%s), %s added', number_format( $files['replaced'] ), Bytes::format( $files['bytes'], 1 ), number_format( $files['added'] ) ),
				'rollback' => $backup['restorable'] ? 'yes' : ( null === $backup['created'] ? 'no record' : 'newer import first' ),
			);
		}

		if ( array() === $items ) {
			\WP_CLI::log( 'No backups.' );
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
		$bar  = \WP_CLI\Utils\make_progress_bar( 'Importing into temporary tables', 100 );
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
			\WP_CLI::log( 'The URL and path are unchanged; nothing to replace.' );
		}

		$replace = TableReplacer::for_import( $cursor, $target, $pairs, $replace_guids );
		$bar     = \WP_CLI\Utils\make_progress_bar( sprintf( 'Updating URLs and paths (%d patterns)', count( $pairs ) ), 100 );
		$done    = 0;

		while ( ! $replace['done'] ) {
			$replace = TableReplacer::step( $replace, $target, microtime( true ) + self::STEP_SECONDS );
			$percent = (int) floor( TableReplacer::progress( $replace ) * 100 );
			$bar->tick( max( 0, $percent - $done ) );
			$done = $percent;
		}

		$bar->finish();

		if ( $replace['skipped_serialized'] > 0 ) {
			\WP_CLI::warning( sprintf( '%d stored value(s) looked like PHP serialized data but were already damaged, so they were left unchanged.', $replace['skipped_serialized'] ) );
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
				\WP_CLI::error( sprintf( 'Zipline cannot move sites on %s: %s', $remote, (string) ( $check['message'] ?? '' ) ) );
			}
		}

		if ( is_array( $hello['job'] ?? null ) ) {
			\WP_CLI::error( sprintf( '%s is busy with a %s (%s). Wait for it to finish, or cancel it there.', $remote, (string) ( $hello['job']['type'] ?? 'job' ), (string) ( $hello['job']['id'] ?? '' ) ) );
		}

		\WP_CLI::log( 'From: ' . ( Pipelines::PUSH === $type ? $here : $there ) );
		\WP_CLI::log( 'To:   ' . ( Pipelines::PUSH === $type ? $there : $here ) );

		\WP_CLI::confirm(
			Pipelines::PUSH === $type
				? sprintf( 'Replace %s with this site? Its database is replaced and its wp-content files are overwritten; it keeps a backup (undo with `wp zipline undo-push`).', $remote )
				: sprintf( 'Replace this site with %s? The database is replaced and wp-content files are overwritten; this site keeps a backup (undo with `wp zipline rollback`).', $remote ),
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
			\WP_CLI::error( 'Use --expires=never, 1h, 1d, 7d or 30d.' );
		}

		if ( null !== SiteKey::get() ) {
			\WP_CLI::confirm( 'Replace this site’s key? Sites using the current key can no longer connect until you add the new one there.', $assoc_args );
		}

		$key = SiteKey::create( $lifetimes[ $expires ] );

		if ( ! empty( $assoc_args['porcelain'] ) ) {
			\WP_CLI::line( $key->encode() );
			return;
		}

		\WP_CLI::line( $key->encode() );
		\WP_CLI::success(
			sprintf(
				'Created key %s%s. Add it on the other site (Connections screen, or `wp zipline connection add`). It is not shown again, and whoever has it can replace this site.',
				$key->id,
				null === $key->expires ? '' : sprintf( ', which stops working at %s UTC', gmdate( 'Y-m-d H:i', $key->expires ) )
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
			\WP_CLI::error( 'There are no connections. Add one with: wp zipline connection add' );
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

		if ( 1 !== count( $found ) ) {
			\WP_CLI::error( sprintf( '%s. See: wp zipline connection list', array() === $found ? sprintf( 'No connection matches "%s"', $name ) : sprintf( 'More than one connection matches "%s"; use its id', $name ) ) );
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
			\WP_CLI::error( 'This connection’s key is damaged. Remove it and add the other site again.' );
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

			\WP_CLI::error( rtrim( $e->getMessage(), '.' ) . '.' . ( $fallback ? ' You can still move the site with a file: `wp zipline export` on one side, `wp zipline import` on the other.' : '' ) );
		}
	}

	/**
	 * Prints what a handshake says about the other site.
	 *
	 * @param array<string, mixed> $hello Handshake.
	 */
	private static function print_remote( array $hello ): void {
		$free = $hello['storage']['free'] ?? null;

		\WP_CLI::log(
			sprintf(
				'Other site: %s (%s, WordPress %s, PHP %s, Zipline %s%s)',
				(string) ( $hello['site']['home'] ?? '?' ),
				(string) ( $hello['engine']['label'] ?? '?' ),
				(string) ( $hello['wordpress'] ?? '?' ),
				(string) ( $hello['php'] ?? '?' ),
				(string) ( $hello['zipline'] ?? '?' ),
				is_int( $free ) ? ', ' . Bytes::format( $free ) . ' free' : ''
			)
		);

		foreach ( (array) ( $hello['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && is_string( $check['message'] ?? null ) ) {
				\WP_CLI::warning( sprintf( 'On %s: %s', (string) ( $hello['site']['home'] ?? 'the other site' ), $check['message'] ) );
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
			\WP_CLI::error( 'Zipline cannot create its storage folder. Check that wp-content is writable.' );
		}

		try {
			[ $job ] = ( new JobStore() )->create( $type, Pipelines::steps_for( $type ), $options );
		} catch ( JobException $e ) {
			\WP_CLI::error( $e->getMessage() . ' Carry on with `wp zipline resume`, or stop it with `wp zipline cancel`.' );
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
				\WP_CLI::log( 'Another request (the admin screen?) is working on this job; following along…' );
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
				\WP_CLI::log( sprintf( 'The archive is kept here, so you can still move the site by file: %s', (string) Archives::find( (string) $kept['name'] ) ) );
			}

			\WP_CLI::error( sprintf( '%s failed: %s%s', ucfirst( str_replace( '_', ' ', $job->type() ) ), (string) $job->error(), in_array( $job->type(), array( Pipelines::IMPORT, Pipelines::PULL ), true ) && ! $swapped ? ' This site’s database was not changed.' : '' ) );
		}

		if ( Job::CANCELLED === $job->status() ) {
			\WP_CLI::error( sprintf( '%s was cancelled.', ucfirst( $job->type() ) ) );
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
					'Exported %s files and the database (%s) in %s: %s',
					number_format( (int) ( $packed['files'] ?? 0 ) ),
					Bytes::format( (int) ( $manifest['size'] ?? 0 ) ),
					self::elapsed( $started ),
					$archive
				)
			);
			return;
		}

		if ( Pipelines::PUSH === $job->type() ) {
			$remote = (string) ( $result['remote']['home'] ?? 'the other site' );

			\WP_CLI::success( sprintf( 'Pushed to %s in %s. Log in there with this site’s accounts.', $remote, self::elapsed( $started ) ) );
			\WP_CLI::log( sprintf( '%s kept its previous database and the files the push replaced. Undo with: wp zipline undo-push %s', $remote, $job->id() ) );
			return;
		}

		if ( Pipelines::UNDO_PUSH === $job->type() ) {
			\WP_CLI::success( sprintf( 'Undid the push in %s: %s has its previous database back, %s files put back and %s removed. Log in there with its own accounts.', self::elapsed( $started ), (string) ( $result['remote']['home'] ?? 'the other site' ), number_format( (int) $result['restored'] ), number_format( (int) $result['removed'] ) ) );
			return;
		}

		if ( Pipelines::PULL === $job->type() ) {
			\WP_CLI::success( sprintf( 'Pulled %s in %s. Log in with a user account from that site.', (string) ( $result['remote']['home'] ?? 'the other site' ), self::elapsed( $started ) ) );

			if ( ! empty( $result['backup'] ) ) {
				\WP_CLI::log( sprintf( 'The previous database and the replaced files are kept as backup %1$s. Undo with: wp zipline rollback %1$s', (string) $result['backup'] ) );
			}
			return;
		}

		if ( Pipelines::ROLLBACK === $job->type() ) {
			\WP_CLI::success( sprintf( 'Rolled back in %s: put back %s files, removed %s and restored the database. Log in with this site’s own accounts.', self::elapsed( $started ), number_format( (int) $result['restored'] ), number_format( (int) $result['removed'] ) ) );
			return;
		}

		$source = (string) ( $result['source'] ?? 'the archive' );

		if ( Pipelines::CHECK === $job->type() ) {
			\WP_CLI::success( sprintf( 'Check passed in %s: the database from %s imports cleanly here. Nothing on this site changed.', self::elapsed( $started ), $source ) );
			return;
		}

		\WP_CLI::success( sprintf( 'Imported %s in %s. Log in with a user account from that site.', $source, self::elapsed( $started ) ) );

		if ( ! empty( $result['backup'] ) ) {
			\WP_CLI::log( sprintf( 'The previous database and the replaced files are kept as backup %1$s. Undo with: wp zipline rollback %1$s', (string) $result['backup'] ) );
		}
	}

	/**
	 * Prints what an import is about to do.
	 *
	 * @param array<string, mixed> $preview ImportPreview::of() result.
	 */
	private static function print_preview( array $preview ): void {
		$site = static fn( array $facts ): string => sprintf(
			'%s (%s, WordPress %s, PHP %s, prefix %s)',
			(string) $facts['home'],
			(string) $facts['engine']['label'],
			(string) $facts['wpVersion'],
			(string) $facts['phpVersion'],
			(string) $facts['prefix']
		);

		\WP_CLI::log( 'From:     ' . $site( (array) $preview['source'] ) );
		\WP_CLI::log( 'To:       ' . $site( (array) $preview['destination'] ) );
		\WP_CLI::log(
			sprintf(
				'Contents: %s tables, %s rows; %s files (%s)',
				number_format( (int) $preview['database']['tables'] ),
				number_format( (int) $preview['database']['rows'] ),
				number_format( (int) $preview['files']['count'] ),
				Bytes::format( (int) $preview['files']['bytes'] )
			)
		);

		foreach ( (array) $preview['replacements'] as $index => $pair ) {
			\WP_CLI::log( sprintf( '%-10s%s → %s', 0 === $index ? 'Rewrites:' : '', $pair['from'], $pair['to'] ) );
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
			\WP_CLI::warning( sprintf( 'The folder for %s does not exist; the archive stays at %s.', $target, $archive ) );
			return $archive;
		}

		// rename() fails across file systems; copy then delete instead.
		if ( ! @rename( $archive, $target ) && ( ! copy( $archive, $target ) || ! unlink( $archive ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- Moving a file the user asked for; the fallback reports failure.
			\WP_CLI::warning( sprintf( 'Could not move the archive to %s; it stays at %s.', $target, $archive ) );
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
			\WP_CLI::error( 'No job is in progress. See: wp zipline jobs' );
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
		return sprintf( '%.1fs', microtime( true ) - $started );
	}
}
