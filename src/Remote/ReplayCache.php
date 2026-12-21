<?php
/**
 * Remembers request nonces so a captured request cannot be sent again.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

/**
 * Nonces seen recently, one empty file each, in the storage folder.
 *
 * Files rather than options or transients, for two reasons: an import swaps
 * this site's tables in the middle of a push, and files survive that; and
 * creating a file with fopen( 'x' ) is atomic, so two copies of one request
 * arriving at the same moment cannot both get in.
 *
 * A nonce only has to be remembered while its signed timestamp is still
 * accepted, so nonces are kept in folders per window of WINDOW seconds of
 * timestamp, and a folder is deleted whole once no timestamp in it can be
 * accepted any more.
 */
final class ReplayCache {

	/**
	 * Seconds of timestamp per folder.
	 */
	public const WINDOW = 300;

	/**
	 * Creates the cache.
	 *
	 * @param string $dir     Folder to keep nonces in.
	 * @param int    $max_age Seconds a timestamp stays acceptable (Verifier::MAX_SKEW).
	 */
	public function __construct( private readonly string $dir, private readonly int $max_age ) {}

	/**
	 * Records a nonce.
	 *
	 * @param string $nonce     Nonce (already checked against Signer::NONCE_PATTERN).
	 * @param int    $timestamp The request's signed timestamp.
	 * @param int    $now       Current time.
	 * @return bool False when the nonce was seen before.
	 * @throws RemoteException When the cache cannot be written: without it, replays
	 *                         could not be stopped, so the request is refused.
	 */
	public function remember( string $nonce, int $timestamp, int $now ): bool {
		$this->sweep( $now );

		$slot = $this->dir . '/' . intdiv( max( 0, $timestamp ), self::WINDOW );

		if ( ! is_dir( $slot ) && ! mkdir( $slot, 0755, true ) && ! is_dir( $slot ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private storage folder.
			throw new RemoteException( 'zipline_remote_storage', __( 'This site cannot write to its Zipline storage folder.', 'zipline' ), 500 );
		}

		$file = $slot . '/' . $nonce;

		if ( file_exists( $file ) ) {
			return false;
		}

		// "x" fails if the file exists, so of two identical requests racing
		// past the check above, only one gets in.
		$handle = fopen( $file, 'x' );

		if ( false === $handle ) {
			return false;
		}

		fclose( $handle );

		return true;
	}

	/**
	 * Deletes folders of timestamps too old to be accepted.
	 *
	 * @param int $now Current time.
	 */
	public function sweep( int $now ): void {
		$slots = is_dir( $this->dir ) ? scandir( $this->dir ) : false;

		foreach ( false === $slots ? array() : $slots as $slot ) {
			if ( 1 !== preg_match( '/^\d+$/', $slot ) || ( (int) $slot + 1 ) * self::WINDOW + $this->max_age >= $now ) {
				continue;
			}

			$path  = $this->dir . '/' . $slot;
			$files = scandir( $path );

			foreach ( false === $files ? array() : $files as $file ) {
				if ( '.' !== $file && '..' !== $file ) {
					wp_delete_file( $path . '/' . $file );
				}
			}

			rmdir( $path );
		}
	}
}
