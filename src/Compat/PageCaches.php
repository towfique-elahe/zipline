<?php
/**
 * Page and asset caches after a move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Caching plugins keep finished pages and minified CSS and JS on disk, and a
 * host's advanced-cache.php drop-in (which stays with the server, see
 * Filesystem\Environment) serves them before WordPress even loads. After an
 * import they are pages of the old site, so they are emptied:
 *
 * - each known plugin's purge function or action, when the new site runs it
 *   (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache, WP Fastest
 *   Cache, SiteGround, Cache Enabler, Breeze, Autoptimize, Hummingbird,
 *   WP-Optimize, Nginx Helper, WP Engine);
 * - and, whether or not it runs it, the known cache folders in wp-content,
 *   since the drop-in may belong to a plugin the new site does not have.
 *
 * Only the listed folders are emptied, never wp-content/cache as a whole,
 * and symbolic links are never followed.
 */
final class PageCaches implements PostProcessor {

	/**
	 * Cache folders, relative to wp-content, by plugin.
	 */
	public const FOLDERS = array(
		'WP Rocket'         => array( 'cache/wp-rocket', 'cache/min', 'cache/busting', 'cache/critical-css', 'cache/used-css' ),
		'W3 Total Cache'    => array( 'cache/page_enhanced', 'cache/minify', 'cache/object', 'cache/db' ),
		'WP Super Cache'    => array( 'cache/supercache', 'cache/blogs' ),
		'WP Fastest Cache'  => array( 'cache/all', 'cache/wpfc-minified', 'cache/wpfc-mobile-cache' ),
		'Cache Enabler'     => array( 'cache/cache-enabler' ),
		'Breeze'            => array( 'cache/breeze', 'cache/breeze-minification' ),
		'Autoptimize'       => array( 'cache/autoptimize' ),
		'Hummingbird'       => array( 'wphb-cache', 'cache/wphb-cache' ),
		'WP-Optimize'       => array( 'cache/wpo-cache', 'cache/wpo-minify' ),
		'Comet Cache'       => array( 'cache/comet-cache' ),
		'Swift Performance' => array( 'cache/swift-performance' ),
		'FlyingPress'       => array( 'cache/flying-press' ),
		'LiteSpeed Cache'   => array( 'litespeed/css', 'litespeed/js', 'litespeed/ccss', 'litespeed/ucss' ),
		'Divi'              => array( 'et-cache' ),
	);

	/**
	 * Name for the log.
	 */
	public function name(): string {
		return __( 'Page caches', 'zipline' );
	}

	/**
	 * Purges through the plugins, then empties their folders.
	 *
	 * @param Context $context What changed.
	 * @param Logger  $log     Log.
	 */
	public function run( Context $context, Logger $log ): void {
		$purged  = self::purge_plugins();
		$emptied = self::empty_folders( $context->content_dir );

		foreach ( $emptied as $plugin => $files ) {
			$purged[] = sprintf(
				/* translators: 1: cache plugin name, such as WP Rocket, 2: number of files. */
				_n( '%1$s (%2$d file)', '%1$s (%2$d files)', $files, 'zipline' ),
				$plugin,
				$files
			);
		}

		if ( array() !== $purged ) {
			$log->info(
				sprintf(
					/* translators: %s: comma-separated list of cache plugin names, such as "WP Rocket (12 files)". */
					__( 'Emptied page caches that held the old site: %s.', 'zipline' ),
					implode( ', ', array_unique( $purged ) )
				)
			);
		}
	}

	/**
	 * Empties every known cache folder.
	 *
	 * @param string $content_dir wp-content folder.
	 * @return array<string, int> Files deleted, by plugin (only plugins with some).
	 */
	public static function empty_folders( string $content_dir ): array {
		$content_dir = rtrim( $content_dir, '/' );
		$deleted     = array();

		foreach ( self::FOLDERS as $plugin => $folders ) {
			foreach ( $folders as $folder ) {
				$count = self::empty_folder( $content_dir . '/' . $folder );

				if ( $count > 0 ) {
					$deleted[ $plugin ] = ( $deleted[ $plugin ] ?? 0 ) + $count;
				}
			}
		}

		// WP Super Cache's older layout keeps pages as files in cache/ itself.
		$legacy = (array) glob( $content_dir . '/cache/{wp-cache-,meta-wp-cache-}*.{php,html,meta}', GLOB_BRACE );

		foreach ( $legacy as $file ) {
			if ( is_file( (string) $file ) && ! is_link( (string) $file ) ) {
				wp_delete_file( (string) $file );
				$deleted['WP Super Cache'] = ( $deleted['WP Super Cache'] ?? 0 ) + 1;
			}
		}

		return $deleted;
	}

	/**
	 * Deletes what is inside a folder (the folder itself stays), without
	 * following symbolic links.
	 *
	 * @param string $dir Folder.
	 * @return int Files deleted.
	 */
	private static function empty_folder( string $dir ): int {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return 0;
		}

		$count = 0;
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}

			if ( $item->isLink() ) {
				// Remove the link only; what it points to is not ours.
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() skips links to folders.
			} elseif ( $item->isFile() ) {
				wp_delete_file( $item->getPathname() );
				++$count;
			} elseif ( $item->isDir() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- A folder that is not empty (something being written) stays.
			}
		}

		return $count;
	}

	/**
	 * Asks the caching plugins this site runs to purge everything.
	 *
	 * @return list<string> Plugins asked.
	 */
	private static function purge_plugins(): array {
		$asked = array();
		$call  = static function ( string $name, callable $purge ) use ( &$asked ): void {
			try {
				$purge();
				$asked[] = $name;
			} catch ( \Throwable $e ) {
				unset( $e ); // A plugin's own purge failing must not stop the import.
			}
		};

		$functions = array(
			'WP Rocket'        => 'rocket_clean_domain',
			'W3 Total Cache'   => 'w3tc_flush_all',
			'WP Super Cache'   => 'wp_cache_clear_cache',
			'SiteGround'       => 'sg_cachepress_purge_cache',
			'WP Fastest Cache' => 'wpfc_clear_all_cache',
		);

		foreach ( $functions as $name => $function ) {
			if ( function_exists( $function ) ) {
				$call( $name, static fn() => $function() );
			}
		}

		$actions = array(
			'LiteSpeed Cache' => 'litespeed_purge_all',
			'Cache Enabler'   => 'cache_enabler_clear_complete_cache',
			'Breeze'          => 'breeze_clear_all_cache',
			'Hummingbird'     => 'wphb_clear_page_cache',
			'Nginx Helper'    => 'rt_nginx_helper_purge_all',
		);

		foreach ( $actions as $name => $action ) {
			if ( has_action( $action ) ) {
				$call( $name, static fn() => do_action( $action ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Other plugins' purge hooks.
			}
		}

		$methods = array(
			'Autoptimize' => 'autoptimizeCache::clearall',
			'WP Engine'   => 'WpeCommon::purge_varnish_cache',
		);

		foreach ( $methods as $name => $method ) {
			if ( is_callable( $method ) ) {
				$call( $name, static fn() => call_user_func( $method ) );
			}
		}

		return $asked;
	}
}
