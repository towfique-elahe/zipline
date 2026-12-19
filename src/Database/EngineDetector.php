<?php
/**
 * Detects whether WordPress is running on SQLite, MySQL or MariaDB.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the database engine behind $wpdb.
 *
 * SQLite must be checked first: WordPress's SQLite integration emulates MySQL,
 * so its server info reads like "8.0.38-mysql-on-sqlite-3.2.0" and
 * $wpdb->db_version() reports a MySQL version.
 */
final class EngineDetector {

	/**
	 * Detects the engine of the current site.
	 */
	public static function detect(): Engine {
		global $wpdb;

		$host = defined( 'STUDIO_SITE_ID' ) ? 'studio' : '';

		if ( self::is_sqlite() ) {
			return new Engine(
				Engine::SQLITE,
				self::get_sqlite_library_version(),
				defined( 'SQLITE_DRIVER_VERSION' ) ? (string) SQLITE_DRIVER_VERSION : '',
				$host
			);
		}

		$engine = self::from_server_info( (string) $wpdb->db_server_info(), (string) $wpdb->db_version() );

		return new Engine( $engine->type, $engine->version, $engine->driver_version, $host );
	}

	/**
	 * Reads the engine and version from a MySQL server info string.
	 *
	 * Examples: "8.0.36", "5.5.5-10.6.12-MariaDB-1:10.6.12+maria~ubu2004",
	 * "10.11.6-MariaDB-log", "8.0.38-mysql-on-sqlite-3.2.0".
	 *
	 * @param string $server_info      Value of $wpdb->db_server_info().
	 * @param string $fallback_version Version to use when none can be read, usually $wpdb->db_version().
	 */
	public static function from_server_info( string $server_info, string $fallback_version = '' ): Engine {
		if ( 1 === preg_match( '/mysql-on-sqlite-(\d+(?:\.\d+)*)/i', $server_info, $matches ) ) {
			return new Engine( Engine::SQLITE, '', $matches[1] );
		}

		if ( false !== stripos( $server_info, 'mariadb' ) ) {
			// MariaDB may prefix "5.5.5-" for old clients; the real version sits right before "-MariaDB".
			$version = 1 === preg_match( '/(\d+\.\d+\.\d+)-mariadb/i', $server_info, $matches )
				? $matches[1]
				: $fallback_version;

			return new Engine( Engine::MARIADB, $version );
		}

		$version = 1 === preg_match( '/^(\d+\.\d+\.\d+)/', $server_info, $matches )
			? $matches[1]
			: $fallback_version;

		return new Engine( Engine::MYSQL, $version );
	}

	/**
	 * Whether $wpdb is WordPress's SQLite integration.
	 */
	private static function is_sqlite(): bool {
		global $wpdb;

		return ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE )
			|| defined( 'SQLITE_DB_DROPIN_VERSION' )
			|| ( $wpdb instanceof \wpdb && 'WP_SQLite_DB' === get_class( $wpdb ) );
	}

	/**
	 * Version of the SQLite library the site uses, or '' if the driver cannot say.
	 *
	 * The SQLite integration (3.x) exposes it on its driver, $wpdb->dbh.
	 */
	private static function get_sqlite_library_version(): string {
		global $wpdb;

		$driver = $wpdb->dbh ?? null;

		if ( is_object( $driver ) && method_exists( $driver, 'get_sqlite_version' ) ) {
			return (string) $driver->get_sqlite_version();
		}

		return '';
	}
}
