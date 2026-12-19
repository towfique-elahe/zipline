<?php
/**
 * Files that belong to this server, not to the site, and must never move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Filesystem;

use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Knows which files make up the hosting environment.
 *
 * A WordPress Studio site runs on SQLite through a db.php drop-in and an
 * mu-plugin, loads Studio's own mu-plugin, and keeps its data in
 * wp-content/database. Copying any of that to a MySQL host would break the
 * destination, and copying a MySQL host's caching drop-ins into Studio would
 * break Studio. So these are never exported, and never overwritten on import:
 *
 * - wp-config.php (credentials, salts and host constants);
 * - the SQLite drop-in (wp-content/db.php when it is the SQLite one), the
 *   SQLite integration mu-plugin, Studio's loader mu-plugin, and the SQLite
 *   database folder;
 * - caching drop-ins tied to a host's services (object-cache.php,
 *   advanced-cache.php);
 * - Zipline's own storage folder and Zipline itself (the destination keeps
 *   its own copy).
 *
 * @phpstan-type Context array{abspath: string, content_dir: string, plugin_dir: string, storage_dir: string, database_dir: string}
 */
final class Environment {

	private const HOST_DROPINS = array( 'object-cache.php', 'advanced-cache.php' );

	/**
	 * The running site's paths.
	 *
	 * @return array
	 * @phpstan-return Context
	 */
	public static function current(): array {
		return array(
			'abspath'      => self::normalize( ABSPATH ),
			'content_dir'  => self::normalize( WP_CONTENT_DIR ),
			'plugin_dir'   => defined( 'ZIPLINE_PATH' ) ? self::normalize( ZIPLINE_PATH ) : '',
			'storage_dir'  => self::normalize( Storage::path() ),
			'database_dir' => defined( 'FQDBDIR' ) ? self::normalize( (string) FQDBDIR ) : '',
		);
	}

	/**
	 * Absolute paths (files or folders) that are never exported or overwritten.
	 *
	 * @param array $context Paths, as current() returns them.
	 * @return list<string>
	 * @phpstan-param Context $context
	 */
	public static function protected_paths( array $context ): array {
		$content = $context['content_dir'];
		$paths   = array(
			$context['abspath'] . '/wp-config.php',
			$content . '/mu-plugins/sqlite-database-integration',
			$content . '/mu-plugins/99-studio-loader.php',
			$content . '/database',
		);

		if ( self::is_sqlite_dropin( $content . '/db.php' ) ) {
			$paths[] = $content . '/db.php';
		}

		foreach ( self::HOST_DROPINS as $dropin ) {
			$paths[] = $content . '/' . $dropin;
		}

		foreach ( array( 'plugin_dir', 'storage_dir', 'database_dir' ) as $key ) {
			if ( '' !== $context[ $key ] ) {
				$paths[] = $context[ $key ];
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Whether a db.php drop-in is WordPress's SQLite integration.
	 *
	 * @param string $file Path of a db.php file.
	 */
	public static function is_sqlite_dropin( string $file ): bool {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return false;
		}

		$head = (string) file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		return str_contains( $head, 'SQLITE_DB_DROPIN_VERSION' ) || str_contains( $head, 'SQLite integration (Drop-in)' );
	}

	/**
	 * An absolute path with forward slashes and no trailing slash.
	 *
	 * @param string $path Path.
	 */
	public static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );

		return '/' === $path ? $path : rtrim( $path, '/' );
	}
}
