<?php
/**
 * Connects request signing to the WordPress REST API.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

use Zipline\Rest\UploadsController;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Remote routes use check() as their permission callback. A request that
 * passes is answered with a signed body (see Signer), so the other site can
 * trust what it receives even over plain HTTP.
 *
 * Every answer to a request that carries a signature header (passed or not)
 * is marked no-store, so a page cache or CDN never hands one site's answer
 * to a later request, and a 429 says when to retry in Retry-After.
 */
final class Auth {

	/**
	 * The request that passed check(), with what is needed to sign its answer.
	 *
	 * @var array{request: \WP_REST_Request, signer: Signer, nonce: string}|null
	 */
	private static ?array $verified = null;

	/**
	 * The last request check() ran on, and its answer.
	 *
	 * WordPress calls a route's permission callback again for each method
	 * when it builds the Allow header (rest_send_allow_header), with the same
	 * request. Checking it afresh would find its own nonce already used and
	 * count a failure, so a request is checked once and the answer reused.
	 *
	 * @var array{request: \WP_REST_Request, result: true|\WP_Error}|null
	 */
	private static ?array $checked = null;

	/**
	 * Hooks into the REST server.
	 */
	public static function register(): void {
		add_filter( 'rest_post_dispatch', array( self::class, 'response_headers' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve' ), 10, 4 );
	}

	/**
	 * Permission callback for remote routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function check( $request ) {
		if ( null !== self::$checked && self::$checked['request'] === $request ) {
			return self::$checked['result'];
		}

		$result        = self::verify( $request );
		self::$checked = array(
			'request' => $request,
			'result'  => $result,
		);

		return $result;
	}

	/**
	 * Checks a request and, when it passes, prepares to sign the answer.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	private static function verify( \WP_REST_Request $request ) {
		// PHP throws away a body larger than post_max_size and carries on
		// with none. Say so, rather than calling it a changed body.
		if ( '' === $request->get_body() && (int) $request->get_header( 'content_length' ) > 0 ) {
			return new \WP_Error(
				'zipline_remote_too_large',
				__( 'The request was larger than this server accepts. Send smaller pieces.', 'zipline' ),
				array(
					'status'    => 413,
					'chunkSize' => UploadsController::chunk_size(),
				)
			);
		}

		$headers = array();

		foreach ( $request->get_headers() as $name => $values ) {
			$headers[ (string) $name ] = implode( ',', (array) $values );
		}

		try {
			$key = self::verifier()->verify(
				$request->get_method(),
				$request->get_route(),
				$request->get_query_params(),
				$headers,
				(string) $request->get_body(),
				self::client()
			);
		} catch ( RemoteException $e ) {
			// A refusal of a correctly signed request (its clock, its rate) is
			// signed too, so the other site can believe the time it carries.
			if ( $e->authenticated ) {
				$key = SiteKey::get();

				if ( null !== $key ) {
					self::prepare_signature( $request, $key );
				}
			}

			return new \WP_Error( $e->error, $e->getMessage(), array( 'status' => $e->status ) + $e->data );
		}

		self::prepare_signature( $request, $key );

		return true;
	}

	/**
	 * Remembers a request whose answer serve() will sign.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param ConnectionKey    $key     This site's key, which signed it.
	 */
	private static function prepare_signature( \WP_REST_Request $request, ConnectionKey $key ): void {
		self::$verified = array(
			'request' => $request,
			'signer'  => Signer::for_key( $key ),
			'nonce'   => trim( (string) $request->get_header( 'x_zipline_nonce' ) ),
		);
	}

	/**
	 * The verifier for this site.
	 */
	public static function verifier(): Verifier {
		$dir = Storage::path( 'remote' );

		return new Verifier(
			SiteKey::get(),
			new ReplayCache( $dir . '/nonces', Verifier::MAX_SKEW ),
			new RateLimiter( $dir . '/limits' )
		);
	}

	/**
	 * Adds no-store and Retry-After to answers to signed requests.
	 *
	 * @param mixed            $response Response.
	 * @param \WP_REST_Server  $server   Server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function response_headers( $response, $server, $request ) {
		if ( ! $response instanceof \WP_REST_Response || null === $request->get_header( 'x_zipline_signature' ) ) {
			return $response;
		}

		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		$data  = $response->get_data();
		$retry = is_array( $data ) && is_array( $data['data'] ?? null ) ? ( $data['data']['retry_after'] ?? null ) : null;

		if ( 429 === $response->get_status() && is_int( $retry ) ) {
			$response->header( 'Retry-After', (string) $retry );
		}

		return $response;
	}

	/**
	 * Sends the answer to a verified request with its signature.
	 *
	 * Does what WP_REST_Server::serve_request() would (JSON-encode the data,
	 * no body for 204) so the exact bytes sent are the bytes signed. A
	 * RawBody is sent as is.
	 *
	 * @param bool              $served  Whether the request was already served.
	 * @param \WP_HTTP_Response $result  Response.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 */
	public static function serve( $served, $result, $request, $server ): bool {
		$verified = self::$verified;

		if ( $served || null === $verified || $verified['request'] !== $request || ! $result instanceof \WP_REST_Response || 'HEAD' === $request->get_method() ) {
			return (bool) $served;
		}

		self::$verified = null;

		$status = $result->get_status();
		$raw    = $result->get_data();

		if ( $raw instanceof RawBody ) {
			$body = $raw->bytes;
			$server->send_header( 'Content-Type', $raw->type );
			$server->send_header( 'Content-Length', (string) strlen( $body ) );
			$server->send_header( 'X-Content-Type-Options', 'nosniff' );
		} else {
			$data = $server->response_to_data( $result, false );
			$body = 204 === $status || null === $data ? '' : wp_json_encode( $data );
		}

		if ( false === $body ) {
			return false;
		}

		$server->send_header( Signer::HEADER_SIGNATURE, $verified['signer']->response_signature( $verified['nonce'], $status, $body ) );

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON as WP_REST_Server sends it, or archive bytes.

		return true;
	}

	/**
	 * The client's address. REMOTE_ADDR only: forwarded-for headers are
	 * set by the client and could dodge the failure limit.
	 */
	private static function client(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return '' === $address ? 'unknown' : $address;
	}
}
