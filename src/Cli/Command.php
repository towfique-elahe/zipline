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
use Zipline\Replace\ReplacePairs;
use Zipline\Replace\TableReplacer;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Move a WordPress site's database between SQLite, MySQL and MariaDB.
 *
 * ## EXAMPLES
 *
 *     # In WordPress Studio, export the database
 *     $ studio wp zipline export --db-only
 *
 *     # On the live site, import it (with a backup you can roll back to)
 *     $ wp zipline import furnible.sql --db-only
 *
 *     # Undo the last import
 *     $ wp zipline rollback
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
	 * Exports the database as one portable, MySQL-dialect SQL file.
	 *
	 * Works the same on SQLite (WordPress Studio), MySQL and MariaDB. The file
	 * records this site's URL and path, so importing it elsewhere can update them.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to write the SQL file. Default: Zipline's private archives folder.
	 *
	 * [--db-only]
	 * : Export only the database (required in this version). Full-site archives arrive with the .zipline format.
	 *
	 * [--exclude=<tables>]
	 * : Comma-separated tables to leave out.
	 *
	 * [--include=<tables>]
	 * : Comma-separated tables without the site's table prefix to export too.
	 *
	 * [--structure-only=<tables>]
	 * : Comma-separated tables to export without their rows, such as sessions.
	 *
	 * ## EXAMPLES
	 *
	 *     $ studio wp zipline export --db-only
	 *     $ wp zipline export site.sql --db-only --structure-only=wp_woocommerce_sessions
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function export( array $args, array $assoc_args ): void {
		self::require_db_only( $assoc_args );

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
				size_format( (int) filesize( $path ), 1 ),
				self::elapsed( $started ),
				$path
			)
		);
	}

	/**
	 * Replaces this site's database with one exported by Zipline.
	 *
	 * The dump is loaded into temporary tables first, so the site keeps working
	 * while it imports. Then the table prefix and the old URL and path are
	 * updated, and the new tables are swapped in at once. The tables they
	 * replace are kept as a backup: undo with `wp zipline rollback`.
	 *
	 * After the import, log in with a user account from the imported site.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : SQL file written by `wp zipline export --db-only`.
	 *
	 * [--db-only]
	 * : Import only the database (required in this version). Full-site archives arrive with the .zipline format.
	 *
	 * [--dry-run]
	 * : Import, rewrite and check everything in temporary tables, then discard them without touching the site.
	 *
	 * [--old-url=<url>]
	 * : The exported site's URL, if the file does not record it.
	 *
	 * [--replace-guids]
	 * : Also update post GUIDs. WordPress treats them as permanent IDs, so they are left alone by default.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp zipline import furnible.sql --db-only --dry-run
	 *     $ wp zipline import furnible.sql --db-only --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, string|bool> $assoc_args
	 */
	public function import( array $args, array $assoc_args ): void {
		global $wpdb;

		self::require_db_only( $assoc_args );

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

			self::save_swap( $swap, $old_home );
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
	 * Restores the database as it was before an import.
	 *
	 * ## OPTIONS
	 *
	 * [<backup>]
	 * : Backup prefix such as zlb_ab12cd_, as `wp zipline backups` lists. Default: the most recent.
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
		$records = self::swap_records();
		$prefix  = $args[0] ?? (string) array_key_first( $records );

		if ( ! isset( $records[ $prefix ] ) ) {
			\WP_CLI::error( '' === $prefix ? 'There is no import to roll back.' : sprintf( 'No rollback record for %s. See: wp zipline backups', $prefix ) );
		}

		$record = $records[ $prefix ];

		\WP_CLI::confirm( sprintf( 'Restore the database from before the import of %s on %s?', $record['source'], gmdate( 'Y-m-d H:i', $record['created'] ) . ' UTC' ), $assoc_args );

		try {
			TableSwapper::rollback( $record['swap'], Targets::current() );
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Rollback failed: ' . $e->getMessage() );
		}

		wp_delete_file( self::swap_file( $prefix ) );
		wp_cache_flush();

		\WP_CLI::success( 'The database is back to how it was before that import.' );
	}

	/**
	 * Lists the database backups kept by imports, or deletes one.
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
				$dropped = TableSwapper::drop_backups( $target, $prefix );
			} catch ( \Throwable $e ) {
				\WP_CLI::error( $e->getMessage() );
			}

			wp_delete_file( self::swap_file( $prefix ) );
			\WP_CLI::success( sprintf( 'Deleted %d backup tables.', $dropped ) );
			return;
		}

		$records = self::swap_records();
		$counts  = array();

		foreach ( $target->tables_with_prefix( 'zlb_' ) as $table ) {
			$prefix            = substr( $table, 0, 11 );
			$counts[ $prefix ] = ( $counts[ $prefix ] ?? 0 ) + 1;
		}

		if ( array() === $counts ) {
			\WP_CLI::log( 'No backups.' );
			return;
		}

		$items = array();
		foreach ( $counts as $prefix => $count ) {
			$record  = $records[ $prefix ] ?? null;
			$items[] = array(
				'backup'   => $prefix,
				'tables'   => $count,
				'created'  => null !== $record ? gmdate( 'Y-m-d H:i', $record['created'] ) . ' UTC' : '-',
				'imported' => null !== $record ? $record['source'] : '-',
				'rollback' => null !== $record ? 'yes' : 'no record',
			);
		}

		\WP_CLI\Utils\format_items( 'table', $items, array( 'backup', 'tables', 'created', 'imported', 'rollback' ) );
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
	 * Stores what rollback needs in the storage folder, which survives the swap.
	 *
	 * @param array  $swap   Swap record.
	 * @param string $source Imported site's URL.
	 * @phpstan-param array<string, mixed> $swap
	 */
	private static function save_swap( array $swap, string $source ): void {
		$record = array(
			'created' => time(),
			'source'  => $source,
			'swap'    => $swap,
		);

		file_put_contents( self::swap_file( (string) $swap['backup_prefix'] ), (string) wp_json_encode( $record ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder.
	}

	/**
	 * Rollback records, newest first, by backup prefix.
	 *
	 * @return array<string, array{created: int, source: string, swap: array<string, mixed>}>
	 */
	private static function swap_records(): array {
		$records = array();

		foreach ( (array) glob( Storage::path( 'jobs/swap-zlb_*.json' ) ) as $file ) {
			$data = json_decode( (string) file_get_contents( (string) $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

			if ( is_array( $data ) && isset( $data['swap']['backup_prefix'], $data['created'] ) ) {
				$records[ (string) $data['swap']['backup_prefix'] ] = array(
					'created' => (int) $data['created'],
					'source'  => (string) ( $data['source'] ?? '' ),
					'swap'    => (array) $data['swap'],
				);
			}
		}

		uasort( $records, static fn( array $a, array $b ): int => $b['created'] <=> $a['created'] );

		return $records;
	}

	/**
	 * Path of a rollback record.
	 *
	 * @param string $backup_prefix Backup prefix.
	 */
	private static function swap_file( string $backup_prefix ): string {
		return Storage::path( 'jobs/swap-' . preg_replace( '/[^a-z0-9_]/', '', $backup_prefix ) . '.json' );
	}

	/**
	 * Stops unless --db-only was passed.
	 *
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	private static function require_db_only( array $assoc_args ): void {
		if ( empty( $assoc_args['db-only'] ) ) {
			\WP_CLI::error( 'This version moves the database only; add --db-only. Full-site archives (files and database) arrive with the .zipline format.' );
		}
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
