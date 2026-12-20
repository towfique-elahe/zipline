<?php
/**
 * Reads an HTTP Range header.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Single byte ranges (RFC 9110), so an interrupted multi-GB download can
 * carry on where it stopped: "bytes=500-", "bytes=500-999" and "bytes=-500"
 * (the last 500 bytes). Several ranges at once are answered with the whole
 * file, which the RFC allows.
 */
final class ByteRange {

	/**
	 * The range to send.
	 *
	 * @param string|null $header Range header, if any.
	 * @param int         $size   File size.
	 * @return array{0: int, 1: int}|null|false First and last byte; null for the
	 *                                          whole file; false when the range
	 *                                          cannot be satisfied (416).
	 */
	public static function parse( ?string $header, int $size ): array|null|false {
		$header = trim( (string) $header );

		if ( '' === $header || 1 !== preg_match( '/^bytes\s*=\s*(\d*)\s*-\s*(\d*)$/i', $header, $match ) ) {
			return null;
		}

		[ , $first, $last ] = $match;

		if ( '' === $first && '' === $last ) {
			return null;
		}

		if ( '' === $first ) {
			$length = (int) $last;

			return 0 === $length || 0 === $size ? false : array( max( 0, $size - $length ), $size - 1 );
		}

		$start = (int) $first;

		// "bytes=500-100" is not a valid range at all: send the whole file.
		if ( '' !== $last && (int) $last < $start ) {
			return null;
		}

		$end = '' === $last ? $size - 1 : min( (int) $last, $size - 1 );

		return $start >= $size ? false : array( $start, $end );
	}
}
