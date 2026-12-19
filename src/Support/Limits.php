<?php
/**
 * How long and how much memory a request may use for job work.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Time and memory budgets for one slice of work.
 *
 * Shared hosts commonly stop PHP after 30 seconds. A slice stops starting
 * new work after at most 20 seconds, or half of max_execution_time when that
 * is lower, counted from the start of the request. That leaves room for the
 * unit of work in progress and for saving the job.
 */
final class Limits {

	public const MAX_SLICE_SECONDS = 20.0;

	/**
	 * Share of memory_limit after which a slice stops early.
	 */
	public const MEMORY_SHARE = 0.7;

	/**
	 * When the current slice should stop starting new work.
	 *
	 * @param float|null  $started            Request start (default: REQUEST_TIME_FLOAT, or now).
	 * @param string|null $max_execution_time max_execution_time setting (default: from php.ini).
	 */
	public static function deadline( ?float $started = null, ?string $max_execution_time = null ): float {
		$started = $started ?? ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ) );
		$limit   = (int) ( $max_execution_time ?? ini_get( 'max_execution_time' ) );
		$budget  = $limit > 0 ? min( self::MAX_SLICE_SECONDS, $limit / 2 ) : self::MAX_SLICE_SECONDS;

		return $started + $budget;
	}

	/**
	 * Whether memory use is past MEMORY_SHARE of memory_limit.
	 *
	 * @param int|null    $usage Bytes in use (default: memory_get_usage()).
	 * @param string|null $limit memory_limit setting (default: from php.ini).
	 */
	public static function memory_exhausted( ?int $usage = null, ?string $limit = null ): bool {
		$bytes = self::to_bytes( $limit ?? (string) ini_get( 'memory_limit' ) );

		return $bytes > 0 && ( $usage ?? memory_get_usage() ) > $bytes * self::MEMORY_SHARE;
	}

	/**
	 * Converts a php.ini size such as "128M" to bytes; -1 or empty means unlimited (0).
	 *
	 * @param string $value php.ini size.
	 */
	public static function to_bytes( string $value ): int {
		$value = strtolower( trim( $value ) );

		if ( '' === $value || '-1' === $value ) {
			return 0;
		}

		$number = (int) $value;

		return match ( substr( $value, -1 ) ) {
			'g'     => $number * 1073741824,
			'm'     => $number * 1048576,
			'k'     => $number * 1024,
			default => $number,
		};
	}
}
