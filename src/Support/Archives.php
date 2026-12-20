<?php
/**
 * Finds .zipline archives in Zipline's storage folder by name.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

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
}
