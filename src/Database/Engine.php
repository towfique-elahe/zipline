<?php
/**
 * Which database engine a site runs on.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable description of a site's database engine.
 */
final class Engine {

	public const SQLITE  = 'sqlite';
	public const MYSQL   = 'mysql';
	public const MARIADB = 'mariadb';

	/**
	 * Creates the description.
	 *
	 * @param string $type           One of the SQLITE, MYSQL or MARIADB constants.
	 * @param string $version        Engine version, such as "3.46.1", "8.0.36" or "10.6.12". May be empty if unknown.
	 * @param string $driver_version For SQLite, the version of WordPress's SQLite integration; otherwise empty.
	 * @param string $host           "studio" when the site runs in WordPress Studio; otherwise empty.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $version,
		public readonly string $driver_version = '',
		public readonly string $host = ''
	) {}

	/**
	 * Whether the site stores its data in SQLite.
	 */
	public function is_sqlite(): bool {
		return self::SQLITE === $this->type;
	}

	/**
	 * Product name: "SQLite", "MySQL" or "MariaDB".
	 */
	public function name(): string {
		return match ( $this->type ) {
			self::SQLITE  => 'SQLite',
			self::MARIADB => 'MariaDB',
			default       => 'MySQL',
		};
	}

	/**
	 * Short label for badges: "SQLite · Studio", "MySQL 8.0", "MariaDB 10.6".
	 */
	public function label(): string {
		if ( $this->is_sqlite() ) {
			return 'studio' === $this->host ? 'SQLite · Studio' : 'SQLite';
		}

		$parts = explode( '.', $this->version );

		if ( count( $parts ) < 2 ) {
			return $this->name();
		}

		return $this->name() . ' ' . $parts[0] . '.' . $parts[1];
	}

	/**
	 * Data for the REST API and the archive manifest.
	 *
	 * @return array{type: string, name: string, version: string, driverVersion: string, host: string, label: string}
	 */
	public function to_array(): array {
		return array(
			'type'          => $this->type,
			'name'          => $this->name(),
			'version'       => $this->version,
			'driverVersion' => $this->driver_version,
			'host'          => $this->host,
			'label'         => $this->label(),
		);
	}
}
