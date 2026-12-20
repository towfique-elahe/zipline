<?php
/**
 * Measures how much data a migration of this site would move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Database\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Sizes of the database, media, plugins and themes, cached for a few minutes.
 *
 * Walking a large uploads folder can take a long time, so measuring stops at a
 * time budget and reports `complete: false`; the totals are then lower bounds.
 */
final class SiteSize {

	private const TRANSIENT = 'zipline_site_size';

	private const CACHE_SECONDS = 15 * MINUTE_IN_SECONDS;

	private const TIME_BUDGET_SECONDS = 5.0;

	/**
	 * Folder names never counted, at any depth: the biggest of the default
	 * export exclusions. Zipline's own plugin and storage folders are skipped
	 * too, since exports leave them out.
	 */
	private const SKIP_DIRS = array( 'node_modules', '.git' );

	/**
	 * Returns the cached measurement, measuring again when asked or when stale.
	 *
	 * @param Engine $engine  The site's database engine.
	 * @param bool   $refresh Ignore the cache and measure now.
	 * @return array{total: int, complete: bool, measuredAt: int, parts: list<array{key: string, bytes: int, files: int}>}
	 */
	public static function get( Engine $engine, bool $refresh = false ): array {
		$cached = $refresh ? false : get_transient( self::TRANSIENT );

		if ( is_array( $cached ) && isset( $cached['parts'], $cached['total'] ) ) {
			/**
			 * The value measure() stored.
			 *
			 * @var array{total: int, complete: bool, measuredAt: int, parts: list<array{key: string, bytes: int, files: int}>} $cached
			 */
			return $cached;
		}

		$size = self::measure( $engine );
		set_transient( self::TRANSIENT, $size, self::CACHE_SECONDS );

		return $size;
	}

	/**
	 * Measures every part now.
	 *
	 * @param Engine $engine The site's database engine.
	 * @return array{total: int, complete: bool, measuredAt: int, parts: list<array{key: string, bytes: int, files: int}>}
	 */
	private static function measure( Engine $engine ): array {
		$deadline = microtime( true ) + self::TIME_BUDGET_SECONDS;
		$complete = true;
		$uploads  = wp_upload_dir( null, false );

		$parts = array(
			array(
				'key'   => 'database',
				'bytes' => self::database_bytes( $engine ),
				'files' => 0,
			),
		);

		$folders = array(
			'media'   => (string) $uploads['basedir'],
			'plugins' => WP_PLUGIN_DIR,
			'themes'  => get_theme_root(),
		);

		foreach ( $folders as $key => $dir ) {
			$measured = self::directory_size( $dir, $deadline );
			$complete = $complete && $measured['complete'];
			$parts[]  = array(
				'key'   => $key,
				'bytes' => $measured['bytes'],
				'files' => $measured['files'],
			);
		}

		return array(
			'total'      => (int) array_sum( array_column( $parts, 'bytes' ) ),
			'complete'   => $complete,
			'measuredAt' => time(),
			'parts'      => $parts,
		);
	}

	/**
	 * Size of this site's tables (those using its table prefix).
	 *
	 * @param Engine $engine The site's database engine.
	 */
	private static function database_bytes( Engine $engine ): int {
		global $wpdb;

		if ( $engine->is_sqlite() ) {
			// The SQLite file holds only this site, so its size on disk is the database size.
			$file = defined( 'FQDB' ) ? (string) FQDB : '';

			return '' !== $file && is_readable( $file ) ? (int) filesize( $file ) : 0;
		}

		$bytes = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached by the caller in a transient.
			$wpdb->prepare(
				'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);

		return (int) $bytes;
	}

	/**
	 * Total size and file count of a folder, without following symlinks.
	 *
	 * @param string $dir      Absolute folder path.
	 * @param float  $deadline microtime(true) value at which to stop.
	 * @return array{bytes: int, files: int, complete: bool}
	 */
	private static function directory_size( string $dir, float $deadline ): array {
		$result = array(
			'bytes'    => 0,
			'files'    => 0,
			'complete' => true,
		);

		if ( ! is_dir( $dir ) ) {
			return $result;
		}

		$own       = array_filter( array( defined( 'ZIPLINE_PATH' ) ? rtrim( ZIPLINE_PATH, '/' ) : '', rtrim( Storage::path(), '/' ) ) );
		$directory = new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS );
		$filter    = new \RecursiveCallbackFilterIterator(
			$directory,
			static function ( \SplFileInfo $item ) use ( $own ): bool {
				return ! ( $item->isDir() && ( in_array( $item->getFilename(), self::SKIP_DIRS, true ) || in_array( $item->getPathname(), $own, true ) ) );
			}
		);
		$files     = new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );

		foreach ( $files as $file ) {
			if ( ! $file instanceof \SplFileInfo || $file->isLink() || ! $file->isFile() ) {
				continue;
			}

			$result['bytes'] += (int) $file->getSize();
			++$result['files'];

			// Checking the clock every 256 files keeps the overhead negligible.
			if ( 0 === ( $result['files'] & 255 ) && microtime( true ) > $deadline ) {
				$result['complete'] = false;
				break;
			}
		}

		return $result;
	}
}
