<?php
/**
 * A pretend other site for Client tests: checks requests with the real
 * Verifier and signs answers with the real Signer.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Remote\ConnectionKey;
use Zipline\Remote\RateLimiter;
use Zipline\Remote\RemoteException;
use Zipline\Remote\ReplayCache;
use Zipline\Remote\Signer;
use Zipline\Remote\Verifier;

/**
 * Routes requests to handlers, like RemoteController behind Auth.
 */
final class FakeRemoteSite {

	/**
	 * Requests received: method, URL, headers, body.
	 *
	 * @var list<array{method: string, url: string, headers: array<string, string>, body: string}>
	 */
	public array $requests = array();

	/**
	 * Seconds this site's clock is ahead of the client's.
	 *
	 * @var int
	 */
	public int $skew = 0;

	/**
	 * Handlers by "METHOD /route": return [status, data], or a raw answer.
	 *
	 * @var array<string, callable>
	 */
	public array $routes = array();

	/**
	 * Answer to send instead of handling the request (a proxy or firewall).
	 *
	 * @var array{status: int, body: string, headers: array<string, string>}|null
	 */
	public ?array $intercept = null;

	/**
	 * Send even signed refusals unsigned, as someone on the way could forge them.
	 *
	 * @var bool
	 */
	public bool $unsigned_refusals = false;

	/**
	 * Creates the site.
	 *
	 * @param ConnectionKey $key Its connection key.
	 * @param string        $dir Folder for nonces and counters.
	 */
	public function __construct( private readonly ConnectionKey $key, private readonly string $dir ) {}

	/**
	 * The transport a Client sends with.
	 *
	 * @param string                $method  Method.
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param string                $body    Body.
	 * @param int                   $timeout Timeout.
	 * @return array{status: int, body: string, headers: array<string, string>}
	 */
	public function __invoke( string $method, string $url, array $headers, string $body, int $timeout ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as a real transport.
		$this->requests[] = compact( 'method', 'url', 'headers', 'body' );

		if ( null !== $this->intercept ) {
			return $this->intercept;
		}

		$parts = (array) parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$route = isset( $query['rest_route'] ) ? (string) $query['rest_route'] : (string) preg_replace( '#^/wp-json#', '', (string) ( $parts['path'] ?? '' ) );

		try {
			( new Verifier( $this->key, new ReplayCache( $this->dir . '/nonces', Verifier::MAX_SKEW ), new RateLimiter( $this->dir . '/limits' ) ) )
				->verify( $method, $route, $query, $headers, $body, '127.0.0.1', time() + $this->skew );
		} catch ( RemoteException $e ) {
			// Refusals are not signed, as in Remote\Auth, unless the request was.
			$out = (string) json_encode(
				array(
					'code'    => $e->error,
					'message' => $e->getMessage(),
					'data'    => array( 'status' => $e->status ) + $e->data,
				)
			);

			return array(
				'status'  => $e->status,
				'body'    => $out,
				'headers' => $e->authenticated && ! $this->unsigned_refusals
					? array( 'x-zipline-signature' => Signer::for_key( $this->key )->response_signature( $headers[ Signer::HEADER_NONCE ], $e->status, $out ) )
					: array(),
			);
		}

		$handler = $this->routes[ $method . ' ' . substr( $route, strlen( '/zipline/v1' ) ) ] ?? null;

		// WordPress answers an unknown route itself, before any permission check, so unsigned.
		if ( null === $handler ) {
			return array(
				'status'  => 404,
				'body'    => '{"code":"rest_no_route","message":"No route was found matching the URL and request method.","data":{"status":404}}',
				'headers' => array(),
			);
		}

		[ $status, $data ] = $handler( $query, $body );

		$out = is_string( $data ) ? $data : (string) json_encode( $data );

		return array(
			'status'  => $status,
			'body'    => $out,
			'headers' => array( 'x-zipline-signature' => Signer::for_key( $this->key )->response_signature( $headers[ Signer::HEADER_NONCE ], $status, $out ) ),
		);
	}
}
