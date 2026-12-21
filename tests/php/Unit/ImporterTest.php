<?php
/**
 * Crash-safe import into temporary tables.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Database\ImportException;
use Zipline\Database\Importer;
use Zipline\Database\RowEscaper;
use Zipline\Database\Target\MySqlTarget;
use Zipline\Database\Target\WpdbTarget;
use Zipline\Tests\Support\FakeTarget;

/**
 * Importer, run against FakeTarget.
 */
final class ImporterTest extends TestCase {

	private const TEMP = 'zlt_test01_';

	/**
	 * Dump file.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Destination double.
	 *
	 * @var FakeTarget
	 */
	private FakeTarget $target;

	/**
	 * Option rows written to the dump.
	 *
	 * @var list<list<string|null>>
	 */
	private array $options = array();

	/**
	 * Writes a dump with three tables, foreign statements and awkward values.
	 */
	protected function setUp(): void {
		$this->target = new FakeTarget( new Engine( Engine::MARIADB, '10.6.12' ) );
		$this->path   = (string) tempnam( sys_get_temp_dir(), 'zipline-import-' );

		for ( $i = 1; $i <= 30; $i++ ) {
			$this->options[] = array( (string) $i, "option_{$i}", 0 === $i % 3 ? "it's\n\\\"x\" 🚀" : null );
		}

		$columns = array( 'option_id', 'option_name', 'option_value' );
		$kinds   = array( RowEscaper::NUMBER, RowEscaper::TEXT, RowEscaper::TEXT );

		$dump  = "-- Zipline database export\n-- Source engine: MySQL 8.0.36\n-- Table prefix: wp_\n-- Tables: 3\n-- Created: 2026-12-20T00:00:00+00:00\n\n";
		$dump .= "/*!40101 SET NAMES utf8mb4 */;\n";
		$dump .= "-- Table: wp_options\nCREATE TABLE `wp_options` (\n  `option_id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext,\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;\n";

		foreach ( array_chunk( $this->options, 7 ) as $chunk ) {
			$dump .= RowEscaper::insert( 'wp_options', $columns, $chunk, $kinds );
		}

		$dump .= "DROP DATABASE WordPress;\nLOCK TABLES `wp_users` WRITE;\n";
		$dump .= "-- Table: custom_log\nCREATE TABLE `custom_log` (`id` int NOT NULL, `msg` text, PRIMARY KEY (`id`)) ENGINE=MyISAM;\n";
		$dump .= RowEscaper::insert( 'custom_log', array( 'id', 'msg' ), array( array( '1', 'hello' ), array( '2', 'world' ) ), array( RowEscaper::NUMBER ) );
		$dump .= "-- Table: wp_term_relationships\nCREATE TABLE `wp_term_relationships` (`object_id` bigint unsigned NOT NULL, PRIMARY KEY (`object_id`)) ENGINE=InnoDB;\n";
		$dump .= "\n-- Zipline export complete: 3 tables, 32 rows\n";

		file_put_contents( $this->path, $dump );
	}

	/**
	 * Removes the dump.
	 */
	protected function tearDown(): void {
		if ( is_file( $this->path ) ) {
			unlink( $this->path );
		}
	}

	/**
	 * Tables land under the temporary prefix, normalized, with every row, and foreign statements are skipped.
	 */
	public function test_imports_into_temporary_tables(): void {
		$cursor = $this->import_all();

		$this->assertTrue( $cursor['done'] );
		$this->assertSame( 1.0, Importer::progress( $cursor ) );
		$this->assertSame(
			array(
				'wp_options'            => array(
					'temp'  => 'zlt_test01_options',
					'final' => 'wpx_options',
				),
				'custom_log'            => array(
					'temp'  => 'zlt_test01__custom_log',
					'final' => 'custom_log',
				),
				'wp_term_relationships' => array(
					'temp'  => 'zlt_test01_term_relationships',
					'final' => 'wpx_term_relationships',
				),
			),
			$cursor['tables']
		);

		$this->assertSame( $this->options, $this->target->rows( 'zlt_test01_options' ) );
		$this->assertSame( array( array( '1', 'hello' ), array( '2', 'world' ) ), $this->target->rows( 'zlt_test01__custom_log' ) );
		$this->assertSame( array(), $this->target->rows( 'zlt_test01_term_relationships' ) );
		$this->assertSame(
			array(
				'wp_options'            => 30,
				'custom_log'            => 2,
				'wp_term_relationships' => 0,
			),
			$cursor['rows']
		);

		// Normalized for MariaDB: collation mapped, AUTO_INCREMENT counter kept, MyISAM converted.
		$this->assertStringContainsString( 'COLLATE=utf8mb4_unicode_520_ci', $this->target->creates['zlt_test01_options'] );
		$this->assertStringContainsString( 'AUTO_INCREMENT=31 ', $this->target->creates['zlt_test01_options'] );
		$this->assertStringContainsString( 'ENGINE=InnoDB', $this->target->creates['zlt_test01__custom_log'] );

		// Nothing outside the temporary prefix was touched, and foreign statements never ran.
		foreach ( array_keys( $this->target->tables ) as $table ) {
			$this->assertStringStartsWith( self::TEMP, $table );
		}
		$this->assertSame( 3, $cursor['skipped'] );
		$this->assertEmpty( preg_grep( '/^(DROP DATABASE|LOCK|SET|\/\*!)/', $this->target->log ) );
		$this->assertContains( 'Skipped a statement Zipline does not run: DROP DATABASE WordPress', $cursor['warnings'] );
	}

	/**
	 * One statement per step gives the same result, and DDL never runs inside a transaction.
	 */
	public function test_small_steps(): void {
		$cursor = $this->start();
		$steps  = 0;

		while ( ! $cursor['done'] ) {
			$cursor = Importer::step( $cursor, $this->target, 0.0 );
			++$steps;
		}

		$this->assertGreaterThan( 8, $steps );
		$this->assertSame( $this->options, $this->target->rows( 'zlt_test01_options' ) );

		$open = false;
		foreach ( $this->target->log as $statement ) {
			if ( 'START TRANSACTION' === $statement ) {
				$open = true;
			} elseif ( 'COMMIT' === $statement || 'ROLLBACK' === $statement ) {
				$open = false;
			} elseif ( $open ) {
				$this->assertDoesNotMatchRegularExpression( '/^(CREATE|DROP)/', $statement );
			}
		}
	}

	/**
	 * A step that committed but whose cursor was lost (crash before saving) is not replayed.
	 */
	public function test_lost_cursor_after_commit_does_not_duplicate_rows(): void {
		$cursor = $this->start();
		$cursor = Importer::step( $cursor, $this->target, 0.0 ); // CREATE wp_options.

		$stale = $cursor;
		Importer::step( $stale, $this->target, 0.0 ); // Commits a batch; pretend the result was never saved.

		$cursor = $stale;
		while ( ! $cursor['done'] ) {
			$cursor = Importer::step( $cursor, $this->target, 0.0 );
		}

		$this->assertSame( $this->options, $this->target->rows( 'zlt_test01_options' ) );
		$this->assertSame( 30, $cursor['rows']['wp_options'] );
	}

	/**
	 * A failure mid-transaction rolls back; retrying the same cursor finishes without duplicates.
	 */
	public function test_retry_after_failure(): void {
		$cursor                     = $this->start();
		$this->target->fail_once_on = "'option_15'";
		$failures                   = 0;

		while ( ! $cursor['done'] ) {
			try {
				$cursor = Importer::step( $cursor, $this->target, microtime( true ) + 60 );
			} catch ( ImportException $e ) {
				++$failures;
				$this->assertSame( 'Simulated failure', $e->getMessage() );
			}
		}

		$this->assertSame( 1, $failures );
		$this->assertContains( 'ROLLBACK', $this->target->log );
		$this->assertSame( $this->options, $this->target->rows( 'zlt_test01_options' ) );
	}

	/**
	 * Statements bigger than the server accepts fail with advice.
	 */
	public function test_statement_too_large(): void {
		$this->target->max_bytes = 200;

		$this->expectException( ImportException::class );
		$this->expectExceptionMessageMatches( '/max_allowed_packet/' );
		$this->import_all();
	}

	/**
	 * INSERTs into tables the dump never defined are refused.
	 */
	public function test_insert_into_undeclared_table(): void {
		file_put_contents( $this->path, "INSERT INTO `wp_users` (`ID`) VALUES\n(1);\n" );

		$this->expectException( ImportException::class );
		$this->expectExceptionMessage( 'The dump inserts into wp_users before defining it.' );
		$this->import_all();
	}

	/**
	 * An INSERT that would do more than add literal rows is refused, before
	 * anything runs: it could read live tables or files into the site.
	 *
	 * @param string $values What follows the column list.
	 */
	#[DataProvider( 'reaching_inserts' )]
	public function test_insert_must_be_literal_rows( string $values ): void {
		$create = "CREATE TABLE `wp_options` (`option_id` int NOT NULL, `option_name` varchar(191), `option_value` longtext, PRIMARY KEY (`option_id`));\n";
		file_put_contents( $this->path, $create . "INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) {$values};\n" );

		try {
			$this->import_all();
			$this->fail( 'Expected the INSERT to be refused.' );
		} catch ( ImportException $e ) {
			$this->assertStringContainsString( 'does more than add rows of values', $e->getMessage() );
		}

		$this->assertEmpty( preg_grep( '/^INSERT INTO `zlt_test01_options`/', $this->target->log ), 'Nothing was inserted.' );
	}

	/**
	 * INSERTs that reach beyond their own rows.
	 *
	 * @return array<string, array{string}>
	 */
	public static function reaching_inserts(): array {
		return array(
			'INSERT … SELECT'    => array( 'SELECT 1, `user_pass`, \'\' FROM `wp_users`' ),
			'function call'      => array( "VALUES (1, LOAD_FILE('/etc/passwd'), '')" ),
			'subquery'           => array( "VALUES (1, 'a', ''), (2, (SELECT `user_pass` FROM `wp_users` LIMIT 1), '')" ),
			'other database'     => array( "VALUES (1, 'a', '') ON DUPLICATE KEY UPDATE `option_value` = (SELECT 1 FROM `other`.`t`)" ),
			'executable comment' => array( "VALUES (1, 'a', /*!50000 (SELECT 1) */ '')" ),
			'expression'         => array( "VALUES (1, 'a', 1 + 1)" ),
		);
	}

	/**
	 * A table outside the archive's prefix keeps its name, but never one of
	 * this site's own table names, or Zipline's staged or backup tables.
	 *
	 * @param string $table Table name in the dump.
	 */
	#[DataProvider( 'reserved_tables' )]
	public function test_unprefixed_table_cannot_take_reserved_names( string $table ): void {
		file_put_contents( $this->path, "CREATE TABLE `{$table}` (`id` int);\n" );

		$this->expectException( ImportException::class );
		$this->expectExceptionMessageMatches( '/outside its table prefix/' );
		$this->import_all();
	}

	/**
	 * Names an archive may not give an unprefixed table (this site's prefix is wpx_).
	 *
	 * @return array<string, array{string}>
	 */
	public static function reserved_tables(): array {
		return array(
			'this site’s options' => array( 'wpx_options' ),
			'any case'            => array( 'WPX_users' ),
			'a staged table'      => array( 'zlt_abc123_options' ),
			'a backup table'      => array( 'zlb_abc123_options' ),
		);
	}

	/**
	 * Over-long temporary names are hashed; over-long final names are refused.
	 */
	public function test_long_table_names(): void {
		$long = 'wp_' . str_repeat( 'x', 55 );
		file_put_contents( $this->path, "CREATE TABLE `{$long}` (`id` int);\n" );

		$cursor = $this->import_all();
		$temp   = $cursor['tables'][ $long ]['temp'];

		$this->assertLessThanOrEqual( 64, strlen( $temp ) );
		$this->assertMatchesRegularExpression( '/^zlt_test01_h[0-9a-f]{16}$/', $temp );

		file_put_contents( $this->path, "CREATE TABLE `{$long}` (`id` int);\n" );
		$this->expectException( ImportException::class );
		Importer::step(
			Importer::start(
				$this->path,
				$this->target,
				array(
					'dest_prefix'   => 'a_very_long_prefix_',
					'source_prefix' => 'wp_',
					'temp_prefix'   => self::TEMP,
				)
			),
			$this->target,
			microtime( true ) + 60
		);
	}

	/**
	 * Discarding drops every temporary table, including the state table.
	 */
	public function test_discard(): void {
		$cursor = $this->import_all();

		$this->assertContains( Importer::state_table( self::TEMP ), array_keys( $this->target->tables ) );

		Importer::discard( $cursor, $this->target );

		$this->assertSame( array(), $this->target->tables_with_prefix( self::TEMP ) );
	}

	/**
	 * A crash before the cursor was saved leaves tables but no cursor; they
	 * can still be dropped by prefix, and nothing else is touched.
	 */
	public function test_discard_by_prefix(): void {
		$this->import_all();
		$this->target->tables['wp_options'] = array();

		$dropped = Importer::discard_prefix( self::TEMP, $this->target );

		$this->assertGreaterThan( 1, $dropped );
		$this->assertSame( array(), $this->target->tables_with_prefix( self::TEMP ) );
		$this->assertArrayHasKey( 'wp_options', $this->target->tables );
		$this->assertSame( 0, Importer::discard_prefix( self::TEMP, $this->target ), 'Nothing left the second time.' );

		$this->expectException( ImportException::class );
		Importer::discard_prefix( 'wp_', $this->target );
	}

	/**
	 * Steps after the state table is gone explain what happened.
	 */
	public function test_missing_state_table(): void {
		$cursor = $this->start();
		unset( $this->target->tables[ Importer::state_table( self::TEMP ) ] );

		$this->expectException( ImportException::class );
		$this->expectExceptionMessageMatches( '/temporary tables are gone/' );
		Importer::step( $cursor, $this->target, 0.0 );
	}

	/**
	 * The header gives the source prefix; temp prefixes are validated.
	 */
	public function test_header_and_prefix_validation(): void {
		$header = Importer::read_header( $this->path );

		$this->assertSame( 'wp_', $header['Table prefix'] );
		$this->assertSame( 'MySQL 8.0.36', $header['Source engine'] );

		$this->expectException( ImportException::class );
		Importer::start(
			$this->path,
			$this->target,
			array(
				'dest_prefix' => 'wp_',
				'temp_prefix' => 'wp_',
			)
		);
	}

	/**
	 * MySQL sessions drop modes that reject or reinterpret dump data.
	 */
	public function test_compatible_sql_mode(): void {
		$this->assertSame(
			'ONLY_FULL_GROUP_BY,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO',
			MySqlTarget::compatible_sql_mode( 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' )
		);
		$this->assertSame( 'NO_AUTO_VALUE_ON_ZERO', MySqlTarget::compatible_sql_mode( 'ANSI_QUOTES,NO_BACKSLASH_ESCAPES,TRADITIONAL' ) );
		$this->assertSame( 'NO_AUTO_VALUE_ON_ZERO', MySqlTarget::compatible_sql_mode( '' ) );
		$this->assertSame( 'NO_AUTO_VALUE_ON_ZERO', MySqlTarget::compatible_sql_mode( "x'; DROP TABLE t; --" ) );
	}

	/**
	 * Database errors become one short line, whatever the driver produced.
	 */
	public function test_clean_error(): void {
		$sqlite = '<div style="clear:both">&nbsp;</div><div class="queries"><p>MySQL query:</p><p>INSERT INTO `t` VALUES (1)</p>'
			. '<p>Queries made or created this session were:</p><ol><li>Executing: BEGIN IMMEDIATE | (no parameters)</li>'
			. '<li>Executing: ROLLBACK | (no parameters)</li></ol></div>SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id'
			. "\nBacktrace:\n#0 /path/class-wp-mysql-on-sqlite.php(12): foo()";

		$this->assertSame( 'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: t.id', WpdbTarget::clean_error( $sqlite ) );
		$this->assertSame( 'Failed to parse the MySQL query.', WpdbTarget::clean_error( '<p>MySQL query:</p><p>SELEC x</p><p>Queries made or created this session were:</p> Failed to parse the MySQL query. Backtrace: #0 x' ) );
		$this->assertSame( "Duplicate entry '1' for key 'PRIMARY'", WpdbTarget::clean_error( "Duplicate entry '1' for key 'PRIMARY'" ) );
		$this->assertSame( 'unknown error', WpdbTarget::clean_error( '' ) );
	}

	/**
	 * Starts an import into the fixed temporary prefix.
	 *
	 * @return array<string, mixed>
	 */
	private function start(): array {
		return Importer::start(
			$this->path,
			$this->target,
			array(
				'dest_prefix' => 'wpx_',
				'temp_prefix' => self::TEMP,
			)
		);
	}

	/**
	 * Runs a whole import in one step.
	 *
	 * @return array<string, mixed>
	 */
	private function import_all(): array {
		$cursor = $this->start();

		while ( ! $cursor['done'] ) {
			$cursor = Importer::step( $cursor, $this->target, microtime( true ) + 60 );
		}

		return $cursor;
	}
}
