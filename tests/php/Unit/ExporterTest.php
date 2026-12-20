<?php
/**
 * Resumable database export.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Database\ExportException;
use Zipline\Database\Exporter;
use Zipline\Database\SqlStatementReader;
use Zipline\Tests\Support\FakeWpdb;
use Zipline\Tests\Support\SqlInsert;

/**
 * Exporter, run against FakeWpdb (PDO SQLite with MySQL-style metadata).
 */
final class ExporterTest extends TestCase {

	/**
	 * In-memory database holding the source rows.
	 *
	 * @var \PDO
	 */
	private \PDO $pdo;

	/**
	 * $wpdb stand-in.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $wpdb;

	/**
	 * Export file.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Source engine recorded in the header.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * Builds a small site database with awkward data.
	 */
	protected function setUp(): void {
		$this->pdo = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT );
		$this->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER, term_order INTEGER, PRIMARY KEY (object_id, term_taxonomy_id))' );
		$this->pdo->exec( 'CREATE TABLE wp_nokey (label TEXT, data BLOB)' );
		$this->pdo->exec( 'CREATE TABLE wp_sessions (id INTEGER PRIMARY KEY, data TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_gen (id INTEGER PRIMARY KEY, price TEXT)' );
		$this->pdo->exec( 'CREATE TABLE other_table (id INTEGER PRIMARY KEY)' );
		$this->pdo->exec( 'CREATE TABLE zlt_wp_posts (id INTEGER PRIMARY KEY)' );

		$insert = $this->pdo->prepare( 'INSERT INTO wp_options VALUES (?, ?, ?)' );
		for ( $i = 1; $i <= 1234; $i++ ) {
			$value = match ( $i % 5 ) {
				0       => "it's \\ \"quoted\"; -- not a comment /* */ \0\n\r\x1a 🚀",
				1       => str_repeat( 'big', 20000 ),
				2       => 'a:1:{s:3:"url";s:19:"http://example.com/";}',
				3       => '',
				default => (string) $i,
			};
			$insert->execute( array( $i * 3, 7 === $i % 10 ? "_transient_{$i}" : "option_{$i}", $value ) );
		}
		$this->pdo->exec( "INSERT INTO wp_options VALUES (99999, 'null_value', NULL)" );

		$insert = $this->pdo->prepare( 'INSERT INTO wp_term_relationships VALUES (?, ?, ?)' );
		for ( $object = 1; $object <= 60; $object++ ) {
			foreach ( array( 1, 2, 5, 9, 12 ) as $term ) {
				$insert->execute( array( $object * 2, $term, $object % 3 ) );
			}
		}

		$insert = $this->pdo->prepare( 'INSERT INTO wp_nokey VALUES (?, ?)' );
		for ( $i = 0; $i < 250; $i++ ) {
			$insert->execute( array( "row {$i}", random_bytes( 32 ) ) );
		}

		$this->pdo->exec( "INSERT INTO wp_sessions VALUES (1, 'secret')" );
		$this->pdo->exec( "INSERT INTO wp_gen VALUES (1, '9.99')" );

		$this->wpdb = new FakeWpdb(
			$this->pdo,
			array(
				'other_table'           => self::table( array( array( 'id', 'int' ) ), array( 'id' ) ),
				'wp_gen'                => self::table( array( array( 'id', 'bigint(20)' ), array( 'price', 'decimal(10,2)' ), array( 'price_x2', 'decimal(10,2)', 'VIRTUAL GENERATED' ) ), array( 'id' ) ),
				'wp_nokey'              => self::table( array( array( 'label', 'varchar(50)' ), array( 'data', 'varbinary(64)' ) ), array() ),
				'wp_options'            => self::table( array( array( 'option_id', 'bigint(20) unsigned' ), array( 'option_name', 'varchar(191)' ), array( 'option_value', 'longtext' ) ), array( 'option_id' ) ),
				'wp_sessions'           => self::table( array( array( 'id', 'bigint(20)' ), array( 'data', 'longtext' ) ), array( 'id' ) ),
				'wp_some_view'          => array( 'type' => 'VIEW' ) + self::table( array(), array() ),
				'wp_term_relationships' => self::table( array( array( 'object_id', 'bigint(20) unsigned' ), array( 'term_taxonomy_id', 'bigint(20) unsigned' ), array( 'term_order', 'int(11)' ) ), array( 'object_id', 'term_taxonomy_id' ) ),
				'zlt_wp_posts'          => self::table( array( array( 'id', 'int' ) ), array( 'id' ) ),
			)
		);

		$GLOBALS['wpdb'] = $this->wpdb;
		$this->path      = (string) tempnam( sys_get_temp_dir(), 'zipline-export-' );
		$this->engine    = new Engine( Engine::SQLITE, '3.45.2', '3.2.0', 'studio' );
	}

	/**
	 * Removes the export file.
	 */
	protected function tearDown(): void {
		if ( is_file( $this->path ) ) {
			unlink( $this->path );
		}
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Every row of every exported table comes back exactly, and only the right tables are exported.
	 */
	public function test_exports_every_row_exactly(): void {
		$cursor = $this->export_all();
		$dump   = $this->parse_dump();

		$this->assertSame( array( 'wp_gen', 'wp_nokey', 'wp_options', 'wp_sessions', 'wp_term_relationships' ), array_keys( $dump['creates'] ) );
		$this->assertSame( array( 'wp_some_view is a view, not a table; Zipline 1.0 does not export views.' ), $cursor['warnings'] );

		foreach ( array( 'wp_options', 'wp_term_relationships', 'wp_nokey', 'wp_gen', 'wp_sessions' ) as $table ) {
			$expected = $this->source_rows( $table );
			$this->assertSame( $expected, $dump['rows'][ $table ] ?? array(), "Rows of {$table}" );
			$this->assertSame( count( $expected ), $cursor['rows'][ $table ] );
		}

		$this->assertSame( array( 'id', 'price' ), $dump['columns']['wp_gen'], 'Generated columns are not exported.' );
		$this->assertStringContainsString( '-- Zipline export complete: 5 tables, ', (string) file_get_contents( $this->path ) );
	}

	/**
	 * Tables with a primary key use keyset pagination; others use OFFSET.
	 */
	public function test_pagination_strategy(): void {
		$this->export_all();

		$options = array_values( array_filter( $this->wpdb->queries, static fn( string $q ): bool => str_contains( $q, 'FROM `wp_options`' ) && str_starts_with( $q, 'SELECT' ) ) );
		$this->assertGreaterThan( 2, count( $options ), 'Large rows force several adaptive batches.' );
		$this->assertStringNotContainsString( 'OFFSET', implode( "\n", $options ) );
		$this->assertMatchesRegularExpression( "/WHERE \\(`option_name` NOT IN \\('zipline_remote_key', 'zipline_connections', 'zipline_link_secret'\\)\\) AND \\(\\(`option_id` > \\d+\\)\\) ORDER BY `option_id` LIMIT \\d+$/", $options[1] );

		$terms = array_values( array_filter( $this->wpdb->queries, static fn( string $q ): bool => str_starts_with( $q, 'SELECT' ) && str_contains( $q, 'FROM `wp_term_relationships` WHERE' ) ) );
		$this->assertMatchesRegularExpression( '/\(\(`object_id` > \d+\) OR \(`object_id` = \d+ AND `term_taxonomy_id` > \d+\)\)/', $terms[0] ?? '' );

		$nokey = array_values( array_filter( $this->wpdb->queries, static fn( string $q ): bool => str_starts_with( $q, 'SELECT' ) && str_contains( $q, 'FROM `wp_nokey`' ) ) );
		$this->assertStringContainsString( 'OFFSET 0', $nokey[0] );
	}

	/**
	 * Big rows are split into INSERTs of about 1 MB.
	 */
	public function test_statements_stay_near_one_megabyte(): void {
		$this->export_all();
		$dump = $this->parse_dump();

		$this->assertGreaterThan( 5, $dump['inserts']['wp_options'] );
		$this->assertLessThan( 1048576 + 70000, $dump['largest'] );
	}

	/**
	 * Running one unit per step, with crashes in between, gives the same file as one long step.
	 */
	public function test_resumed_and_interrupted_export_matches_single_run(): void {
		$this->export_all();
		$expected = $this->without_header( (string) file_get_contents( $this->path ) );

		$cursor = Exporter::start( $this->path, $this->engine );
		$steps  = 0;

		while ( ! $cursor['done'] ) {
			$cursor = Exporter::step( $cursor, 0.0 );
			++$steps;

			if ( 0 === $steps % 4 ) {
				// A later step died after writing part of a batch: garbage past the committed size.
				file_put_contents( $this->path, "INSERT INTO `half` VALUES ('trunc", FILE_APPEND );
			}
		}

		$this->assertGreaterThan( 10, $steps );
		$this->assertSame( $expected, $this->without_header( (string) file_get_contents( $this->path ) ) );
	}

	/**
	 * A slower pace (after a crash) reads fewer rows per query and exports the same rows.
	 */
	public function test_pace_shrinks_batches(): void {
		$this->export_all();
		$expected = $this->parse_dump()['rows'];

		$seen    = count( $this->wpdb->queries );
		$cursor  = Exporter::step( Exporter::start( $this->path, $this->engine ), microtime( true ) + 60, 0.25 );
		$options = array_values( array_filter( array_slice( $this->wpdb->queries, $seen ), static fn( string $q ): bool => str_contains( $q, 'FROM `wp_options`' ) && str_starts_with( $q, 'SELECT' ) ) );

		$this->assertTrue( $cursor['done'] );
		$this->assertStringEndsWith( 'LIMIT 25', $options[0], 'A quarter of the first batch of 100.' );
		$this->assertSame( $expected, $this->parse_dump()['rows'] );
	}

	/**
	 * A failed query raises an error; retrying the same cursor completes the export unchanged.
	 */
	public function test_retry_after_database_error(): void {
		$this->export_all();
		$expected = $this->without_header( (string) file_get_contents( $this->path ) );

		$cursor                   = Exporter::start( $this->path, $this->engine );
		$this->wpdb->fail_once_on = ') AND ((`option_id` >';
		$failures                 = 0;

		while ( ! $cursor['done'] ) {
			try {
				$cursor = Exporter::step( $cursor, 0.0 );
			} catch ( ExportException $e ) {
				++$failures;
				$this->assertStringContainsString( 'Reading rows of wp_options failed', $e->getMessage() );
			}
		}

		$this->assertSame( 1, $failures );
		$this->assertSame( $expected, $this->without_header( (string) file_get_contents( $this->path ) ) );
	}

	/**
	 * Include, exclude, structure-only and row conditions are honoured, and
	 * options holding secrets are never exported.
	 */
	public function test_options(): void {
		foreach ( array( 'zipline_remote_key', 'zipline_connections', 'zipline_link_secret', 'zipline_settings' ) as $i => $name ) {
			$this->pdo->exec( 'INSERT INTO wp_options VALUES (' . ( 200000 + $i ) . ", '{$name}', 'secret')" );
		}

		$this->export_all(
			array(
				'include'        => array( 'other_table' ),
				'exclude'        => array( 'wp_nokey' ),
				'structure_only' => array( 'wp_sessions' ),
				'where'          => array( 'wp_options' => "option_name NOT LIKE '\\_transient\\_%' ESCAPE '\\'" ),
			)
		);
		$dump = $this->parse_dump();

		$this->assertSame( array( 'other_table', 'wp_gen', 'wp_options', 'wp_sessions', 'wp_term_relationships' ), array_keys( $dump['creates'] ) );
		$this->assertArrayNotHasKey( 'wp_sessions', $dump['rows'] );

		$names = array_column( $dump['rows']['wp_options'], 1 );
		$this->assertCount( 1235 - 123 + 1, $names );
		$this->assertSame( array(), preg_grep( '/^_transient_/', array_map( 'strval', $names ) ) );
		$this->assertSame( array( 'zipline_settings' ), array_values( (array) preg_grep( '/^zipline_/', array_map( 'strval', $names ) ) ) );
	}

	/**
	 * Runs a whole export in one step.
	 *
	 * @param array{include?: list<string>, exclude?: list<string>, structure_only?: list<string>, where?: array<string, string>} $options Export options.
	 * @return array<string, mixed>
	 */
	private function export_all( array $options = array() ): array {
		$cursor = Exporter::start( $this->path, $this->engine, $options );

		return Exporter::step( $cursor, microtime( true ) + 60 );
	}

	/**
	 * Parses the dump: CREATE statements, rows and statement sizes per table.
	 *
	 * @return array{creates: array<string, string>, columns: array<string, list<string>>, rows: array<string, list<list<string|null>>>, inserts: array<string, int>, largest: int}
	 */
	private function parse_dump(): array {
		$reader = new SqlStatementReader( $this->path, 0, 7919 );
		$dump   = array(
			'creates' => array(),
			'columns' => array(),
			'rows'    => array(),
			'inserts' => array(),
			'largest' => 0,
		);

		for ( $statement = $reader->next(); null !== $statement; $statement = $reader->next() ) {
			if ( str_starts_with( $statement, 'CREATE TABLE' ) ) {
				preg_match( '/^CREATE TABLE `([^`]+)`/', $statement, $m );
				$dump['creates'][ $m[1] ] = $statement;
				continue;
			}

			$insert                    = SqlInsert::parse( $statement );
			$table                     = $insert['table'];
			$dump['columns'][ $table ] = $insert['columns'];
			$dump['rows'][ $table ]    = array_merge( $dump['rows'][ $table ] ?? array(), $insert['rows'] );
			$dump['inserts'][ $table ] = ( $dump['inserts'][ $table ] ?? 0 ) + 1;
			$dump['largest']           = max( $dump['largest'], strlen( $statement ) );
		}

		return $dump;
	}

	/**
	 * Rows of a source table in primary key (or insertion) order, as strings.
	 *
	 * @param string $table Table name.
	 * @return list<list<string|null>>
	 */
	private function source_rows( string $table ): array {
		$columns = 'wp_gen' === $table ? 'id, price' : '*';
		$order   = array(
			'wp_options'            => ' ORDER BY option_id',
			'wp_term_relationships' => ' ORDER BY object_id, term_taxonomy_id',
			'wp_gen'                => ' ORDER BY id',
			'wp_sessions'           => ' ORDER BY id',
		)[ $table ] ?? '';

		$rows = array();
		foreach ( (array) $this->pdo->query( "SELECT {$columns} FROM {$table}{$order}" )->fetchAll( \PDO::FETCH_NUM ) as $row ) {
			$rows[] = array_map( static fn( mixed $v ): ?string => null === $v ? null : (string) $v, (array) $row );
		}

		return $rows;
	}

	/**
	 * Dump text without the header, whose timestamp differs between runs.
	 *
	 * @param string $dump Dump text.
	 */
	private function without_header( string $dump ): string {
		return (string) preg_replace( '/^-- Created: .*$/m', '', $dump );
	}

	/**
	 * Fixture metadata for one table.
	 *
	 * @param list<array{0: string, 1: string, 2?: string}> $columns Columns as [name, type, extra].
	 * @param string[]                                      $primary Primary key columns.
	 * @return array{columns: list<array{0: string, 1: string, 2?: string}>, primary: list<string>}
	 */
	private static function table( array $columns, array $primary ): array {
		return array(
			'columns' => $columns,
			'primary' => $primary,
		);
	}
}
