<?php
/**
 * Plugin Name:       Zipline
 * Plugin URI:        https://towfiqueelahe.com/zipline
 * Description:       Move your WordPress site to any host, fast and smooth, in just a few clicks.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Towfique Elahe
 * Author URI:        https://towfiqueelahe.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zipline
 * Domain Path:       /languages
 * Update URI:        false
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

/*
 * This file must stay parseable on old PHP versions so the requirements
 * check below can run and explain itself. Keep modern syntax in src/.
 */

defined( 'ABSPATH' ) || exit;

define( 'ZIPLINE_VERSION', '0.1.0' );
define( 'ZIPLINE_FILE', __FILE__ );
define( 'ZIPLINE_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZIPLINE_URL', plugin_dir_url( __FILE__ ) );
define( 'ZIPLINE_BASENAME', plugin_basename( __FILE__ ) );
define( 'ZIPLINE_MIN_PHP', '8.1' );
define( 'ZIPLINE_MIN_WP', '6.4' );

/**
 * Whether this server meets Zipline's minimum PHP and WordPress versions.
 *
 * Kept free of translation calls so it is safe to run before `init`.
 *
 * @return bool
 */
function zipline_requirements_met() {
	global $wp_version;

	return version_compare( PHP_VERSION, ZIPLINE_MIN_PHP, '>=' )
		&& version_compare( $wp_version, ZIPLINE_MIN_WP, '>=' );
}

/**
 * Returns a human-readable reason the server cannot run Zipline, or '' when it can.
 *
 * @return string
 */
function zipline_requirements_error() {
	global $wp_version;

	if ( version_compare( PHP_VERSION, ZIPLINE_MIN_PHP, '<' ) ) {
		return sprintf(
			/* translators: 1: required PHP version, 2: current PHP version. */
			__( 'Zipline needs PHP %1$s or newer. This server runs PHP %2$s.', 'zipline' ),
			ZIPLINE_MIN_PHP,
			PHP_VERSION
		);
	}

	if ( version_compare( $wp_version, ZIPLINE_MIN_WP, '<' ) ) {
		return sprintf(
			/* translators: 1: required WordPress version, 2: current WordPress version. */
			__( 'Zipline needs WordPress %1$s or newer. This site runs WordPress %2$s.', 'zipline' ),
			ZIPLINE_MIN_WP,
			$wp_version
		);
	}

	return '';
}

/**
 * Activation: refuse to activate on unsupported servers and on multisite
 * networks (Zipline 1.0 moves single sites), otherwise prepare storage.
 *
 * @return void
 */
function zipline_activate() {
	$zipline_problem = zipline_requirements_error();

	if ( '' === $zipline_problem && is_multisite() ) {
		$zipline_problem = __( 'Zipline 1.0 moves single sites only, and this is a multisite network. It cannot export, import, push or pull here.', 'zipline' );
	}

	if ( '' !== $zipline_problem ) {
		deactivate_plugins( ZIPLINE_BASENAME );
		wp_die(
			esc_html( $zipline_problem ),
			esc_html__( 'Zipline cannot be activated', 'zipline' ),
			array( 'back_link' => true )
		);
	}

	require_once ZIPLINE_PATH . 'src/autoload.php';
	\Zipline\Plugin::activate();
}
register_activation_hook( __FILE__, 'zipline_activate' );

if ( ! zipline_requirements_met() ) {
	// The server changed under an active plugin: explain instead of fataling.
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( zipline_requirements_error() )
			);
		}
	);
	return;
}

require_once ZIPLINE_PATH . 'src/autoload.php';

add_action( 'plugins_loaded', array( '\Zipline\Plugin', 'boot' ) );
