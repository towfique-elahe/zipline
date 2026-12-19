<?php
/**
 * Test helper: decodes MySQL string literals the way the MySQL lexer does.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

/**
 * Independent decoder used to check RowEscaper's output.
 */
final class SqlLiteral {

	private const ESCAPES = array(
		'0' => "\0",
		'n' => "\n",
		'r' => "\r",
		't' => "\t",
		'b' => "\x08",
		'Z' => "\x1a",
	);

	/**
	 * Decodes a single-quoted MySQL string literal (with default sql_mode).
	 *
	 * @param string $literal Literal including its surrounding quotes.
	 * @throws \InvalidArgumentException When the literal is not single-quoted.
	 */
	public static function decode( string $literal ): string {
		if ( strlen( $literal ) < 2 || "'" !== $literal[0] || "'" !== $literal[ strlen( $literal ) - 1 ] ) {
			throw new \InvalidArgumentException( 'Not a single-quoted literal: ' . $literal );
		}

		$body   = substr( $literal, 1, -1 );
		$out    = '';
		$length = strlen( $body );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $body[ $i ];

			if ( '\\' === $char && $i + 1 < $length ) {
				$next = $body[ ++$i ];
				$out .= self::ESCAPES[ $next ] ?? $next;
				continue;
			}

			if ( "'" === $char && $i + 1 < $length && "'" === $body[ $i + 1 ] ) {
				$out .= "'";
				++$i;
				continue;
			}

			$out .= $char;
		}

		return $out;
	}
}
