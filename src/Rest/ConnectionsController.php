<?php
/**
 * /zipline/v1/connections: the other sites this one pushes to and pulls from.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Remote\Client;
use Zipline\Remote\ConnectionKey;
use Zipline\Remote\Connections;
use Zipline\Remote\RemoteException;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (administrators only). Keys are never sent back.
 *
 * - GET    /connections       the connections
 * - POST   /connections       {key, label?}: check a pasted key with a handshake and save it
 *                             (a key for a site already connected replaces its old key)
 * - GET    /connections/{id}  check the connection again: a fresh handshake
 * - DELETE /connections/{id}  forget it
 *
 * When the other site cannot be reached or refuses, the answer is 502 with
 * the reason (its own error code, such as zipline_remote_unknown_key), so
 * the screen can say what to fix; a key that is not a key is 400.
 */
final class ConnectionsController extends \WP_REST_Controller {

	/**
	 * Sets the namespace and route base.
	 */
	public function __construct() {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'connections';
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
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'key'   => array(
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 4000,
							'description' => __( 'The connection key copied from the other site.', 'zipline' ),
						),
						'label' => array(
							'type'        => 'string',
							'default'     => '',
							'maxLength'   => 100,
							'description' => __( 'A name for the connection; the other site’s name when empty.', 'zipline' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[a-f0-9]{8})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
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
	public function permissions_check( $request ) {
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
	 * Lists the connections.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		return self::no_store( rest_ensure_response( array_values( array_map( array( Connections::class, 'present' ), Connections::all() ) ) ) );
	}

	/**
	 * Checks a pasted key and saves the connection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		try {
			$key = ConnectionKey::decode( (string) $request['key'] );
		} catch ( RemoteException $e ) {
			return new \WP_Error( $e->error, $e->getMessage(), array( 'status' => 400 ) );
		}

		if ( $key->expired() ) {
			return new \WP_Error( 'zipline_key_expired', __( 'This key has expired. Create a new one on the other site.', 'zipline' ), array( 'status' => 400 ) );
		}

		$client    = new Client( $key );
		$handshake = self::handshake( $client );

		if ( is_wp_error( $handshake ) ) {
			return $handshake;
		}

		if ( untrailingslashit( (string) ( $handshake['site']['home'] ?? '' ) ) === untrailingslashit( home_url() ) ) {
			return new \WP_Error( 'zipline_connection_self', __( 'This is this site’s own key. Paste the key of the other site.', 'zipline' ), array( 'status' => 400 ) );
		}

		$connection = Connections::save( $key, $handshake, (string) $request['label'] );
		$response   = self::no_store( rest_ensure_response( Connections::present( $connection ) + array( 'handshake' => self::summary( $handshake, $client ) ) ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Checks a connection with a fresh handshake.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$id  = (string) $request['id'];
		$key = Connections::key( $id );

		if ( null === $key ) {
			return self::not_found();
		}

		$client    = new Client( $key );
		$handshake = self::handshake( $client );

		if ( is_wp_error( $handshake ) ) {
			return $handshake;
		}

		Connections::touch( $id, $handshake );

		return self::no_store( rest_ensure_response( Connections::present( (array) Connections::get( $id ) ) + array( 'handshake' => self::summary( $handshake, $client ) ) ) );
	}

	/**
	 * Forgets a connection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		if ( ! Connections::remove( (string) $request['id'] ) ) {
			return self::not_found();
		}

		return self::no_store( rest_ensure_response( array( 'deleted' => true ) ) );
	}

	/**
	 * A handshake, or the reason it failed.
	 *
	 * @param Client $client Client.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function handshake( Client $client ) {
		try {
			return $client->handshake();
		} catch ( RemoteException $e ) {
			return new \WP_Error(
				$e->error,
				$e->getMessage(),
				array(
					'status'       => 502,
					'remoteStatus' => $e->status,
					'retryable'    => $e->retryable(),
				) + array_intersect_key( $e->data, array_flip( array( 'server_time', 'retry_after' ) ) )
			);
		}
	}

	/**
	 * What the screen shows about the other site.
	 *
	 * @param array<string, mixed> $handshake Handshake.
	 * @param Client               $client    Client that made it.
	 * @return array<string, mixed>
	 */
	private static function summary( array $handshake, Client $client ): array {
		return array(
			'site'        => $handshake['site'] ?? null,
			'zipline'     => $handshake['zipline'] ?? null,
			'wordpress'   => $handshake['wordpress'] ?? null,
			'php'         => $handshake['php'] ?? null,
			'engine'      => $handshake['engine'] ?? null,
			'multisite'   => $handshake['multisite'] ?? null,
			'storage'     => $handshake['storage'] ?? null,
			'limits'      => $handshake['limits'] ?? null,
			'job'         => $handshake['job'] ?? null,
			'checks'      => $handshake['checks'] ?? array(),
			'clockOffset' => $client->offset(),
		);
	}

	/**
	 * The answer for a connection that does not exist.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'zipline_connection_not_found', __( 'That connection does not exist.', 'zipline' ), array( 'status' => 404 ) );
	}

	/**
	 * Keeps answers out of caches.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}
}
