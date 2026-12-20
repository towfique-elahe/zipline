<?php
/**
 * /zipline/v1/connection-key: the key other sites use to connect to this one.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Remote\SiteKey;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (administrators only):
 * - GET    /connection-key  whether this site has a key, its id and expiry (never the key itself)
 * - POST   /connection-key  create a key, replacing any old one; ?expires_in=seconds (0: never).
 *                           The answer is the only time the key is shown.
 * - DELETE /connection-key  revoke the key: no other site can connect
 */
final class ConnectionKeyController extends \WP_REST_Controller {

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'connection-key';
	}

	/**
	 * Registers the routes.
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
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'expires_in' => array(
							'type'        => 'integer',
							'enum'        => SiteKey::LIFETIMES,
							'default'     => 0,
							'description' => __( 'Seconds until the key stops working; 0 for never.', 'zipline' ),
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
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
			__( 'Sorry, you are not allowed to manage Zipline connections.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Whether this site has a key, without the key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) {
		return self::no_store( rest_ensure_response( SiteKey::describe( SiteKey::get() ) ) );
	}

	/**
	 * Creates a key and shows it, this once.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function create_item( $request ) {
		$key = SiteKey::create( (int) $request['expires_in'] );

		$response = rest_ensure_response( SiteKey::describe( $key ) + array( 'key' => $key->encode() ) );
		$response->set_status( 201 );

		return self::no_store( $response );
	}

	/**
	 * Revokes the key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function delete_item( $request ) {
		SiteKey::revoke();

		return self::no_store( rest_ensure_response( SiteKey::describe( null ) ) );
	}

	/**
	 * Keeps the answer out of every cache: it may hold the key.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}
}
