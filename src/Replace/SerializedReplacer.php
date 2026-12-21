<?php
/**
 * Search-replace that keeps PHP serialized data valid without unserializing it.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Replace;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces strings inside plain text and inside PHP serialized values.
 *
 * Serialized strings carry their byte length (s:20:"…"), so a plain
 * replacement that changes the length corrupts the whole value and WordPress
 * silently drops it: widgets, theme settings and plugin options vanish. This
 * class walks the serialized grammar token by token, replaces inside every
 * string value and writes the new lengths.
 *
 * It never calls unserialize(): no plugin class is loaded or instantiated, no
 * __wakeup() runs, and objects of classes that do not exist on this server
 * come out byte for byte as they went in, apart from the replaced strings.
 *
 * - Strings inside strings (double-serialized values) are handled recursively.
 * - Array keys, class names, enum cases and the opaque payload of C:
 *   (Serializable) objects are left untouched.
 * - A value that looks serialized but does not parse is left unchanged and
 *   counted in $skipped, rather than risk corrupting it further.
 * - Plain text, including JSON, gets a single pass: longest match first,
 *   and replaced text is never searched again.
 * - A match counts only where the old value ends: not when it runs on into
 *   a longer host or name. https://shop.com is not replaced inside
 *   https://shop.com.au or https://shop.community, and /var/www/site is not
 *   replaced inside /var/www/site2.
 * - Values with white space around them, which WordPress trims before
 *   unserializing, are walked as serialized data too.
 */
final class SerializedReplacer {

	private const MAX_DEPTH = 512;

	/**
	 * Values that looked serialized but could not be parsed, and were left alone.
	 *
	 * @var int
	 */
	public int $skipped = 0;

	/**
	 * What may not follow a match: a letter, digit or underscore, or a dot or
	 * hyphen that leads on to one. Either would make it a longer host, port,
	 * folder or file name that only starts with the old value.
	 */
	private const CONTINUES = '(?![A-Za-z0-9_]|[.\-][A-Za-z0-9])';

	/**
	 * Every search string, longest first, in one pattern.
	 *
	 * @var string
	 */
	private string $pattern = '';

	/**
	 * Creates the replacer.
	 *
	 * @param array<string, string> $pairs Search => replace, as ReplacePairs::build() returns.
	 */
	public function __construct( private readonly array $pairs ) {
		$searches = array_map( 'strval', array_keys( $pairs ) );

		usort( $searches, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		if ( array() !== $searches ) {
			$this->pattern = '/(?:' . implode( '|', array_map( static fn( string $search ): string => preg_quote( $search, '/' ), $searches ) ) . ')' . self::CONTINUES . '/';
		}
	}

	/**
	 * Replaces in plain text (no serialized data), with the same rules.
	 *
	 * @param string $text Text.
	 */
	public function replace_text( string $text ): string {
		if ( '' === $this->pattern || ! $this->contains_search( $text ) ) {
			return $text;
		}

		$result = preg_replace_callback( $this->pattern, fn( array $found ): string => $this->pairs[ $found[0] ], $text );

		// Only on a PCRE failure (such as a backtrack limit): fall back to a plain single pass.
		return null === $result ? strtr( $text, $this->pairs ) : $result;
	}

	/**
	 * Replaces in a value, keeping serialized data valid.
	 *
	 * @param string $value Database value.
	 */
	public function replace( string $value ): string {
		if ( ! $this->contains_search( $value ) ) {
			return $value;
		}

		// WordPress trims a value before unserializing it (is_serialized()), so
		// white space around serialized data is kept as it is and not counted.
		$data = trim( $value );

		if ( ! self::looks_serialized( $data ) ) {
			return $this->replace_text( $value );
		}

		try {
			$position = 0;
			$result   = $this->walk( $data, $position, 0, true );
		} catch ( \UnexpectedValueException $e ) {
			$result = null;
		}

		// Unparseable, or trailing data after a complete value: leave it exactly as it is.
		if ( null === $result || strlen( $data ) !== $position ) {
			++$this->skipped;

			return $value;
		}

		$start = (int) strspn( $value, " \t\n\r\0\x0B" );

		return substr( $value, 0, $start ) . $result . substr( $value, $start + strlen( $data ) );
	}

	/**
	 * Whether a value is shaped like PHP serialized data (a cheap pre-check, not a parse).
	 *
	 * @param string $value Value.
	 */
	public static function looks_serialized( string $value ): bool {
		if ( 'N;' === $value ) {
			return true;
		}

		$last = substr( $value, -1 );

		return ( ';' === $last || '}' === $last )
			&& 1 === preg_match( '/^(?:[aOCE]:\d+:|s:\d+:"|[bid]:[-0-9.EINAF+]+;|[rR]:\d+;)/', $value );
	}

	/**
	 * Whether any search string occurs in the value.
	 *
	 * @param string $value Value.
	 */
	private function contains_search( string $value ): bool {
		foreach ( array_keys( $this->pairs ) as $search ) {
			if ( str_contains( $value, (string) $search ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reads one serialized value at $position and returns it rewritten.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position; advanced past the value.
	 * @param int    $depth    Nesting depth.
	 * @param bool   $replace  Whether strings in this position are replaced (false for array keys).
	 * @throws \UnexpectedValueException When the data does not follow the serialize() grammar.
	 */
	private function walk( string $data, int &$position, int $depth, bool $replace ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new \UnexpectedValueException( 'Nesting too deep.' );
		}

		$type = $data[ $position ] ?? '';

		switch ( $type ) {
			case 'N':
				return $this->expect( $data, $position, 'N;' );

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				return $this->scalar( $data, $position );

			case 's':
				$content = $this->length_prefixed( $data, $position, 's', '";' );
				$content = $replace ? $this->replace( $content ) : $content;

				return 's:' . strlen( $content ) . ':"' . $content . '";';

			case 'E':
				$case = $this->length_prefixed( $data, $position, 'E', '";' );

				return 'E:' . strlen( $case ) . ':"' . $case . '";';

			case 'a':
				$count   = $this->count( $data, $position, 'a' );
				$output  = 'a:' . $count . ':{';
				$output .= $this->members( $data, $position, $count, $depth );

				return $output . $this->expect( $data, $position, '}' );

			case 'O':
				$class   = $this->length_prefixed( $data, $position, 'O', '":' );
				$count   = $this->count_after_class( $data, $position );
				$output  = 'O:' . strlen( $class ) . ':"' . $class . '":' . $count . ':{';
				$output .= $this->members( $data, $position, $count, $depth );

				return $output . $this->expect( $data, $position, '}' );

			case 'C':
				$start = $position;
				$this->length_prefixed( $data, $position, 'C', '":' );
				$length    = $this->count_after_class( $data, $position, true );
				$position += $length;
				$this->expect( $data, $position, '}' );

				// The payload is the class's own format; keep it exactly.
				return substr( $data, $start, $position - $start );

			default:
				throw new \UnexpectedValueException( 'Unknown serialized type.' );
		}
	}

	/**
	 * Reads $count key/value pairs.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @param int    $count    Number of pairs.
	 * @param int    $depth    Nesting depth.
	 * @throws \UnexpectedValueException On malformed data.
	 */
	private function members( string $data, int &$position, int $count, int $depth ): string {
		$output = '';

		for ( $i = 0; $i < $count; $i++ ) {
			$output .= $this->walk( $data, $position, $depth + 1, false );
			$output .= $this->walk( $data, $position, $depth + 1, true );
		}

		return $output;
	}

	/**
	 * Reads "x:<value>;" for booleans, integers, floats and references.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @throws \UnexpectedValueException On malformed data.
	 */
	private function scalar( string $data, int &$position ): string {
		$end = strpos( $data, ';', $position );

		if ( false === $end || ':' !== ( $data[ $position + 1 ] ?? '' ) ) {
			throw new \UnexpectedValueException( 'Malformed scalar.' );
		}

		$token    = substr( $data, $position, $end - $position + 1 );
		$position = $end + 1;

		return $token;
	}

	/**
	 * Reads `<type>:<length>:"<bytes>` followed by $close, returning the bytes.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @param string $type     Type letter.
	 * @param string $close    Expected text after the bytes.
	 * @throws \UnexpectedValueException On malformed data or a length that does not fit.
	 */
	private function length_prefixed( string $data, int &$position, string $type, string $close ): string {
		if ( 1 !== preg_match( '/\G' . $type . ':(\d+):"/', $data, $matches, 0, $position ) ) {
			throw new \UnexpectedValueException( 'Malformed length prefix.' );
		}

		$length = (int) $matches[1];
		$start  = $position + strlen( $matches[0] );

		if ( $start + $length + strlen( $close ) > strlen( $data ) || substr( $data, $start + $length, strlen( $close ) ) !== $close ) {
			throw new \UnexpectedValueException( 'Length does not match the data.' );
		}

		$position = $start + $length + strlen( $close );

		return substr( $data, $start, $length );
	}

	/**
	 * Reads "a:<count>:{".
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @param string $type     Type letter.
	 * @throws \UnexpectedValueException On malformed data.
	 */
	private function count( string $data, int &$position, string $type ): int {
		if ( 1 !== preg_match( '/\G' . $type . ':(\d+):\{/', $data, $matches, 0, $position ) ) {
			throw new \UnexpectedValueException( 'Malformed count.' );
		}

		$position += strlen( $matches[0] );

		return (int) $matches[1];
	}

	/**
	 * Reads "<count>:{" after an object's class name.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @param bool   $bytes    Whether the number is a payload length (C:) rather than a member count.
	 * @throws \UnexpectedValueException On malformed data.
	 */
	private function count_after_class( string $data, int &$position, bool $bytes = false ): int {
		if ( 1 !== preg_match( '/\G(\d+):\{/', $data, $matches, 0, $position ) ) {
			throw new \UnexpectedValueException( $bytes ? 'Malformed payload length.' : 'Malformed member count.' );
		}

		$position += strlen( $matches[0] );

		return (int) $matches[1];
	}

	/**
	 * Consumes exact text.
	 *
	 * @param string $data     Serialized data.
	 * @param int    $position Read position.
	 * @param string $text     Expected text.
	 * @throws \UnexpectedValueException When the text is not there.
	 */
	private function expect( string $data, int &$position, string $text ): string {
		if ( substr( $data, $position, strlen( $text ) ) !== $text ) {
			throw new \UnexpectedValueException( 'Unexpected token.' );
		}

		$position += strlen( $text );

		return $text;
	}
}
