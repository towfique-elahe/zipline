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
 * unit of work in progress and for saving the job. Memory is checked after
 * every unit of work: a slice stops early past 70% of memory_limit.
 */
final class Limits {

	public const MAX_SLICE_SECONDS = 20.0;

	/**
	 * Share of memory_limit after which a slice stops early.
	 */
	public const MEMORY_SHARE = 0.7;

	/**
	 * Seconds PHP may run past a slice's deadline before it is stopped, when
	 * the host lets Zipline extend the time limit.
	 */
	public const GRACE_SECONDS = 60;

	/**
	 * When the current slice should stop starting new work.
	 *
	 * @param float|null  $started            Request start (default: REQUEST_TIME_FLOAT, or now).
	 * @param string|null $max_execution_time max_execution_time setting (default: from php.ini).
	 * @param float|null  $most               Fewer seconds than MAX_SLICE_SECONDS, if set (the slice_seconds setting).
	 */
	public static function deadline( ?float $started = null, ?string $max_execution_time = null, ?float $most = null ): float {
		$started = $started ?? ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ) );
		$limit   = (int) ( $max_execution_time ?? ini_get( 'max_execution_time' ) );
		$most    = min( self::MAX_SLICE_SECONDS, $most ?? self::MAX_SLICE_SECONDS );
		$budget  = $limit > 0 ? min( $most, $limit / 2 ) : $most;

		return $started + $budget;
	}

	/**
	 * Gives the unit of work in progress room to finish past the deadline.
	 *
	 * Call it after deadline(), which reads the original max_execution_time.
	 * set_time_limit() restarts PHP's clock (this never lowers the limit),
	 * so a slice that ends a little late (one slow query, one large file) is
	 * not killed halfway. Hosts that forbid it, and proxies with their own
	 * timeouts, still apply: the runner's crash recovery covers those.
	 *
	 * @return bool Whether PHP accepted the new limit.
	 */
	public static function extend_time_limit(): bool {
		$limit = (int) ini_get( 'max_execution_time' );

		if ( 0 === $limit || ! function_exists( 'set_time_limit' ) ) {
			return 0 === $limit;
		}

		return @set_time_limit( max( $limit, (int) self::MAX_SLICE_SECONDS + self::GRACE_SECONDS ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Some hosts forbid it; then the old limit stays.
	}

	/**
	 * Whether a loop may start another unit of work: the deadline has not
	 * passed and memory use is below MEMORY_SHARE of memory_limit.
	 *
	 * Loops check this after each unit, never before the first, so every
	 * slice makes progress even when memory is already high.
	 *
	 * @param float $deadline microtime(true) value after which no new unit starts.
	 * @phpstan-impure
	 */
	public static function within( float $deadline ): bool {
		return microtime( true ) < $deadline && ! self::memory_exhausted();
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
