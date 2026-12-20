<?php
/**
 * What importing an archive here would do, for people to review first.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

use Zipline\Archive\Reader;
use Zipline\Database\EngineDetector;
use Zipline\Jobs\Steps\RewriteData;
use Zipline\Jobs\Steps\ValidateArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the import screen (GET /archives/{name}) and `wp zipline import`.
 */
final class ImportPreview {

	/**
	 * The archive's manifest, read for people, and what an import here changes.
	 * When the archive cannot be imported, `importable` is false and `problem`
	 * says why; a damaged archive has no other keys.
	 *
	 * @param string $path Archive path.
	 * @return array<string, mixed>
	 */
	public static function of( string $path ): array {
		global $wpdb, $wp_version;

		try {
			$manifest = ( new Reader( $path ) )->manifest();
		} catch ( \Throwable $e ) {
			return array(
				'importable' => false,
				'problem'    => $e->getMessage(),
			);
		}

		$site = $manifest->get( 'site' );

		if ( ! is_array( $site ) || ! is_string( $manifest->get( 'site.home' ) ) ) {
			return array(
				'importable' => false,
				'problem'    => __( 'This archive does not describe a site. It may come from an older Zipline build.', 'zipline' ),
			);
		}

		$engine = EngineDetector::detect();
		$theme  = $manifest->get( 'site.theme.name', '' );

		return array(
			'importable'   => ! is_multisite(),
			'problem'      => is_multisite() ? __( 'Zipline 1.0 imports into single sites only; this is a multisite network.', 'zipline' ) : null,
			'created'      => (string) $manifest->get( 'created', '' ),
			'generator'    => (string) $manifest->get( 'generator', '' ),
			'source'       => array(
				'home'        => (string) $manifest->get( 'site.home' ),
				'wpVersion'   => (string) $manifest->get( 'site.wp_version', '' ),
				'phpVersion'  => (string) $manifest->get( 'site.php_version', '' ),
				'engine'      => array(
					'type'  => (string) $manifest->get( 'site.engine.type', '' ),
					'label' => (string) $manifest->get( 'site.engine.label', '' ),
				),
				'prefix'      => (string) $manifest->get( 'site.table_prefix', '' ),
				'theme'       => is_string( $theme ) ? $theme : '',
				'plugins'     => count( (array) $manifest->get( 'site.plugins', array() ) ),
				'woocommerce' => is_string( $manifest->get( 'site.woocommerce' ) ) ? $manifest->get( 'site.woocommerce' ) : null,
			),
			'destination'  => array(
				'home'       => home_url(),
				'wpVersion'  => (string) $wp_version,
				'phpVersion' => PHP_VERSION,
				'engine'     => array(
					'type'  => $engine->type,
					'label' => $engine->label(),
				),
				'prefix'     => (string) $wpdb->base_prefix,
			),
			'database'     => array(
				'tables' => (int) $manifest->get( 'database.tables', 0 ),
				'rows'   => (int) $manifest->get( 'database.rows', 0 ),
			),
			'files'        => array(
				'count' => (int) $manifest->get( 'files.count', 0 ),
				'bytes' => (int) $manifest->get( 'files.bytes', 0 ),
			),
			'warnings'     => array_values(
				array_merge(
					ValidateArchive::warnings( $manifest ),
					array_map( 'strval', (array) $manifest->get( 'warnings', array() ) )
				)
			),
			'replacements' => RewriteData::preview( $manifest->to_array() ),
		);
	}
}
