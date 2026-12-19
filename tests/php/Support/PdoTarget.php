<?php
/**
 * Test double: an import target running real SQL on PDO SQLite.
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
 * Runs Zipline's MySQL-dialect statements on SQLite after converting string
 * literals (MySQL backslash escapes become SQLite's doubled quotes), and
 * answers SHOW COLUMNS / SHOW KEYS from PRAGMA table_info.
 */
final class PdoTarget implements TargetInterface {

	/**
	 * Every statement received, in order.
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
	 * Creates the double.
	 *
	 * @param \PDO        $pdo    SQLite connection.
	 * @param Engine|null $engine Engine to report; MySQL 8.0.36 by default.
	 */
	public function __construct( public readonly \PDO $pdo, private ?Engine $engine = null ) {
		$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	}

	/**
	 * Engine to report (decides MySQL vs SQLite code paths).
	 */
	public function engine(): Engine {
		return $this->engine ?? new Engine( Engine::MYSQL, '8.0.36' );
	}

	/**
	 * Nothing to prepare.
	 *
	 * @param string $table_prefix Prefix.
	 */
	public function open( string $table_prefix ): void {
		unset( $table_prefix );
	}

	/**
	 * Runs a statement.
	 *
	 * @param string $sql Statement.
	 * @throws ImportException On failure.
	 */
	public function execute( string $sql ): int {
		$this->log[] = $sql;

		if ( '' !== $this->fail_once_on && str_contains( $sql, $this->fail_once_on ) ) {
			$this->fail_once_on = '';
			throw new ImportException( 'Simulated failure' );
		}

		try {
			if ( str_starts_with( $sql, 'RENAME TABLE ' ) ) {
				return $this->rename( substr( $sql, 13 ) );
			}

			return (int) $this->pdo->exec( self::to_sqlite( $sql ) );
		} catch ( \PDOException $e ) {
			throw new ImportException( $e->getMessage() );
		}
	}

	/**
	 * First column of the first row.
	 *
	 * @param string $sql Query.
	 * @throws ImportException On failure.
	 */
	public function value( string $sql ): ?string {
		$rows = $this->results( $sql );

		if ( array() === $rows ) {
			return null;
		}

		$first = reset( $rows[0] );

		return false === $first ? null : $first;
	}

	/**
	 * All rows, keyed by column, as strings.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 * @throws ImportException On failure.
	 */
	public function results( string $sql ): array {
		$this->log[] = $sql;

		try {
			if ( 1 === preg_match( '/^SHOW COLUMNS FROM `([^`]+)`$/', $sql, $m ) ) {
				return array_map(
					static fn( array $c ): array => array(
						'Field' => (string) $c['name'],
						'Type'  => (string) $c['type'],
						'Extra' => '',
					),
					$this->pragma( $m[1] )
				);
			}

			if ( 1 === preg_match( '/^SHOW KEYS FROM `([^`]+)` WHERE Key_name = \'PRIMARY\'$/', $sql, $m ) ) {
				$keys = array();
				foreach ( $this->pragma( $m[1] ) as $c ) {
					if ( (int) $c['pk'] > 0 ) {
						$keys[] = array(
							'Column_name'  => (string) $c['name'],
							'Seq_in_index' => (string) $c['pk'],
						);
					}
				}
				return $keys;
			}

			if ( 1 === preg_match( '/^SHOW CREATE TABLE `([^`]+)`$/', $sql, $m ) ) {
				$create = $this->pdo->query( 'SELECT sql FROM sqlite_master WHERE type = \'table\' AND name = ' . $this->pdo->quote( $m[1] ) );
				$create = $create ? $create->fetchColumn() : false;
				if ( false === $create ) {
					throw new ImportException( "No table {$m[1]}" );
				}
				return array(
					array(
						'Table'        => $m[1],
						'Create Table' => (string) $create,
					),
				);
			}

			$statement = $this->pdo->query( self::to_sqlite( $sql ) );
			$rows      = array();
			foreach ( $statement ? $statement->fetchAll( \PDO::FETCH_ASSOC ) : array() as $row ) {
				$rows[] = array_map( static fn( mixed $v ): ?string => null === $v ? null : (string) $v, $row );
			}
			return $rows;
		} catch ( \PDOException $e ) {
			throw new ImportException( $e->getMessage() );
		}
	}

	/**
	 * Starts a transaction.
	 */
	public function begin(): void {
		$this->log[] = 'START TRANSACTION';
		$this->pdo->beginTransaction();
	}

	/**
	 * Commits.
	 */
	public function commit(): void {
		$this->log[] = 'COMMIT';
		$this->pdo->commit();
	}

	/**
	 * Rolls back.
	 */
	public function rollback(): void {
		$this->log[] = 'ROLLBACK';
		if ( $this->pdo->inTransaction() ) {
			$this->pdo->rollBack();
		}
	}

	/**
	 * No limit.
	 */
	public function max_statement_bytes(): int {
		return PHP_INT_MAX;
	}

	/**
	 * Tables starting with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return list<string>
	 */
	public function tables_with_prefix( string $prefix ): array {
		$names = $this->pdo->query( "SELECT name FROM sqlite_master WHERE type = 'table'" );
		$names = $names ? $names->fetchAll( \PDO::FETCH_COLUMN ) : array();

		return array_values( array_filter( array_map( 'strval', $names ), static fn( string $t ): bool => str_starts_with( $t, $prefix ) ) );
	}

	/**
	 * Converts MySQL string literals to SQLite ones and drops MySQL-only table options.
	 *
	 * @param string $sql MySQL-dialect SQL.
	 */
	public static function to_sqlite( string $sql ): string {
		$out    = '';
		$length = strlen( $sql );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '`' === $char ) {
				$end  = strpos( $sql, '`', $i + 1 );
				$end  = false === $end ? $length - 1 : $end;
				$out .= substr( $sql, $i, $end - $i + 1 );
				$i    = $end;
				continue;
			}

			if ( "'" !== $char ) {
				$out .= $char;
				continue;
			}

			$j = $i + 1;
			while ( $j < $length ) {
				if ( '\\' === $sql[ $j ] ) {
					$j += 2;
					continue;
				}
				if ( "'" === $sql[ $j ] ) {
					if ( "'" === ( $sql[ $j + 1 ] ?? '' ) ) {
						$j += 2;
						continue;
					}
					break;
				}
				++$j;
			}

			$out .= "'" . str_replace( "'", "''", SqlLiteral::decode( substr( $sql, $i, $j - $i + 1 ) ) ) . "'";
			$i    = $j;
		}

		return (string) preg_replace( '/\)\s*ENGINE=InnoDB.*$/s', ')', $out );
	}

	/**
	 * Emulates MySQL's atomic multi-table RENAME with ALTER TABLE in one transaction.
	 *
	 * @param string $pairs "`a` TO `b`, `c` TO `d`".
	 * @throws ImportException When a rename fails.
	 */
	private function rename( string $pairs ): int {
		preg_match_all( '/`([^`]+)` TO `([^`]+)`/', $pairs, $matches, PREG_SET_ORDER );
		$own = ! $this->pdo->inTransaction();

		if ( $own ) {
			$this->pdo->beginTransaction();
		}

		try {
			foreach ( $matches as $match ) {
				$this->pdo->exec( 'ALTER TABLE "' . $match[1] . '" RENAME TO "' . $match[2] . '"' );
			}
			if ( $own ) {
				$this->pdo->commit();
			}
		} catch ( \PDOException $e ) {
			if ( $own ) {
				$this->pdo->rollBack();
			}
			throw new ImportException( $e->getMessage() );
		}

		return 0;
	}

	/**
	 * PRAGMA table_info rows.
	 *
	 * @param string $table Table name.
	 * @return list<array<string, mixed>>
	 */
	private function pragma( string $table ): array {
		$statement = $this->pdo->query( 'PRAGMA table_info(' . $this->pdo->quote( $table ) . ')' );

		return $statement ? array_values( $statement->fetchAll( \PDO::FETCH_ASSOC ) ) : array();
	}
}
