<?php
/**
 * GET /zipline/v1/site: this site's engine, size and environment.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Support\SiteInfo;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only site information for the admin app.
 */
final class SiteController extends \WP_REST_Controller {

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'site';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'refresh' => array(
							'description' => __( 'Measure the site size again instead of using the cached result.', 'zipline' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Only administrators may read site information.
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
			__( 'Sorry, you are not allowed to view Zipline site information.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Returns the site information.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) {
		return rest_ensure_response( SiteInfo::collect( (bool) $request->get_param( 'refresh' ) ) );
	}

	/**
	 * JSON schema of the response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$string  = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );
		$boolean = array( 'type' => 'boolean' );

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'zipline-site',
			'type'       => 'object',
			'properties' => array(
				'name'        => $string,
				'url'         => $string + array( 'format' => 'uri' ),
				'wpVersion'   => $string,
				'phpVersion'  => $string,
				'environment' => $string,
				'multisite'   => $boolean,
				'theme'       => $string,
				'plugins'     => $integer,
				'engine'      => array(
					'type'       => 'object',
					'properties' => array(
						'type'          => array(
							'type' => 'string',
							'enum' => array( 'sqlite', 'mysql', 'mariadb' ),
						),
						'name'          => $string,
						'version'       => $string,
						'driverVersion' => $string,
						'host'          => $string,
						'label'         => $string,
					),
				),
				'database'    => array(
					'type'       => 'object',
					'properties' => array(
						'prefix' => $string,
						'tables' => $integer,
					),
				),
				'size'        => array(
					'type'       => 'object',
					'properties' => array(
						'total'      => $integer,
						'complete'   => $boolean,
						'measuredAt' => $integer,
						'parts'      => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'key'   => array(
										'type' => 'string',
										'enum' => array( 'database', 'media', 'plugins', 'themes' ),
									),
									'bytes' => $integer,
									'files' => $integer,
								),
							),
						),
					),
				),
				'storage'     => array(
					'type'       => 'object',
					'properties' => array(
						'ready' => $boolean,
					),
				),
				'checks'      => array(
					'type'        => 'array',
					'description' => __( 'What may stop or slow a move on this server: errors stop every job, warnings explain what will be slower or not work.', 'zipline' ),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'      => $string,
							'level'   => array(
								'type' => 'string',
								'enum' => array( 'error', 'warning' ),
							),
							'message' => $string,
						),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}
}
