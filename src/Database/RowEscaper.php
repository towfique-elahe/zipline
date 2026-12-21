<?php
/**
 * Writes PHP values as portable MySQL-dialect SQL literals.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Turns rows into SQL text that both MySQL/MariaDB and WordPress's
 * MySQL-on-SQLite driver read back byte for byte.
 *
 * It does not depend on a database connection (unlike $wpdb->_real_escape()),
 * so the same dump comes out of every engine. Escaping matches
 * mysqli_real_escape_string() for utf8mb4: backslash, both quotes, NUL,
 * newline, carriage return and Ctrl-Z. Binary values become hex literals so
 * no byte sequence can be altered by a connection character set.
 */
final class RowEscaper {

	/**
	 * Column holds text (CHAR, VARCHAR, TEXT, ENUM, DATE…): always quoted.
	 */
	public const TEXT = 'text';

	/**
	 * Column holds a number (INT, DECIMAL, FLOAT…): written bare when the value is a plain number.
	 */
	public const NUMBER = 'number';

	/**
	 * Column holds bytes (BINARY, VARBINARY, BLOB, BIT…): written as a hex literal.
	 */
	public const BINARY = 'binary';

	private const ESCAPES = array(
		'\\'   => '\\\\',
		"\0"   => '\\0',
		"\n"   => '\\n',
		"\r"   => '\\r',
		"'"    => "\\'",
		'"'    => '\\"',
		"\x1a" => '\\Z',
	);

	/**
	 * One value as a SQL literal.
	 *
	 * @param mixed  $value Value from a database row; null becomes NULL.
	 * @param string $kind  One of TEXT, NUMBER or BINARY.
	 * @throws \InvalidArgumentException When the value cannot be written as SQL.
	 */
	public static function value( mixed $value, string $kind = self::TEXT ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( is_int( $value ) ) {
			return (string) $value;
		}

		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) ) {
				throw new \InvalidArgumentException( __( 'SQL has no literal for INF or NAN.', 'zipline' ) );
			}

			return var_export( $value, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Shortest exact float representation.
		}

		if ( ! is_string( $value ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: a PHP type name, such as array. */
					__( 'Cannot write a %s as SQL.', 'zipline' ),
					get_debug_type( $value )
				)
			);
		}

		if ( self::BINARY === $kind ) {
			return "X'" . bin2hex( $value ) . "'";
		}

		if ( self::NUMBER === $kind && self::is_plain_number( $value ) ) {
			return $value;
		}

		return "'" . strtr( $value, self::ESCAPES ) . "'";
	}

	/**
	 * A row of values as "(v1,v2,…)".
	 *
	 * @param array<int|string, mixed> $row   Values in column order.
	 * @param array<int, string>       $kinds Kind of each column, by position; missing ones default to TEXT.
	 */
	public static function row( array $row, array $kinds = array() ): string {
		$values = array();
		$index  = 0;

		foreach ( $row as $value ) {
			$values[] = self::value( $value, $kinds[ $index ] ?? self::TEXT );
			++$index;
		}

		return '(' . implode( ',', $values ) . ')';
	}

	/**
	 * A multi-row INSERT statement, ending in ";\n".
	 *
	 * @param string                               $table   Table name.
	 * @param array<int, string>                   $columns Column names.
	 * @param array<int, array<int|string, mixed>> $rows    Rows, each in column order.
	 * @param array<int, string>                   $kinds   Kind of each column, by position.
	 * @throws \InvalidArgumentException When there are no rows.
	 */
	public static function insert( string $table, array $columns, array $rows, array $kinds = array() ): string {
		if ( array() === $rows ) {
			throw new \InvalidArgumentException( __( 'An INSERT needs at least one row.', 'zipline' ) );
		}

		$values = array();
		foreach ( $rows as $row ) {
			$values[] = self::row( $row, $kinds );
		}

		return sprintf(
			"INSERT INTO %s (%s) VALUES\n%s;\n",
			self::identifier( $table ),
			implode( ',', array_map( array( self::class, 'identifier' ), $columns ) ),
			implode( ",\n", $values )
		);
	}

	/**
	 * A table or column name in backticks, with embedded backticks doubled.
	 *
	 * @param string $name Identifier.
	 */
	public static function identifier( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Maps a MySQL column type, as SHOW COLUMNS reports it, to a value kind.
	 *
	 * @param string $type Column type, such as "bigint(20) unsigned", "longtext" or "varbinary(255)".
	 */
	public static function kind_for_type( string $type ): string {
		$base = strtolower( (string) strtok( trim( $type ), '( ' ) );

		if ( in_array( $base, array( 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'dec', 'fixed', 'float', 'double', 'real' ), true ) ) {
			return self::NUMBER;
		}

		if ( in_array( $base, array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection' ), true ) ) {
			return self::BINARY;
		}

		return self::TEXT;
	}

	/**
	 * Whether a string is a number MySQL reads the same way unquoted.
	 *
	 * Leading zeros are kept quoted ("007" is not the number 7 in a text-like context).
	 *
	 * @param string $value Candidate.
	 */
	private static function is_plain_number( string $value ): bool {
		return 1 === preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][-+]?\d+)?$/D', $value );
	}
}
