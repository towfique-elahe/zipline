<?php
/**
 * Private storage folder for jobs, archives, uploads and logs.
 *
 * The folder lives at wp-content/zipline-<random>/ (or under uploads/ when
 * wp-content is not writable). The random suffix keeps it unguessable on
 * servers that ignore .htaccess, such as nginx; .htaccess and web.config deny
 * direct access where the server honours them.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

/**
 * Creates, locates and removes Zipline's storage folder.
 */
final class Storage {

	/**
	 * Option holding the folder location: array{ base: 'content'|'uploads', name: string }.
	 */
	public const OPTION = 'zipline_storage';

	/**
	 * Every storage folder name starts with this; removal refuses anything else.
	 */
	public const PREFIX = 'zipline-';

	/**
	 * Sub-folders created inside the storage root.
	 */
	public const SUBDIRS = array( 'jobs', 'archives', 'uploads', 'logs', 'backups', 'remote' );

	private const HTACCESS = <<<'HTACCESS'
# Zipline: block all direct web access to this folder.
<IfModule mod_authz_core.c>
	Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
	Order deny,allow
	Deny from all
</IfModule>
Options -Indexes

HTACCESS;

	private const WEB_CONFIG = <<<'WEBCONFIG'
<?xml version="1.0" encoding="UTF-8"?>
<!-- Zipline: block all direct web access to this folder. -->
<configuration>
	<system.webServer>
		<security>
			<authorization>
				<remove users="*" roles="" verbs="" />
				<add accessType="Deny" users="*" />
			</authorization>
		</security>
		<directoryBrowse enabled="false" />
	</system.webServer>
</configuration>

WEBCONFIG;

	private const INDEX_PHP = "<?php\n// Silence is golden.\n";

	/**
	 * Absolute path to the storage root, or to a file or folder inside it.
	 *
	 * @param string $relative Optional path inside the storage root, such as "jobs/abc.json".
	 */
	public static function path( string $relative = '' ): string {
		$root = self::root( self::location() );

		return '' === $relative ? $root : $root . '/' . ltrim( $relative, '/' );
	}

	/**
	 * Creates the storage folder, its sub-folders and protection files if missing.
	 *
	 * Safe to call often: it only writes what is missing.
	 *
	 * @return bool True when the folder is ready to use.
	 */
	public static function ensure(): bool {
		$location = self::location();
		$root     = self::root( $location );

		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			// wp-content may have become read-only; retry once under uploads/.
			if ( 'uploads' === $location['base'] ) {
				return false;
			}

			$location['base'] = 'uploads';
			$root             = self::root( $location );

			if ( ! wp_mkdir_p( $root ) ) {
				return false;
			}

			update_option( self::OPTION, $location, true );
		}

		$ready = self::write_if_missing( $root . '/.htaccess', self::HTACCESS )
			&& self::write_if_missing( $root . '/web.config', self::WEB_CONFIG )
			&& self::write_if_missing( $root . '/index.php', self::INDEX_PHP );

		foreach ( self::SUBDIRS as $subdir ) {
			$dir   = $root . '/' . $subdir;
			$ready = $ready
				&& ( is_dir( $dir ) || wp_mkdir_p( $dir ) )
				&& self::write_if_missing( $dir . '/index.php', self::INDEX_PHP );
		}

		return $ready;
	}

	/**
	 * Deletes the storage folder and everything in it. Used on uninstall.
	 *
	 * Refuses to delete anything that is not a direct child of wp-content or
	 * uploads named zipline-*, so a corrupted option can never point it elsewhere.
	 *
	 * @return bool True when the folder is gone (or never existed).
	 */
	public static function remove(): bool {
		$location = get_option( self::OPTION );

		if ( ! self::is_valid_location( $location ) ) {
			return true;
		}

		$root = self::root( $location );
		$real = realpath( $root );

		if ( false === $real ) {
			return true;
		}

		$base = realpath( self::base_dir( $location['base'] ) );

		if ( false === $base || dirname( $real ) !== $base || ! str_starts_with( basename( $real ), self::PREFIX ) ) {
			return false;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $real, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}

			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() );
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		return rmdir( $real );
	}

	/**
	 * Reads the stored location, creating and saving a new one on first use.
	 *
	 * @return array{base: string, name: string}
	 */
	private static function location(): array {
		$location = get_option( self::OPTION );

		if ( self::is_valid_location( $location ) ) {
			return $location;
		}

		$location = array(
			'base' => wp_is_writable( WP_CONTENT_DIR ) ? 'content' : 'uploads',
			'name' => self::PREFIX . strtolower( wp_generate_password( 12, false ) ),
		);

		update_option( self::OPTION, $location, true );

		return $location;
	}

	/**
	 * Whether an option value is a well-formed storage location.
	 *
	 * @param mixed $location Raw option value.
	 * @phpstan-assert-if-true array{base: string, name: string} $location
	 */
	private static function is_valid_location( mixed $location ): bool {
		return is_array( $location )
			&& isset( $location['base'], $location['name'] )
			&& in_array( $location['base'], array( 'content', 'uploads' ), true )
			&& is_string( $location['name'] )
			&& 1 === preg_match( '/^' . preg_quote( self::PREFIX, '/' ) . '[a-z0-9]{12}$/', $location['name'] );
	}

	/**
	 * Absolute path to the storage root for a location.
	 *
	 * @param array{base: string, name: string} $location Storage location.
	 */
	private static function root( array $location ): string {
		return self::base_dir( $location['base'] ) . '/' . $location['name'];
	}

	/**
	 * Absolute path of the folder the storage root lives in.
	 *
	 * @param string $base Either 'content' or 'uploads'.
	 */
	private static function base_dir( string $base ): string {
		if ( 'uploads' === $base ) {
			$uploads = wp_upload_dir( null, false );

			return untrailingslashit( $uploads['basedir'] );
		}

		return untrailingslashit( WP_CONTENT_DIR );
	}

	/**
	 * Writes a file only when it does not exist yet.
	 *
	 * @param string $file     Absolute file path.
	 * @param string $contents File contents.
	 */
	private static function write_if_missing( string $file, string $contents ): bool {
		if ( file_exists( $file ) ) {
			return true;
		}

		return false !== file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Runs before WP_Filesystem may be set up (activation), in Zipline's own folder.
	}
}
