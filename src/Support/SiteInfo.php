<?php
/**
 * Facts about this site that the Overview screen and preflight checks need.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Database\EngineDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Collects site, engine, size and storage information.
 */
final class SiteInfo {

	/**
	 * Gathers everything GET /zipline/v1/site returns.
	 *
	 * @param bool $refresh_size Measure the site size again instead of using the cache.
	 * @return array<string, mixed>
	 */
	public static function collect( bool $refresh_size = false ): array {
		global $wpdb, $wp_version;

		$engine = EngineDetector::detect();
		$theme  = wp_get_theme();
		$tables = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cheap metadata query on an admin-only endpoint.
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' )
		);

		return array(
			'name'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'url'         => home_url( '/' ),
			'wpVersion'   => (string) $wp_version,
			'phpVersion'  => PHP_VERSION,
			'environment' => wp_get_environment_type(),
			'multisite'   => is_multisite(),
			'theme'       => $theme->get( 'Name' ),
			'plugins'     => count( (array) get_option( 'active_plugins', array() ) ),
			'engine'      => $engine->to_array(),
			'database'    => array(
				'prefix' => $wpdb->prefix,
				'tables' => count( $tables ),
			),
			'size'        => SiteSize::get( $engine, $refresh_size ),
			'storage'     => array(
				'ready' => Storage::ensure(),
			),
			'checks'      => Compatibility::checks(),
		);
	}
}
