<?php
/**
 * Test double for $wpdb backed by an in-memory SQLite database.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

/**
 * Answers the metadata queries the exporter sends (SHOW FULL TABLES, SHOW
 * COLUMNS, SHOW KEYS, SHOW CREATE TABLE) from a fixture, and runs SELECTs on
 * PDO SQLite, returning every value as a string like mysqli does.
 */
final class FakeWpdb {

	/**
	 * Same as $wpdb->base_prefix.
	 *
	 * @var string
	 */
	public string $base_prefix = 'wp_';

	/**
	 * Same as $wpdb->prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';

	/**
	 * Error of the last query, or ''.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Every query received, for assertions.
	 *
	 * @var list<string>
	 */
	public array $queries = array();

	/**
	 * Query substring that should fail once, to simulate a database error.
	 *
	 * @var string
	 */
	public string $fail_once_on = '';

	/**
	 * Creates the double.
	 *
	 * @param \PDO                                                                                                               $pdo    SQLite connection holding the rows.
	 * @param array<string, array{type?: string, columns: list<array{0: string, 1: string, 2?: string}>, primary: list<string>}> $tables Metadata by table name.
	 */
	public function __construct( private \PDO $pdo, private array $tables ) {}

	/**
	 * Mimics wpdb::get_results().
	 *
	 * @param string $sql    Query.
	 * @param string $output ARRAY_A or ARRAY_N.
	 * @return list<array<int|string, string|null>>|null
	 */
	public function get_results( string $sql, string $output = ARRAY_A ): ?array {
		$this->queries[]  = $sql;
		$this->last_error = '';

		if ( '' !== $this->fail_once_on && str_contains( $sql, $this->fail_once_on ) ) {
			$this->fail_once_on = '';
			$this->last_error   = 'Simulated failure';
			return null;
		}

		if ( 'SHOW FULL TABLES' === $sql ) {
			$rows = array();
			foreach ( $this->tables as $name => $table ) {
				$rows[] = array( $name, $table['type'] ?? 'BASE TABLE' );
			}
			return $rows;
		}

		if ( 1 === preg_match( '/^SHOW COLUMNS FROM `([^`]+)`$/', $sql, $m ) ) {
			return array_map(
				static fn( array $c ): array => array(
					'Field' => $c[0],
					'Type'  => $c[1],
					'Extra' => $c[2] ?? '',
				),
				$this->tables[ $m[1] ]['columns']
			);
		}

		if ( 1 === preg_match( '/^SHOW KEYS FROM `([^`]+)` WHERE Key_name = \'PRIMARY\'$/', $sql, $m ) ) {
			$rows = array();
			foreach ( array_reverse( $this->tables[ $m[1] ]['primary'], true ) as $seq => $column ) {
				$rows[] = array(
					'Column_name'  => $column,
					'Seq_in_index' => (string) ( $seq + 1 ),
				);
			}
			return $rows;
		}

		$statement = $this->pdo->query( $sql );
		if ( false === $statement ) {
			$this->last_error = implode( ' ', $this->pdo->errorInfo() );
			return null;
		}

		$rows = array();
		foreach ( $statement->fetchAll( ARRAY_N === $output ? \PDO::FETCH_NUM : \PDO::FETCH_ASSOC ) as $row ) {
			$rows[] = array_map( static fn( mixed $v ): ?string => null === $v ? null : (string) $v, $row );
		}

		return $rows;
	}

	/**
	 * Mimics wpdb::get_row() for SHOW CREATE TABLE.
	 *
	 * @param string $sql    Query.
	 * @param string $output ARRAY_N.
	 * @return array<int, string>|null
	 */
	public function get_row( string $sql, string $output = ARRAY_N ): ?array {
		unset( $output );
		$this->queries[]  = $sql;
		$this->last_error = '';

		if ( 1 === preg_match( '/^SHOW CREATE TABLE `([^`]+)`$/', $sql, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			return array( $m[1], "CREATE TABLE `{$m[1]}` (\n  `id` int\n) ENGINE=InnoDB" );
		}

		$this->last_error = 'Unknown table';
		return null;
	}

	/**
	 * Mimics wpdb::flush().
	 */
	public function flush(): void {
		$this->last_error = '';
	}
}
