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

	/**
	 * 53011567 → "53.0 MB"; 336069765 → "336 MB".
	 *
	 * @param int|float $bytes    Size in bytes.
	 * @param int       $decimals Decimals below 100 of a unit.
	 */
	public static function format( int|float $bytes, int $decimals = 1 ): string {
		$units = self::units();

		if ( ! is_finite( (float) $bytes ) || $bytes <= 0 ) {
			return self::join( '0', $units[0] );
		}

		$exponent = min( (int) floor( log10( (float) $bytes ) / 3 ), count( $units ) - 1 );
		$value    = $bytes / 1000 ** $exponent;
		$digits   = $value >= 100 || 0 === $exponent ? 0 : $decimals;

		// Rounding can carry into the next unit (999.96 KB → 1000.0 KB).
		if ( round( $value, $digits ) >= 1000 && $exponent < count( $units ) - 1 ) {
			++$exponent;
			$value  = $bytes / 1000 ** $exponent;
			$digits = $decimals;
		}

		return self::join( number_format_i18n( round( $value, $digits ), $digits ), $units[ $exponent ] );
	}

	/**
	 * Unit labels, smallest first. Same strings as the app's formatBytes().
	 *
	 * @return list<string>
	 */
	private static function units(): array {
		return array(
			_x( 'B', 'unit: bytes', 'zipline' ),
			_x( 'KB', 'unit: kilobytes', 'zipline' ),
			_x( 'MB', 'unit: megabytes', 'zipline' ),
			_x( 'GB', 'unit: gigabytes', 'zipline' ),
			_x( 'TB', 'unit: terabytes', 'zipline' ),
		);
	}

	/**
	 * "53.0" and "MB" → "53.0 MB".
	 *
	 * @param string $number Formatted number.
	 * @param string $unit   Unit label.
	 */
	private static function join( string $number, string $unit ): string {
		return sprintf(
			/* translators: 1: a file size number, 2: its unit, such as MB. */
			__( '%1$s %2$s', 'zipline' ),
			$number,
			$unit
		);
	}
}
