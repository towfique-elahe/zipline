<?php
/**
 * Counts requests per window, to slow down guessing and runaway clients.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

/**
 * Fixed-window counters, one small file per bucket, updated under a lock.
 *
 * Files for the same reasons as ReplayCache: they survive the table swap of
 * an import, and need no database write per request.
 */
final class RateLimiter {

	/**
	 * Counter files older than this are deleted by sweep().
	 */
	public const STALE = 3600;

	/**
	 * Creates the limiter.
	 *
	 * @param string $dir Folder to keep counters in.
	 */
	public function __construct( private readonly string $dir ) {}

	/**
	 * Seconds until a bucket that has reached its limit opens again, or 0
	 * when it is open. Does not count anything.
	 *
	 * @param string $bucket Bucket name, such as "fail:203.0.113.7".
	 * @param int    $limit  Most hits per window.
	 * @param int    $window Window in seconds.
	 * @param int    $now    Current time.
	 */
	public function wait( string $bucket, int $limit, int $window, int $now ): int {
		$file = $this->file( $bucket );

		if ( ! is_file( $file ) ) {
			return 0;
		}

		$state = self::parse( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Private storage file.

		return self::remaining( $state, $limit, $window, $now );
	}

	/**
	 * Counts one hit.
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $limit  Most hits per window.
	 * @param int    $window Window in seconds.
	 * @param int    $now    Current time.
	 * @return int 0 when the hit is within the limit, otherwise seconds until
	 *             the window ends (the hit is still counted).
	 */
	public function hit( string $bucket, int $limit, int $window, int $now ): int {
		if ( ! is_dir( $this->dir ) && ! mkdir( $this->dir, 0755, true ) && ! is_dir( $this->dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private storage folder.
			return 0;
		}

		$handle = fopen( $this->file( $bucket ), 'c+' );

		if ( false === $handle ) {
			return 0;
		}

		flock( $handle, LOCK_EX );

		$state = self::parse( (string) stream_get_contents( $handle ) );

		if ( $now >= $state['start'] + $window ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}

		++$state['count'];

		ftruncate( $handle, 0 );
		rewind( $handle );
		fwrite( $handle, $state['start'] . ' ' . $state['count'] );
		fflush( $handle );
		flock( $handle, LOCK_UN );
		fclose( $handle );

		if ( 1 === random_int( 1, 100 ) ) {
			$this->sweep( $now );
		}

		return $state['count'] > $limit ? self::remaining( $state, $limit, $window, $now ) : 0;
	}

	/**
	 * Deletes counters untouched for STALE seconds.
	 *
	 * @param int $now Current time.
	 */
	public function sweep( int $now ): void {
		$files = is_dir( $this->dir ) ? glob( $this->dir . '/*.count' ) : false;

		foreach ( false === $files ? array() : $files as $file ) {
			$modified = filemtime( $file );

			if ( false !== $modified && $modified < $now - self::STALE ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Counter file of a bucket. Hashed, so an address or key id in the name
	 * never becomes part of a path.
	 *
	 * @param string $bucket Bucket name.
	 */
	private function file( string $bucket ): string {
		return $this->dir . '/' . hash( 'sha256', $bucket ) . '.count';
	}

	/**
	 * Reads "start count".
	 *
	 * @param string $text File contents.
	 * @return array{start: int, count: int}
	 */
	private static function parse( string $text ): array {
		$parts = explode( ' ', trim( $text ) );

		return array(
			'start' => (int) $parts[0],
			'count' => (int) ( $parts[1] ?? 0 ),
		);
	}

	/**
	 * Seconds left in a full window, or 0.
	 *
	 * @param array{start: int, count: int} $state  Counter.
	 * @param int                           $limit  Most hits per window.
	 * @param int                           $window Window in seconds.
	 * @param int                           $now    Current time.
	 */
	private static function remaining( array $state, int $limit, int $window, int $now ): int {
		$end = $state['start'] + $window;

		return $state['count'] >= $limit && $now < $end ? $end - $now : 0;
	}
}
