<?php
/**
 * Zipline's wp-admin screen, which hosts the React app from build/.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Zipline menu page, loads the app and gives it the full screen.
 */
final class AdminPage {

	/**
	 * Menu slug: the screen lives at admin.php?page=zipline.
	 */
	public const SLUG = 'zipline';

	/**
	 * Script and style handle for the built app.
	 */
	public const HANDLE = 'zipline-admin';

	/**
	 * Capability needed to see and use Zipline.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Hooks into wp-admin. Runs on `plugins_loaded` when is_admin().
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_filter( 'plugin_action_links_' . ZIPLINE_BASENAME, array( self::class, 'action_links' ) );
	}

	/**
	 * Adds the top-level Zipline menu item, just below Tools.
	 */
	public static function add_menu(): void {
		$hook = add_menu_page(
			__( 'Zipline', 'zipline' ),
			__( 'Zipline', 'zipline' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-migrate',
			76
		);

		add_action( 'load-' . $hook, array( self::class, 'load' ) );
	}

	/**
	 * Runs only when the Zipline screen is being loaded.
	 */
	public static function load(): void {
		// The app shows its own messages; other plugins' notices would push it off screen.
		foreach ( array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}

		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_filter( 'admin_footer_text', '__return_empty_string' );
		add_filter( 'update_footer', '__return_empty_string', 11 );

		// An import logs everyone out when it swaps in the new users table.
		// WordPress would then cover the progress screen with its "Please log
		// in again" dialog; Zipline keeps going with the job token and offers
		// its own way to log in when the import is done.
		add_filter( 'wp_auth_check_load', '__return_false' );
	}

	/**
	 * Loads the built app and the data it needs.
	 */
	public static function enqueue(): void {
		if ( ! self::is_built() ) {
			return;
		}

		$version = ZIPLINE_VERSION . '-' . (string) filemtime( self::build_path( 'zipline-app.js' ) );

		wp_enqueue_style( self::HANDLE, ZIPLINE_URL . 'build/zipline-app.css', array(), $version );
		wp_add_inline_style( self::HANDLE, self::screen_css() );

		// The app calls WordPress's wp.i18n (it is not bundled), which gets the
		// app's translations from languages/ or from wp-content/languages/plugins.
		wp_enqueue_script( self::HANDLE, ZIPLINE_URL . 'build/zipline-app.js', array( 'wp-i18n' ), $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'zipline', ZIPLINE_PATH . 'languages' );
		wp_add_inline_script(
			self::HANDLE,
			'window.ziplineAdmin = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
	}

	/**
	 * Prints the element the app mounts into, or explains why it cannot load.
	 */
	public static function render(): void {
		if ( ! self::is_built() ) {
			printf(
				'<div class="wrap"><h1>%1$s</h1><div class="notice notice-error inline"><p>%2$s</p></div></div>',
				esc_html__( 'Zipline', 'zipline' ),
				wp_kses(
					sprintf(
						/* translators: %s: path to the app folder. */
						__( 'The Zipline admin app has not been built yet. Run <code>npm install</code> and then <code>npm run build</code> in <code>%s</code>.', 'zipline' ),
						esc_html( ZIPLINE_PATH . 'app' )
					),
					array( 'code' => array() )
				)
			);
			return;
		}

		printf(
			'<div id="zipline-root"></div><noscript><div class="wrap"><p>%s</p></div></noscript>',
			esc_html__( 'Zipline needs JavaScript. Turn it on in your browser to use this screen.', 'zipline' )
		);
	}

	/**
	 * Marks the body so the full-screen styles only apply on this screen.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public static function body_class( string $classes ): string {
		return $classes . ' zipline-screen';
	}

	/**
	 * Adds an "Open Zipline" link to Zipline's row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing action links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::url() ),
				esc_html__( 'Open Zipline', 'zipline' )
			)
		);

		return $links;
	}

	/**
	 * URL of the Zipline screen.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Data the app reads from window.ziplineAdmin (see app/src/lib/config.ts).
	 *
	 * @return array<string, mixed>
	 */
	private static function config(): array {
		return array(
			'version'  => ZIPLINE_VERSION,
			'restUrl'  => esc_url_raw( rest_url( 'zipline/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'adminUrl' => esc_url_raw( admin_url() ),
			'loginUrl' => esc_url_raw( wp_login_url( admin_url( 'admin.php?page=' . self::SLUG ) ) ),
			'site'     => array(
				'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'url'  => esc_url_raw( home_url( '/' ) ),
			),
		);
	}

	/**
	 * Lets the app fill the screen below the toolbar and beside the admin menu.
	 */
	private static function screen_css(): string {
		return 'body.zipline-screen #wpcontent{padding-left:0}'
			. 'body.zipline-screen #wpbody-content{padding-bottom:0}'
			. 'body.zipline-screen #wpfooter{display:none}';
	}

	/**
	 * Whether `npm run build` has produced the app files.
	 */
	private static function is_built(): bool {
		return is_readable( self::build_path( 'zipline-app.js' ) )
			&& is_readable( self::build_path( 'zipline-app.css' ) );
	}

	/**
	 * Absolute path of a file in build/.
	 *
	 * @param string $file File name inside build/.
	 */
	private static function build_path( string $file ): string {
		return ZIPLINE_PATH . 'build/' . $file;
	}
}
