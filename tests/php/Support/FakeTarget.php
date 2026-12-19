<?php
/**
 * Test double for an import target with real transaction semantics.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Database\Engine;
use Zipline\Database\ImportException;
use Zipline\Database\Target\TargetInterface;

/**
 * Keeps tables in memory: statements inside a transaction only take effect on
 * commit, and are thrown away on rollback, like InnoDB or SQLite.
 */
final class FakeTarget implements TargetInterface {

	/**
	 * Committed tables: name => list of INSERT statements (or the state JSON for state tables).
	 *
	 * @var array<string, list<string>>
	 */
	public array $tables = array();

	/**
	 * Rows of state tables: table => id => data.
	 *
	 * @var array<string, array<int, string>>
	 */
	public array $state = array();

	/**
	 * Committed CREATE TABLE statements by table.
	 *
	 * @var array<string, string>
	 */
	public array $creates = array();

	/**
	 * Every statement executed, committed or not.
	 *
	 * @var list<string>
	 */
	public array $log = array();

	/**
	 * Substring of a statement that fails once.
	 *
	 * @var string
	 */
	public string $fail_once_on = '';

	/**
	 * Largest statement accepted.
	 *
	 * @var int
	 */
	public int $max_bytes = 16777216;

	/**
	 * Snapshot taken at BEGIN, restored on ROLLBACK.
	 *
	 * @var array{0: array<string, list<string>>, 1: array<string, string>, 2: array<string, array<int, string>>}|null
	 */
	private ?array $snapshot = null;

	/**
	 * Creates the double.
	 *
	 * @param Engine $engine Engine to report.
	 */
	public function __construct( private Engine $engine ) {}

	/**
	 * Engine to normalize for.
	 */
	public function engine(): Engine {
		return $this->engine;
	}

	/**
	 * No session to prepare.
	 *
	 * @param string $table_prefix Prefix.
	 */
	public function open( string $table_prefix ): void {
		unset( $table_prefix );
	}

	/**
	 * Applies a statement to the in-memory tables.
	 *
	 * @param string $sql Statement.
	 * @throws ImportException On a simulated failure or unknown table.
	 */
	public function execute( string $sql ): int {
		$this->log[] = $sql;

		if ( '' !== $this->fail_once_on && str_contains( $sql, $this->fail_once_on ) ) {
			$this->fail_once_on = '';
			throw new ImportException( 'Simulated failure' );
		}

		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`$/', $sql, $m ) ) {
			unset( $this->tables[ $m[1] ], $this->creates[ $m[1] ], $this->state[ $m[1] ] );
			return 0;
		}

		if ( 1 === preg_match( '/^CREATE TABLE `([^`]+)`/', $sql, $m ) ) {
			$this->tables[ $m[1] ]  = array();
			$this->creates[ $m[1] ] = $sql;
			return 0;
		}

		if ( 1 === preg_match( '/^DELETE FROM `([^`]+)` WHERE `id` = (\d+)$/', $sql, $m ) ) {
			unset( $this->state[ $m[1] ][ (int) $m[2] ] );
			return 1;
		}

		if ( 1 === preg_match( '/^INSERT INTO `([^`]+)` \(`id`, `data`\) VALUES \((\d+), (\'.*\')\)$/s', $sql, $m ) ) {
			if ( ! isset( $this->tables[ $m[1] ] ) ) {
				throw new ImportException( "No table {$m[1]}" );
			}
			$this->state[ $m[1] ][ (int) $m[2] ] = SqlLiteral::decode( $m[3] );
			return 1;
		}

		if ( 1 === preg_match( '/^INSERT INTO `([^`]+)`/', $sql, $m ) ) {
			if ( ! isset( $this->tables[ $m[1] ] ) ) {
				throw new ImportException( "No table {$m[1]}" );
			}
			$this->tables[ $m[1] ][] = $sql;
			return count( SqlInsert::parse( $sql )['rows'] );
		}

		throw new ImportException( 'FakeTarget cannot run: ' . substr( $sql, 0, 60 ) );
	}

	/**
	 * Reads the state JSON.
	 *
	 * @param string $sql Query.
	 * @throws ImportException For queries it does not understand.
	 */
	public function value( string $sql ): ?string {
		if ( 1 === preg_match( '/^SELECT `data` FROM `([^`]+)` WHERE `id` = (\d+)$/', $sql, $m ) ) {
			if ( ! isset( $this->tables[ $m[1] ] ) ) {
				throw new ImportException( "No table {$m[1]}" );
			}
			return $this->state[ $m[1] ][ (int) $m[2] ] ?? null;
		}

		throw new ImportException( 'FakeTarget cannot answer: ' . $sql );
	}

	/**
	 * Not supported by this double.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 * @throws ImportException Always.
	 */
	public function results( string $sql ): array {
		if ( '' !== $sql ) {
			throw new ImportException( 'FakeTarget cannot answer: ' . $sql );
		}

		return array();
	}

	/**
	 * Starts a transaction.
	 */
	public function begin(): void {
		$this->log[]    = 'START TRANSACTION';
		$this->snapshot = array( $this->tables, $this->creates, $this->state );
	}

	/**
	 * Commits.
	 */
	public function commit(): void {
		$this->log[]    = 'COMMIT';
		$this->snapshot = null;
	}

	/**
	 * Rolls back to the snapshot.
	 */
	public function rollback(): void {
		$this->log[] = 'ROLLBACK';

		if ( null !== $this->snapshot ) {
			[ $this->tables, $this->creates, $this->state ] = $this->snapshot;
			$this->snapshot                                 = null;
		}
	}

	/**
	 * Largest statement accepted.
	 */
	public function max_statement_bytes(): int {
		return $this->max_bytes;
	}

	/**
	 * Tables starting with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return list<string>
	 */
	public function tables_with_prefix( string $prefix ): array {
		return array_values( array_filter( array_keys( $this->tables ), static fn( string $t ): bool => str_starts_with( $t, $prefix ) ) );
	}

	/**
	 * All committed rows of a table, parsed.
	 *
	 * @param string $table Table name.
	 * @return list<list<string|null>>
	 */
	public function rows( string $table ): array {
		$rows = array();
		foreach ( $this->tables[ $table ] ?? array() as $insert ) {
			$rows = array_merge( $rows, SqlInsert::parse( $insert )['rows'] );
		}
		return $rows;
	}
}
