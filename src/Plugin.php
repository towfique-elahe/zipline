<?php
/**
 * Plugin entry point: wires Zipline into WordPress.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline;

use Zipline\Admin\AdminPage;
use Zipline\Cli\Command;
use Zipline\Rest\ArchivesController;
use Zipline\Remote\Auth;
use Zipline\Rest\BackupsController;
use Zipline\Rest\ConnectionKeyController;
use Zipline\Rest\ConnectionsController;
use Zipline\Rest\SettingsController;
use Zipline\Rest\JobsController;
use Zipline\Rest\RemoteController;
use Zipline\Rest\SiteController;
use Zipline\Rest\UploadsController;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the plugin. Feature modules (admin, REST, CLI) register here as they land.
 */
final class Plugin {

	/**
	 * Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		add_action( 'init', array( self::class, 'load_textdomain' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		Auth::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'zipline', Command::class );
		}

		if ( is_admin() ) {
			AdminPage::register();
			add_action( 'admin_notices', array( self::class, 'storage_notice' ) );
		}
	}

	/**
	 * Registers Zipline's REST API routes under zipline/v1.
	 */
	public static function register_routes(): void {
		( new SiteController() )->register_routes();
		( new JobsController() )->register_routes();
		( new ArchivesController() )->register_routes();
		( new UploadsController() )->register_routes();
		( new BackupsController() )->register_routes();
		( new SettingsController() )->register_routes();
		( new ConnectionKeyController() )->register_routes();
		( new RemoteController() )->register_routes();
		( new ConnectionsController() )->register_routes();
	}

	/**
	 * Runs on plugin activation, after the requirements check has passed.
	 */
	public static function activate(): void {
		Storage::ensure();
	}

	/**
	 * Loads translations for self-hosted installs (wordpress.org installs load them automatically).
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'zipline', false, dirname( ZIPLINE_BASENAME ) . '/languages' );
	}

	/**
	 * Warns administrators on the Plugins screen when the storage folder cannot be created.
	 */
	public static function storage_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}

		if ( Storage::ensure() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Zipline could not create its storage folder. Make sure wp-content (or wp-content/uploads) is writable by the web server.', 'zipline' )
		);
	}
}
