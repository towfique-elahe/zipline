<?php
/**
 * Makes sure only one request works on jobs at a time.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

/**
 * An exclusive, non-blocking file lock (flock).
 *
 * The operating system releases the lock when the process ends, even if PHP
 * is killed by a timeout, so a crashed request can never leave it stuck.
 */
final class Lock {

	/**
	 * Open lock file while held.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Creates the lock.
	 *
	 * @param string $file Lock file path.
	 */
	public function __construct( private readonly string $file ) {}

	/**
	 * Releases the lock if still held.
	 */
	public function __destruct() {
		$this->release();
	}

	/**
	 * Takes the lock without waiting.
	 *
	 * @return bool False when another request holds it.
	 */
	public function acquire(): bool {
		if ( null !== $this->handle ) {
			return true;
		}

		$handle = fopen( $this->file, 'c' );

		if ( false === $handle ) {
			return false;
		}

		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			return false;
		}

		$this->handle = $handle;

		return true;
	}

	/**
	 * Releases the lock.
	 */
	public function release(): void {
		if ( null !== $this->handle ) {
			flock( $this->handle, LOCK_UN );
			fclose( $this->handle );
			$this->handle = null;
		}
	}
}
