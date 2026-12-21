<?php
/**
 * Checks that an INSERT from a dump only adds literal rows.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The importer runs a dump's INSERT statements against its temporary tables
 * with only the table name swapped. Everything after the name must then be
 * nothing but rows of literal values, or a crafted dump could read other
 * tables, other databases or server files into the site (INSERT … SELECT,
 * LOAD_FILE(), subqueries, `/*!` comments that MySQL runs):
 *
 *   [(`col`, …)] VALUES (literal, …), (literal, …) [;]
 *
 * A literal is a quoted string (with an optional character set introducer
 * such as _binary), a number, NULL, TRUE, FALSE, DEFAULT, or a hex or bit
 * literal: what Zipline's exporter (and mysqldump) write. The check walks
 * the statement once, jumping over string contents with strcspn(), so it
 * stays fast on statements of several megabytes.
 */
final class InsertValues {

	private const SPACE = " \t\r\n\f\v";

	/**
	 * Whether the rest of an INSERT, from $offset on, is only literal rows.
	 *
	 * @param string $sql    The INSERT statement.
	 * @param int    $offset Where the part after the table name starts.
	 */
	public static function only_literals( string $sql, int $offset ): bool {
		$length = strlen( $sql );
		$pos    = self::space( $sql, $offset );

		if ( '(' === ( $sql[ $pos ] ?? '' ) ) {
			$pos = self::column_list( $sql, $pos + 1 );

			if ( $pos < 0 ) {
				return false;
			}
		}

		if ( 1 !== preg_match( '/\GVALUES?(?![A-Za-z0-9_$])/i', $sql, $matches, 0, $pos ) ) {
			return false;
		}

		$pos += strlen( $matches[0] );

		while ( true ) {
			$pos = self::space( $sql, $pos );

			if ( '(' !== ( $sql[ $pos ] ?? '' ) ) {
				return false;
			}

			$pos = self::row( $sql, $pos + 1 );

			if ( $pos < 0 ) {
				return false;
			}

			$pos = self::space( $sql, $pos );

			if ( ',' !== ( $sql[ $pos ] ?? '' ) ) {
				break;
			}

			++$pos;
		}

		if ( ';' === ( $sql[ $pos ] ?? '' ) ) {
			$pos = self::space( $sql, $pos + 1 );
		}

		return $pos === $length;
	}

	/**
	 * Reads `(a, b, …)` from after the opening parenthesis.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Position after "(".
	 * @return int Position after ")", or -1.
	 */
	private static function column_list( string $sql, int $pos ): int {
		$pos = self::space( $sql, $pos );

		if ( ')' === ( $sql[ $pos ] ?? '' ) ) {
			return self::space( $sql, $pos + 1 );
		}

		while ( true ) {
			$pos = self::identifier( $sql, self::space( $sql, $pos ) );

			if ( $pos < 0 ) {
				return -1;
			}

			$pos  = self::space( $sql, $pos );
			$char = $sql[ $pos ] ?? '';

			if ( ')' === $char ) {
				return self::space( $sql, $pos + 1 );
			}

			if ( ',' !== $char ) {
				return -1;
			}

			++$pos;
		}
	}

	/**
	 * Reads one row of literals from after its opening parenthesis.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Position after "(".
	 * @return int Position after ")", or -1.
	 */
	private static function row( string $sql, int $pos ): int {
		$pos = self::space( $sql, $pos );

		if ( ')' === ( $sql[ $pos ] ?? '' ) ) {
			return $pos + 1;
		}

		while ( true ) {
			$pos = self::literal( $sql, self::space( $sql, $pos ) );

			if ( $pos < 0 ) {
				return -1;
			}

			$pos  = self::space( $sql, $pos );
			$char = $sql[ $pos ] ?? '';

			if ( ')' === $char ) {
				return $pos + 1;
			}

			if ( ',' !== $char ) {
				return -1;
			}

			++$pos;
		}
	}

	/**
	 * Reads one literal value.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Where it starts.
	 * @return int Position after it, or -1 when it is not a literal.
	 */
	private static function literal( string $sql, int $pos ): int {
		$char = $sql[ $pos ] ?? '';

		if ( "'" === $char || '"' === $char ) {
			return self::quoted( $sql, $pos );
		}

		$patterns = array(
			// A character set introducer before a string: _binary'…', _utf8mb4 '…'.
			'/\G_[A-Za-z0-9]+\s*(?=[\'"])/',
			'/\G(?:NULL|TRUE|FALSE|DEFAULT)(?![A-Za-z0-9_$])/i',
			'/\G[xX]\'[0-9A-Fa-f]*\'/',
			'/\G[bB]\'[01]*\'/',
			'/\G0x[0-9A-Fa-f]+(?![A-Za-z0-9_$])/',
			'/\G[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?(?![A-Za-z0-9_$.])/',
		);

		foreach ( $patterns as $index => $pattern ) {
			if ( 1 === preg_match( $pattern, $sql, $matches, 0, $pos ) ) {
				$pos += strlen( $matches[0] );

				return 0 === $index ? self::quoted( $sql, $pos ) : $pos;
			}
		}

		return -1;
	}

	/**
	 * Skips a quoted string: backslash escapes and doubled quotes inside.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Position of the opening quote.
	 * @return int Position after the closing quote, or -1 when it never closes.
	 */
	private static function quoted( string $sql, int $pos ): int {
		$quote  = $sql[ $pos ];
		$length = strlen( $sql );
		++$pos;

		while ( true ) {
			$pos += strcspn( $sql, $quote . '\\', $pos );

			if ( $pos >= $length ) {
				return -1;
			}

			if ( '\\' === $sql[ $pos ] ) {
				$pos += 2;
				continue;
			}

			// A doubled quote stands for one quote.
			$next = $sql[ $pos + 1 ] ?? '';

			if ( $next === $quote ) {
				$pos += 2;
				continue;
			}

			return $pos + 1;
		}
	}

	/**
	 * Reads a column name: `quoted` (with `` inside) or bare.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Where it starts.
	 * @return int Position after it, or -1.
	 */
	private static function identifier( string $sql, int $pos ): int {
		if ( '`' === ( $sql[ $pos ] ?? '' ) ) {
			$length = strlen( $sql );
			++$pos;

			while ( true ) {
				$pos += strcspn( $sql, '`', $pos );

				if ( $pos >= $length ) {
					return -1;
				}

				if ( '`' === ( $sql[ $pos + 1 ] ?? '' ) ) {
					$pos += 2;
					continue;
				}

				return $pos + 1;
			}
		}

		$bare = strspn( $sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$', $pos );

		return $bare > 0 ? $pos + $bare : -1;
	}

	/**
	 * Skips white space.
	 *
	 * @param string $sql Statement.
	 * @param int    $pos Position.
	 */
	private static function space( string $sql, int $pos ): int {
		return $pos + strspn( $sql, self::SPACE, $pos );
	}
}
