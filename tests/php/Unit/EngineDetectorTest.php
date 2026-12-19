<?php
/**
 * Engine detection from MySQL/MariaDB server info strings, and engine labels.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Database\EngineDetector;

/**
 * EngineDetector::from_server_info() and Engine::label().
 */
final class EngineDetectorTest extends TestCase {

	/**
	 * Server info strings seen in the wild, and what they must resolve to.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function server_infos(): array {
		return array(
			'MySQL 8'                     => array( '8.0.36', Engine::MYSQL, '8.0.36' ),
			'MySQL 5.7 with suffix'       => array( '5.7.44-log', Engine::MYSQL, '5.7.44' ),
			'MariaDB with 5.5.5 prefix'   => array( '5.5.5-10.6.12-MariaDB-1:10.6.12+maria~ubu2004', Engine::MARIADB, '10.6.12' ),
			'MariaDB 11'                  => array( '11.4.2-MariaDB-log', Engine::MARIADB, '11.4.2' ),
			'MySQL-on-SQLite (Studio)'    => array( '8.0.38-mysql-on-sqlite-3.2.0', Engine::SQLITE, '' ),
			'Unknown falls back to MySQL' => array( 'custom-build', Engine::MYSQL, '8.0.1' ),
		);
	}

	/**
	 * Each server info string resolves to the right engine and version.
	 *
	 * @param string $server_info Raw server info.
	 * @param string $type        Expected engine type.
	 * @param string $version     Expected version.
	 */
	#[DataProvider( 'server_infos' )]
	public function test_reads_engine_and_version( string $server_info, string $type, string $version ): void {
		$engine = EngineDetector::from_server_info( $server_info, '8.0.1' );

		$this->assertSame( $type, $engine->type );
		$this->assertSame( $version, $engine->version );
	}

	/**
	 * The emulated MySQL version of the SQLite driver is never taken for a real one.
	 */
	public function test_sqlite_emulation_keeps_driver_version(): void {
		$engine = EngineDetector::from_server_info( '8.0.38-mysql-on-sqlite-3.2.0' );

		$this->assertTrue( $engine->is_sqlite() );
		$this->assertSame( '3.2.0', $engine->driver_version );
	}

	/**
	 * Labels used on badges.
	 */
	public function test_labels(): void {
		$this->assertSame( 'SQLite · Studio', ( new Engine( Engine::SQLITE, '3.45.2', '3.2.0', 'studio' ) )->label() );
		$this->assertSame( 'SQLite', ( new Engine( Engine::SQLITE, '3.45.2' ) )->label() );
		$this->assertSame( 'MySQL 8.0', ( new Engine( Engine::MYSQL, '8.0.36' ) )->label() );
		$this->assertSame( 'MariaDB 10.6', ( new Engine( Engine::MARIADB, '10.6.12' ) )->label() );
		$this->assertSame( 'MySQL', ( new Engine( Engine::MYSQL, '' ) )->label() );
	}
}
