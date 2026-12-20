<?php
/**
 * Tests for the server checks shown before a move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Support\Compatibility;

/**
 * Compatibility::evaluate.
 */
final class CompatibilityTest extends TestCase {

	/**
	 * A server with nothing to report.
	 *
	 * @param array<string, mixed> $changes Facts to change.
	 * @return array<string, mixed>
	 */
	private static function facts( array $changes = array() ): array {
		return $changes + array(
			'multisite'          => false,
			'storage'            => true,
			'free'               => 50000000000,
			'size'               => 300000000,
			'zlib'               => true,
			'memory'             => 268435456,
			'max_execution_time' => 30,
			'can_extend_time'    => true,
			'http_blocked'       => false,
			'https'              => true,
			'engine'             => new Engine( Engine::MARIADB, '11.4.2-MariaDB' ),
		);
	}

	/**
	 * A healthy server has no checks; WP-CLI and unknown disk space are fine.
	 */
	public function test_ready_server(): void {
		$this->assertSame( array(), Compatibility::evaluate( self::facts() ) );
		$this->assertSame(
			array(),
			Compatibility::evaluate(
				self::facts(
					array(
						'max_execution_time' => 0,
						'memory'             => 0,
						'free'               => null,
					)
				)
			),
			'No limits, unknown disk.'
		);
	}

	/**
	 * Facts that raise exactly one check, with its id and level.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
	 */
	public static function single_checks(): array {
		return array(
			'multisite'                 => array( array( 'multisite' => true ), 'multisite', 'error' ),
			'no storage'                => array( array( 'storage' => false ), 'storage', 'error' ),
			'almost no disk'            => array( array( 'free' => 50000000 ), 'disk', 'error' ),
			'less disk than the site'   => array( array( 'free' => 200000000 ), 'disk', 'warning' ),
			'no zlib'                   => array( array( 'zlib' => false ), 'zlib', 'warning' ),
			'64 MB of memory'           => array( array( 'memory' => 67108864 ), 'memory', 'warning' ),
			'10 s, cannot extend'       => array(
				array(
					'max_execution_time' => 10,
					'can_extend_time'    => false,
				),
				'time',
				'warning',
			),
			'outgoing requests blocked' => array( array( 'http_blocked' => true ), 'http', 'warning' ),
			'no https'                  => array( array( 'https' => false ), 'https', 'warning' ),
			'MySQL 5.6'                 => array( array( 'engine' => new Engine( Engine::MYSQL, '5.6.51-log' ) ), 'database', 'warning' ),
			'MariaDB 10.1'              => array( array( 'engine' => new Engine( Engine::MARIADB, '10.1.48-MariaDB' ) ), 'database', 'warning' ),
			'old SQLite integration'    => array( array( 'engine' => new Engine( Engine::SQLITE, '3.45.2', '2.0.3' ) ), 'database', 'warning' ),
		);
	}

	/**
	 * Each problem is reported on its own.
	 *
	 * @param array<string, mixed> $changes Facts to change.
	 * @param string               $id      Expected check id.
	 * @param string               $level   Expected level.
	 */
	#[DataProvider( 'single_checks' )]
	public function test_single_check( array $changes, string $id, string $level ): void {
		$checks = Compatibility::evaluate( self::facts( $changes ) );

		$this->assertCount( 1, $checks );
		$this->assertSame( array( $id, $level ), array( $checks[0]['id'], $checks[0]['level'] ) );
		$this->assertMatchesRegularExpression( '/^[A-Z].*\.$/', $checks[0]['message'], 'A full sentence.' );
	}

	/**
	 * Things that are fine: a short limit PHP can extend, supported versions.
	 */
	public function test_not_problems(): void {
		$fine = array(
			array(
				'max_execution_time' => 10,
				'can_extend_time'    => true,
			),
			array( 'engine' => new Engine( Engine::MYSQL, '5.7.44' ) ),
			array( 'engine' => new Engine( Engine::MYSQL, '8.0.36' ) ),
			array( 'engine' => new Engine( Engine::MARIADB, '10.3.39-MariaDB' ) ),
			array( 'engine' => new Engine( Engine::SQLITE, '3.45.2', '3.2.0' ) ),
			array( 'engine' => new Engine( Engine::SQLITE, '3.45.2', '' ) ),
			array( 'memory' => 134217728 ),
		);

		foreach ( $fine as $changes ) {
			$this->assertSame( array(), Compatibility::evaluate( self::facts( $changes ) ), (string) wp_json_encode( array_keys( $changes ) ) );
		}
	}

	/**
	 * Errors come before warnings, whatever order they were found in.
	 */
	public function test_errors_first(): void {
		$checks = Compatibility::evaluate(
			self::facts(
				array(
					'zlib'      => false,
					'multisite' => true,
					'https'     => false,
					'storage'   => false,
				)
			)
		);

		$this->assertSame( array( 'error', 'error', 'warning', 'warning' ), array_column( $checks, 'level' ) );
		$this->assertStringContainsString( 'multisite network', $checks[0]['message'] );
	}
}
