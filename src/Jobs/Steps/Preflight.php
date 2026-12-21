<?php
/**
 * Export step 1: check the site and decide what the archive will contain.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\EngineDetector;
use Zipline\Filesystem\Exclusions;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Support\Bytes;
use Zipline\Support\Compatibility;
use Zipline\Support\Logger;
use Zipline\Support\SiteSize;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Records the facts the manifest needs, turns the user's choices into file
 * exclusions and database filters, picks the archive's path and checks there
 * is room for it.
 *
 * Export options (all optional):
 *
 * - exclude: list<string>  extra exclusion patterns (Exclusions syntax);
 * - skip_media: bool       leave out wp-content/uploads;
 * - skip_inactive_plugins / skip_inactive_themes: bool;
 * - skip_spam: bool        leave out spam and trashed comments;
 * - skip_revisions: bool   leave out post revisions and their meta;
 * - skip_transients: bool  leave out cached transients.
 */
final class Preflight extends AbstractStep {

	public const NAME = 'preflight';

	/**
	 * Below this much free space an export cannot start at all.
	 */
	private const MIN_FREE_BYTES = 104857600;

	/**
	 * Constants every wp-config.php defines; not worth reporting.
	 */
	private const STANDARD_CONSTANTS = array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'DB_COLLATE', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'ABSPATH', 'WP_DEBUG' );

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Gathers everything in one slice.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the site cannot be exported.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		global $wpdb, $wp_version;

		if ( is_multisite() ) {
			throw new FatalStepException( __( 'Zipline 1.0 moves single sites only; this is a multisite network.', 'zipline' ) );
		}

		if ( ! Storage::ensure() ) {
			throw new FatalStepException( __( 'Zipline cannot create its storage folder. Check that wp-content is writable.', 'zipline' ) );
		}

		$engine   = EngineDetector::detect();
		$uploads  = wp_upload_dir( null, false );
		$theme    = wp_get_theme();
		$prefix   = $wpdb->base_prefix;
		$estimate = SiteSize::get( $engine )['total'];
		$free     = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.

		if ( false !== $free && $free < self::MIN_FREE_BYTES ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: free disk space, such as 120 MB. */
					__( 'Only %s of disk space is free. Free up space and try again.', 'zipline' ),
					Bytes::format( (int) $free )
				)
			);
		}

		if ( false !== $free && $free < $estimate ) {
			$log->warning(
				sprintf(
					/* translators: 1: free disk space, such as 1.2 GB, 2: estimated site size. */
					__( 'Free disk space (%1$s) may not be enough for this site (about %2$s before compression).', 'zipline' ),
					Bytes::format( (int) $free ),
					Bytes::format( $estimate )
				)
			);
		}

		$state = array(
			'site'     => array(
				'home'         => home_url(),
				'siteurl'      => site_url(),
				'path'         => ABSPATH,
				'uploads_path' => (string) $uploads['basedir'],
				'table_prefix' => $prefix,
				'wp_version'   => (string) $wp_version,
				'php_version'  => PHP_VERSION,
				'engine'       => $engine->to_array(),
				'theme'        => array(
					'name'       => (string) $theme->get( 'Name' ),
					'stylesheet' => $theme->get_stylesheet(),
					'template'   => $theme->get_template(),
				),
				'plugins'      => array_values( (array) get_option( 'active_plugins', array() ) ),
				'wp_config'    => self::custom_constants( ABSPATH . 'wp-config.php' ),
				'language'     => get_locale(),
				'permalinks'   => (string) get_option( 'permalink_structure' ),
				'woocommerce'  => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			),
			'archive'  => Storage::path( 'archives/' . self::archive_name() ),
			'exclude'  => self::exclusions( $job ),
			'database' => self::database_filters( $job, $prefix ),
			'estimate' => $estimate,
		);

		$job->set_state( self::NAME, $state );

		Compatibility::log_warnings( $log );

		$log->info(
			sprintf(
				/* translators: 1: site address, 2: database engine and version, such as MySQL 8.0, 3: WordPress version, 4: PHP version. */
				__( 'Source: %1$s (%2$s, WordPress %3$s, PHP %4$s).', 'zipline' ),
				home_url(),
				$engine->label(),
				$wp_version,
				PHP_VERSION
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: %s: estimated site size, such as 1.2 GB. */
				__( 'Ready to export about %s.', 'zipline' ),
				Bytes::format( $estimate )
			)
		);
	}

	/**
	 * Exclusion patterns from the defaults and the user's choices.
	 *
	 * @param Job $job Job.
	 * @return list<string>
	 */
	private static function exclusions( Job $job ): array {
		$patterns = array_merge( Exclusions::DEFAULTS, array_values( array_map( 'strval', (array) $job->option( 'exclude', array() ) ) ) );

		if ( $job->option( 'skip_media' ) ) {
			$patterns[] = 'wp-content/uploads/';
		}

		if ( $job->option( 'skip_inactive_plugins' ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$active = array_map( static fn( string $file ): string => dirname( $file ), (array) get_option( 'active_plugins', array() ) );
			foreach ( array_keys( get_plugins() ) as $file ) {
				$folder = dirname( $file );
				if ( '.' !== $folder && ! in_array( $folder, $active, true ) ) {
					$patterns[] = 'wp-content/plugins/' . $folder . '/';
				}
			}
		}

		if ( $job->option( 'skip_inactive_themes' ) ) {
			$keep = array( get_stylesheet(), get_template() );
			foreach ( array_keys( wp_get_themes() ) as $slug ) {
				if ( ! in_array( $slug, $keep, true ) ) {
					$patterns[] = 'wp-content/themes/' . $slug . '/';
				}
			}
		}

		return array_values( array_unique( $patterns ) );
	}

	/**
	 * Database filters from the user's choices.
	 *
	 * @param Job    $job    Job.
	 * @param string $prefix Table prefix.
	 * @return array{structure_only: list<string>, where: array<string, string>}
	 */
	private static function database_filters( Job $job, string $prefix ): array {
		$where = array();

		if ( $job->option( 'skip_spam' ) ) {
			$where[ $prefix . 'comments' ] = "`comment_approved` NOT IN ('spam', 'trash')";
		}

		if ( $job->option( 'skip_revisions' ) ) {
			$where[ $prefix . 'posts' ]    = "`post_type` <> 'revision'";
			$where[ $prefix . 'postmeta' ] = "`post_id` NOT IN (SELECT `ID` FROM `{$prefix}posts` WHERE `post_type` = 'revision')";
		}

		if ( $job->option( 'skip_transients' ) ) {
			$where[ $prefix . 'options' ] = "`option_name` NOT LIKE '\\\\_transient\\\\_%' AND `option_name` NOT LIKE '\\\\_site\\\\_transient\\\\_%'";
		}

		return array(
			// Shoppers' carts are tied to the source site and expire anyway.
			'structure_only' => array( $prefix . 'woocommerce_sessions' ),
			'where'          => $where,
		);
	}

	/**
	 * Names (never values) of the constants a wp-config.php defines beyond the standard ones.
	 *
	 * The wp-config.php file does not travel; listing these lets the destination
	 * tell the user what to set there by hand (WP_MEMORY_LIMIT, DISALLOW_FILE_EDIT…).
	 *
	 * @param string $file Path of wp-config.php.
	 * @return list<string>
	 */
	public static function custom_constants( string $file ): array {
		if ( ! is_readable( $file ) ) {
			return array();
		}

		preg_match_all( '/\bdefine\s*\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents( $file ), $matches ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		return array_values( array_diff( array_unique( $matches[1] ), self::STANDARD_CONSTANTS ) );
	}

	/**
	 * Archive file name, such as localhost-8886-20261220-013000-3f9a1c.zipline.
	 *
	 * The random end keeps the name from being guessed from the time of an
	 * export, on servers where the storage folder is reachable by URL
	 * (nginx ignores its .htaccess) and its name has leaked.
	 */
	private static function archive_name(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $host . ( $port ? '-' . $port : '' ) ) ), '-' );

		return ( '' !== $slug ? $slug : 'site' ) . '-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.zipline';
	}
}
