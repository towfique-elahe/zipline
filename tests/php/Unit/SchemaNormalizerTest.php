<?php
/**
 * CREATE TABLE normalization per target engine.
 *
 * Snapshots live in tests/php/fixtures/schema/expected. After an intended
 * change, regenerate them with `ZIPLINE_UPDATE_SNAPSHOTS=1 composer test`
 * and review the diff.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Database\SchemaNormalizer;

/**
 * SchemaNormalizer.
 */
final class SchemaNormalizerTest extends TestCase {

	private const FIXTURES = __DIR__ . '/../fixtures/schema';

	/**
	 * Targets every fixture is normalized for.
	 *
	 * @return array<string, Engine>
	 */
	private static function targets(): array {
		return array(
			'sqlite'          => new Engine( Engine::SQLITE, '3.45.2', '3.2.0' ),
			'mysql-8.0.36'    => new Engine( Engine::MYSQL, '8.0.36' ),
			'mysql-5.7.44'    => new Engine( Engine::MYSQL, '5.7.44' ),
			'mysql-5.6.51'    => new Engine( Engine::MYSQL, '5.6.51' ),
			'mariadb-10.1.48' => new Engine( Engine::MARIADB, '10.1.48' ),
			'mariadb-10.6.12' => new Engine( Engine::MARIADB, '10.6.12' ),
			'mariadb-11.4.2'  => new Engine( Engine::MARIADB, '11.4.2' ),
		);
	}

	/**
	 * Every fixture crossed with every target.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function snapshots(): array {
		$cases = array();

		foreach ( (array) glob( self::FIXTURES . '/*.sql' ) as $file ) {
			$fixture = basename( (string) $file, '.sql' );

			foreach ( array_keys( self::targets() ) as $target ) {
				$cases[ "{$fixture} → {$target}" ] = array( $fixture, $target );
			}
		}

		return $cases;
	}

	/**
	 * Output for each fixture and target matches its reviewed snapshot.
	 *
	 * @param string $fixture Fixture name.
	 * @param string $target  Target key.
	 */
	#[DataProvider( 'snapshots' )]
	public function test_snapshot( string $fixture, string $target ): void {
		$result = SchemaNormalizer::normalize(
			(string) file_get_contents( self::FIXTURES . "/{$fixture}.sql" ),
			self::targets()[ $target ]
		);

		$actual = $result->sql . ";\n";
		foreach ( $result->warnings as $warning ) {
			$actual .= "-- warning: {$warning}\n";
		}

		$snapshot = self::FIXTURES . "/expected/{$fixture}.{$target}.sql";

		if ( getenv( 'ZIPLINE_UPDATE_SNAPSHOTS' ) ) {
			file_put_contents( $snapshot, $actual );
		}

		$this->assertFileExists( $snapshot, 'Missing snapshot; run with ZIPLINE_UPDATE_SNAPSHOTS=1 and review it.' );
		$this->assertSame( file_get_contents( $snapshot ), $actual );
	}

	/**
	 * Normalizing twice changes nothing more.
	 *
	 * @param string $fixture Fixture name.
	 * @param string $target  Target key.
	 */
	#[DataProvider( 'snapshots' )]
	public function test_idempotent( string $fixture, string $target ): void {
		$engine = self::targets()[ $target ];
		$once   = SchemaNormalizer::normalize( (string) file_get_contents( self::FIXTURES . "/{$fixture}.sql" ), $engine );
		$twice  = SchemaNormalizer::normalize( $once->sql, $engine );

		$this->assertSame( $once->sql, $twice->sql );
		$this->assertSame( $once->name, $twice->name );
	}

	/**
	 * Collations are mapped only where the target lacks them.
	 */
	public function test_collation_mapping(): void {
		$mysql8   = new Engine( Engine::MYSQL, '8.0.36' );
		$mysql57  = new Engine( Engine::MYSQL, '5.7.44' );
		$mysql55  = new Engine( Engine::MYSQL, '5.5.62' );
		$maria106 = new Engine( Engine::MARIADB, '10.6.12' );
		$maria114 = new Engine( Engine::MARIADB, '11.4.2' );
		$sqlite   = new Engine( Engine::SQLITE, '3.45.2' );

		$this->assertSame( 'utf8mb4_0900_ai_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', $mysql8 ) );
		$this->assertSame( 'utf8mb4_unicode_520_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', $mysql57 ) );
		$this->assertSame( 'utf8mb4_unicode_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', $mysql55 ) );
		$this->assertSame( 'utf8mb4_unicode_520_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', $maria114 ) );
		$this->assertSame( 'utf8mb4_uca1400_ai_ci', SchemaNormalizer::map_collation( 'utf8mb4_uca1400_ai_ci', $maria114 ) );
		$this->assertSame( 'utf8mb4_unicode_520_ci', SchemaNormalizer::map_collation( 'utf8mb4_uca1400_ai_ci', $maria106 ) );
		$this->assertSame( 'utf8mb4_unicode_520_ci', SchemaNormalizer::map_collation( 'utf8mb4_uca1400_ai_ci', $mysql8 ) );
		$this->assertSame( 'utf8_general_ci', SchemaNormalizer::map_collation( 'utf8mb3_general_ci', $mysql57 ) );
		$this->assertSame( 'utf8mb4_unicode_520_ci', SchemaNormalizer::map_collation( 'UTF8MB4_UNICODE_520_CI', $mysql57 ) );
		$this->assertSame( 'latin1_swedish_ci', SchemaNormalizer::map_collation( 'latin1_swedish_ci', $maria106 ) );
		$this->assertSame( 'utf8mb4_0900_ai_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', $sqlite ) );
		$this->assertSame( 'utf8mb4_0900_ai_ci', SchemaNormalizer::map_collation( 'utf8mb4_0900_ai_ci', new Engine( Engine::MYSQL, '' ) ) );
	}

	/**
	 * Text that is not a CREATE TABLE is refused.
	 */
	public function test_rejects_other_statements(): void {
		$this->expectException( \InvalidArgumentException::class );
		SchemaNormalizer::normalize( 'CREATE VIEW v AS SELECT 1', new Engine( Engine::MYSQL, '8.0.36' ) );
	}

	/**
	 * Unbalanced parentheses are refused.
	 */
	public function test_rejects_unbalanced_parentheses(): void {
		$this->expectException( \InvalidArgumentException::class );
		SchemaNormalizer::normalize( 'CREATE TABLE `t` (`a` int, KEY `k` (`a`)', new Engine( Engine::MYSQL, '8.0.36' ) );
	}

	/**
	 * Quoted parentheses, commas and backticks do not confuse the parser.
	 */
	public function test_handles_quoted_punctuation(): void {
		$result = SchemaNormalizer::normalize(
			"CREATE TABLE `we``ird` (`a` varchar(10) NOT NULL DEFAULT ',)(', `b` enum('x,y','z') DEFAULT NULL COMMENT 'it''s (fine)') ENGINE=InnoDB",
			new Engine( Engine::MYSQL, '8.0.36' )
		);

		$this->assertSame( 'we`ird', $result->name );
		$this->assertSame(
			"CREATE TABLE `we``ird` (\n  `a` varchar(10) NOT NULL DEFAULT ',)(',\n  `b` enum('x,y','z') DEFAULT NULL COMMENT 'it''s (fine)'\n) ENGINE=InnoDB ROW_FORMAT=DYNAMIC",
			$result->sql
		);
	}
}
