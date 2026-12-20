<?php
/**
 * /zipline/v1/settings: Zipline's settings, and what they act on.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Support\Archives;
use Zipline\Support\DownloadLinks;
use Zipline\Support\Limits;
use Zipline\Support\Settings;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (administrators only):
 * - GET  /settings               settings, their defaults, and the facts
 *                                they depend on: PHP's limits, where the
 *                                storage folder is and how much it holds
 * - POST /settings               change some settings; returns the same as GET
 * - POST /settings/revoke-links  make every download link handed out so far stop working
 */
final class SettingsController extends \WP_REST_Controller {

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'settings';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$number = static fn( string $name, string $description ): array => array(
			'type'        => 'integer',
			'minimum'     => Settings::RANGES[ $name ][0],
			'maximum'     => Settings::RANGES[ $name ][1],
			'description' => $description,
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'slice_seconds'   => $number( 'slice_seconds', __( 'Most seconds one request from the admin screen works on a job.', 'zipline' ) ),
						'upload_chunk_mb' => $number( 'upload_chunk_mb', __( 'Largest upload chunk in MB; 0 sizes chunks from the server’s limits.', 'zipline' ) ),
						'keep_jobs_days'  => $number( 'keep_jobs_days', __( 'Days to keep finished jobs and their logs; 0 keeps them.', 'zipline' ) ),
						'keep_backups'    => $number( 'keep_backups', __( 'Import backups to keep, newest first; 0 keeps them all.', 'zipline' ) ),
						'exclude'         => array(
							'type'        => 'array',
							'maxItems'    => Settings::MAX_EXCLUDE,
							'items'       => array(
								'type'      => 'string',
								'maxLength' => 500,
							),
							'description' => __( 'Paths every export leaves out unless changed for that export.', 'zipline' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/revoke-links',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'revoke_links' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to change Zipline’s settings.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The settings and their context.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) {
		return rest_ensure_response( self::present() );
	}

	/**
	 * Changes the settings the request names.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function update_item( $request ) {
		$changes = array();

		foreach ( array_keys( Settings::DEFAULTS ) as $name ) {
			if ( null !== $request[ $name ] ) {
				$changes[ $name ] = $request[ $name ];
			}
		}

		Settings::update( $changes );

		return rest_ensure_response( self::present() );
	}

	/**
	 * Revokes every download link.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function revoke_links( $request ) {
		DownloadLinks::rotate();

		return rest_ensure_response( array( 'revoked' => true ) );
	}

	/**
	 * Settings, defaults, and the facts behind them.
	 *
	 * @return array<string, mixed>
	 */
	private static function present(): array {
		$archives = Archives::all();
		$free     = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts forbid it.

		return array(
			'settings' => Settings::get(),
			'defaults' => Settings::DEFAULTS,
			'storage'  => array(
				'path'     => Storage::path(),
				'free'     => false === $free ? null : (int) $free,
				'archives' => array(
					'count' => count( $archives ),
					'bytes' => array_sum( array_column( $archives, 'size' ) ),
				),
				'backups'  => self::folder_bytes( Storage::path( 'backups' ) ),
				'jobs'     => self::folder_bytes( Storage::path( 'jobs' ) ),
			),
			'php'      => array(
				'version'             => PHP_VERSION,
				'max_execution_time'  => (int) ini_get( 'max_execution_time' ),
				'memory_limit'        => (string) ini_get( 'memory_limit' ),
				'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
				'post_max_size'       => (string) ini_get( 'post_max_size' ),
				'slice_seconds'       => (int) round( Limits::deadline( 0.0, null, (float) Settings::get()['slice_seconds'] ) ),
				'upload_chunk'        => UploadsController::chunk_size(),
			),
		);
	}

	/**
	 * Bytes held in a folder (file sizes only).
	 *
	 * @param string $dir Folder.
	 */
	private static function folder_bytes( string $dir ): int {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$bytes = 0;
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo && $item->isFile() && ! $item->isLink() ) {
				$bytes += (int) $item->getSize();
			}
		}

		return $bytes;
	}
}
