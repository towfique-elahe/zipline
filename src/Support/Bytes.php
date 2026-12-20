<?php
/**
 * Numbers for people: file sizes.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Sizes in decimal units (1 MB = 1,000,000 bytes), as file managers and
 * hosts show them, and exactly as the admin app's formatBytes() does, so a
 * size reads the same in the log, the CLI and the screen.
 */
final class Bytes {

	private const UNITS = array( 'B', 'KB', 'MB', 'GB', 'TB' );

	/**
	 * 53011567 → "53.0 MB"; 336069765 → "336 MB".
	 *
	 * @param int|float $bytes    Size in bytes.
	 * @param int       $decimals Decimals below 100 of a unit.
	 */
	public static function format( int|float $bytes, int $decimals = 1 ): string {
		if ( ! is_finite( (float) $bytes ) || $bytes <= 0 ) {
			return '0 B';
		}

		$exponent = min( (int) floor( log10( (float) $bytes ) / 3 ), count( self::UNITS ) - 1 );
		$value    = $bytes / 1000 ** $exponent;
		$digits   = $value >= 100 || 0 === $exponent ? 0 : $decimals;

		// Rounding can carry into the next unit (999.96 KB → 1000.0 KB).
		if ( round( $value, $digits ) >= 1000 && $exponent < count( self::UNITS ) - 1 ) {
			++$exponent;
			$value  = $bytes / 1000 ** $exponent;
			$digits = $decimals;
		}

		return number_format( $value, $digits, '.', '' ) . ' ' . self::UNITS[ $exponent ];
	}
}
