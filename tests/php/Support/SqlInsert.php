<?php
/**
 * Test helper: parses the INSERT statements Zipline writes back into rows.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

/**
 * Independent parser for `INSERT INTO t (cols) VALUES (...),(...)` with NULL,
 * bare numbers, 'quoted' strings and X'hex' literals.
 */
final class SqlInsert {

	/**
	 * Parses one INSERT statement.
	 *
	 * @param string $sql Statement without its semicolon.
	 * @return array{table: string, columns: list<string>, rows: list<list<string|null>>}
	 * @throws \InvalidArgumentException When the statement is not in Zipline's format.
	 */
	public static function parse( string $sql ): array {
		if ( 1 !== preg_match( '/^INSERT INTO `((?:[^`]|``)+)` \(([^)]*)\) VALUES\n/', $sql, $m ) ) {
			throw new \InvalidArgumentException( 'Not a Zipline INSERT: ' . substr( $sql, 0, 80 ) );
		}

		$columns = array_map( static fn( string $c ): string => str_replace( '``', '`', trim( $c, '`' ) ), explode( ',', $m[2] ) );
		$rows    = array();
		$i       = strlen( $m[0] );
		$length  = strlen( $sql );

		while ( $i < $length ) {
			if ( '(' !== $sql[ $i ] ) {
				throw new \InvalidArgumentException( "Expected ( at {$i}" );
			}
			++$i;
			$row = array();

			while ( true ) {
				[ $value, $i ] = self::literal( $sql, $i );
				$row[]         = $value;

				if ( ')' === $sql[ $i ] ) {
					++$i;
					break;
				}
				++$i; // Comma.
			}

			$rows[] = $row;

			if ( $i < $length ) {
				if ( ",\n" !== substr( $sql, $i, 2 ) ) {
					throw new \InvalidArgumentException( "Expected row separator at {$i}" );
				}
				$i += 2;
			}
		}

		return array(
			'table'   => str_replace( '``', '`', $m[1] ),
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/**
	 * Reads one literal starting at $i.
	 *
	 * @param string $sql SQL.
	 * @param int    $i   Position.
	 * @return array{0: string|null, 1: int} Value and position after it.
	 */
	private static function literal( string $sql, int $i ): array {
		if ( 'NULL' === substr( $sql, $i, 4 ) ) {
			return array( null, $i + 4 );
		}

		if ( "X'" === substr( $sql, $i, 2 ) ) {
			$end = (int) strpos( $sql, "'", $i + 2 );
			return array( (string) hex2bin( substr( $sql, $i + 2, $end - $i - 2 ) ), $end + 1 );
		}

		if ( "'" === $sql[ $i ] ) {
			$j = $i + 1;
			while ( true ) {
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
			return array( SqlLiteral::decode( substr( $sql, $i, $j - $i + 1 ) ), $j + 1 );
		}

		$length = strcspn( $sql, ',)', $i );
		return array( substr( $sql, $i, $length ), $i + $length );
	}
}
