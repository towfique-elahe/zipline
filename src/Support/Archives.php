<?php
/**
 * Finds .zipline archives in Zipline's storage folder by name.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Jobs\Job;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Steps\Preflight;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Archives are always named, never addressed by path: the REST API takes a
 * file name and looks for it only in the storage folder's archives/ (exports
 * made here) and uploads/ (archives sent from another site), so a request can
 * never point an import at some other file on the server.
 */
final class Archives {

	/**
	 * A plain file name ending in .zipline, with no folders.
	 */
	public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.zipline\z/';

	/**
	 * Storage subfolders that hold archives, searched in this order.
	 */
	public const FOLDERS = array( 'archives', 'uploads' );

	/**
	 * Whether a name is a valid archive file name.
	 *
	 * @param string $name File name.
	 */
	public static function is_valid_name( string $name ): bool {
		return 1 === preg_match( self::NAME_PATTERN, $name ) && ! str_contains( $name, '..' );
	}

	/**
	 * Full path of an archive in the storage folder.
	 *
	 * @param string      $name File name.
	 * @param string|null $root Storage folder (default: Storage::path()).
	 * @return string|null Null when the name is invalid or no such archive exists.
	 */
	public static function find( string $name, ?string $root = null ): ?string {
		if ( ! self::is_valid_name( $name ) ) {
			return null;
		}

		$root = rtrim( $root ?? Storage::path(), '/' );

		foreach ( self::FOLDERS as $folder ) {
			$file = $root . '/' . $folder . '/' . $name;

			if ( is_file( $file ) && ! is_link( $file ) ) {
				return $file;
			}
		}

		return null;
	}

	/**
	 * The job in progress that is reading or writing an archive, if any.
	 *
	 * @param string        $path  Full path, as find() returns it.
	 * @param JobStore|null $store Jobs (default: the storage folder's).
	 */
	public static function in_use( string $path, ?JobStore $store = null ): ?Job {
		$active = ( $store ?? new JobStore() )->active();

		return null !== $active && in_array( $path, array( $active->option( 'archive' ), $active->state( Preflight::NAME )['archive'] ?? null ), true ) ? $active : null;
	}

	/**
	 * Deletes an archive, unless a job in progress is reading or writing it.
	 *
	 * @param string        $path  Full path, as find() returns it.
	 * @param JobStore|null $store Jobs (default: the storage folder's).
	 * @throws ArchiveInUseException When the active job uses it.
	 * @throws \RuntimeException When it cannot be deleted.
	 */
	public static function delete( string $path, ?JobStore $store = null ): void {
		$active = self::in_use( $path, $store );

		if ( null !== $active ) {
			throw new ArchiveInUseException( $active->id() );
		}

		if ( is_file( $path ) && ! unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Private storage folder.
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: archive file name. */
					__( 'Cannot delete %s.', 'zipline' ),
					basename( $path )
				)
			);
		}
	}

	/**
	 * Every archive in the storage folder, newest first. A name in both
	 * folders is listed once, as find() would resolve it.
	 *
	 * @param string|null $root Storage folder (default: Storage::path()).
	 * @return list<array{name: string, folder: string, path: string, size: int, modified: int}>
	 */
	public static function all( ?string $root = null ): array {
		$root     = rtrim( $root ?? Storage::path(), '/' );
		$archives = array();

		foreach ( self::FOLDERS as $folder ) {
			foreach ( (array) glob( $root . '/' . $folder . '/*.zipline' ) as $file ) {
				$file = (string) $file;
				$name = basename( $file );

				if ( isset( $archives[ $name ] ) || ! self::is_valid_name( $name ) || ! is_file( $file ) || is_link( $file ) ) {
					continue;
				}

				$archives[ $name ] = array(
					'name'     => $name,
					'folder'   => $folder,
					'path'     => $file,
					'size'     => (int) filesize( $file ),
					'modified' => (int) filemtime( $file ),
				);
			}
		}

		$archives = array_values( $archives );

		usort(
			$archives,
			static fn( array $a, array $b ): int => array( $b['modified'], $a['name'] ) <=> array( $a['modified'], $b['name'] )
		);

		return $archives;
	}

	/**
	 * Where a pull downloads the other site's archive: a new name in the
	 * uploads folder, such as uploads/pull-example.com-20261221-101500-3f9a1c.zipline
	 * (random at the end, like export names; see Preflight).
	 *
	 * @param string $address The other site's address (its home URL, or its API address).
	 */
	public static function pull_path( string $address ): string {
		$host = (string) wp_parse_url( $address, PHP_URL_HOST );

		return Storage::path( 'uploads/' . self::unique_name( 'pull-' . ( '' !== $host ? $host : 'site' ) . '-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.zipline' ) );
	}

	/**
	 * A safe file name for an archive someone uploads, not yet used in the
	 * storage folder: "My Site (2).zipline" becomes "My-Site-2.zipline", then
	 * "My-Site-2-2.zipline" if that is taken.
	 *
	 * @param string      $wanted Original file name.
	 * @param string|null $root   Storage folder (default: Storage::path()).
	 */
	public static function unique_name( string $wanted, ?string $root = null ): string {
		$base = (string) preg_replace( '/\.zipline$/i', '', basename( str_replace( '\\', '/', $wanted ) ) );
		$base = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $base ), '.-_' );
		$base = (string) preg_replace( '/\.{2,}/', '.', $base );
		$base = '' === $base ? 'upload' : substr( $base, 0, 180 );

		for ( $copy = 1; ; $copy++ ) {
			$name = $base . ( $copy > 1 ? '-' . $copy : '' ) . '.zipline';

			if ( null === self::find( $name, $root ) ) {
				return $name;
			}
		}
	}
}
