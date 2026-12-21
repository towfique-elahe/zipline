<?php
/**
 * Checks signed requests from another site.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a request in only when it is signed with this site's connection key,
 * is fresh, has not been seen before, and its sender is within its limits.
 *
 * In order:
 *
 * 1. A client address with too many failed attempts is refused (429) until
 *    its window ends, before any other work.
 * 2. The five X-Zipline-* headers must be present and well-formed (401).
 * 3. This site must have a key, and the request must name it and it must
 *    not have expired (401). A request for a replaced key says so, so the
 *    other site can tell the user to paste the new key.
 * 4. The timestamp must be within MAX_SKEW seconds of this site's clock
 *    (401, with this site's time, so the client can correct for it).
 * 5. The body must match its hash (400) and the signature must match (401).
 * 6. The key's request rate must be within its limit (429).
 * 7. The nonce must be new (401).
 *
 * Failures after the site's key is found count against the client address
 * (rule 1). Requests without the headers, and any request to a site without
 * a key, do not, so crawlers and scanners leave nothing behind.
 */
final class Verifier {

	/**
	 * Most seconds between the signer's clock and this site's.
	 */
	public const MAX_SKEW = 300;

	/**
	 * Failed attempts per address per window before the address is refused.
	 */
	public const FAILURE_LIMIT  = 10;
	public const FAILURE_WINDOW = 300;

	/**
	 * Signed requests per key per window: far above what a push or pull
	 * makes (a few per second), so it only stops a client stuck in a loop.
	 */
	public const REQUEST_LIMIT  = 3000;
	public const REQUEST_WINDOW = 60;

	/**
	 * Creates the verifier.
	 *
	 * @param ConnectionKey|null $key     This site's connection key, if it has one.
	 * @param ReplayCache        $nonces  Nonces seen.
	 * @param RateLimiter        $limiter Rate limits.
	 */
	public function __construct(
		private readonly ?ConnectionKey $key,
		private readonly ReplayCache $nonces,
		private readonly RateLimiter $limiter
	) {}

	/**
	 * Checks a request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $route   REST route.
	 * @param array<string, mixed>  $query   Query parameters.
	 * @param array<string, string> $headers Request headers; names in any case, - or _.
	 * @param string                $body    Request body.
	 * @param string                $client  Client address, for rate limits.
	 * @param int|null              $now     Current time (default: time()).
	 * @return ConnectionKey The key that signed the request.
	 * @throws RemoteException When the request is refused.
	 */
	public function verify( string $method, string $route, array $query, array $headers, string $body, string $client, ?int $now = null ): ConnectionKey {
		$now     = $now ?? time();
		$failure = 'fail:' . $client;
		$wait    = $this->limiter->wait( $failure, self::FAILURE_LIMIT, self::FAILURE_WINDOW, $now );

		if ( $wait > 0 ) {
			throw new RemoteException( 'zipline_remote_locked', __( 'Too many failed attempts from this address. Try again later.', 'zipline' ), 429, array( 'retry_after' => $wait ) );
		}

		$signed = self::signed_headers( $headers );
		$key    = $this->key;

		if ( null === $key ) {
			throw new RemoteException( 'zipline_remote_no_key', __( 'This site does not accept connections: create a connection key on its Zipline Connections screen first.', 'zipline' ), 401 );
		}

		try {
			$this->check( $key, $signed, $method, $route, $query, $body, $now );
		} catch ( RemoteException $e ) {
			$this->limiter->hit( $failure, self::FAILURE_LIMIT, self::FAILURE_WINDOW, $now );
			throw $e;
		}

		$wait = $this->limiter->hit( 'key:' . $key->id, self::REQUEST_LIMIT, self::REQUEST_WINDOW, $now );

		if ( $wait > 0 ) {
			throw new RemoteException( 'zipline_remote_busy', __( 'Too many requests. Slow down and try again shortly.', 'zipline' ), 429, array( 'retry_after' => $wait ) );
		}

		if ( ! $this->nonces->remember( $signed['nonce'], (int) $signed['timestamp'], $now ) ) {
			$this->limiter->hit( $failure, self::FAILURE_LIMIT, self::FAILURE_WINDOW, $now );
			throw new RemoteException( 'zipline_remote_replay', __( 'This request was already received once. Sign every request afresh.', 'zipline' ), 401 );
		}

		return $key;
	}

	/**
	 * Checks the key, clock, body and signature.
	 *
	 * @param ConnectionKey                                                                         $key    This site's key.
	 * @param array{key: string, timestamp: string, nonce: string, body: string, signature: string} $signed Signature headers.
	 * @param string                                                                                $method HTTP method.
	 * @param string                                                                                $route  REST route.
	 * @param array<string, mixed>                                                                  $query  Query.
	 * @param string                                                                                $body   Body.
	 * @param int                                                                                   $now    Current time.
	 * @throws RemoteException When a check fails.
	 */
	private function check( ConnectionKey $key, array $signed, string $method, string $route, array $query, string $body, int $now ): void {
		if ( ! hash_equals( $key->id, $signed['key'] ) ) {
			throw new RemoteException( 'zipline_remote_unknown_key', __( 'This site’s connection key has been replaced or revoked. Paste its current key on the other site.', 'zipline' ), 401 );
		}

		if ( $key->expired( $now ) ) {
			throw new RemoteException( 'zipline_remote_key_expired', __( 'This site’s connection key has expired. Create a new one on its Connections screen.', 'zipline' ), 401 );
		}

		if ( abs( $now - (int) $signed['timestamp'] ) > self::MAX_SKEW ) {
			throw new RemoteException(
				'zipline_remote_clock',
				__( 'The two sites’ clocks differ by more than five minutes. Check the date and time on both computers.', 'zipline' ),
				401,
				array( 'server_time' => $now )
			);
		}

		if ( ! hash_equals( hash( 'sha256', $body ), $signed['body'] ) ) {
			throw new RemoteException( 'zipline_remote_body', __( 'The request body was changed or cut short on the way.', 'zipline' ), 400 );
		}

		$expected = Signer::for_key( $key )->request_signature( $method, $route, $query, $signed['timestamp'], $signed['nonce'], $signed['body'] );

		if ( ! hash_equals( $expected, $signed['signature'] ) ) {
			throw new RemoteException( 'zipline_remote_signature', __( 'The request signature does not match this site’s connection key.', 'zipline' ), 401 );
		}
	}

	/**
	 * The signature headers, checked for form.
	 *
	 * @param array<string, string> $headers Request headers.
	 * @return array{key: string, timestamp: string, nonce: string, body: string, signature: string}
	 * @throws RemoteException When one is missing or malformed.
	 */
	private static function signed_headers( array $headers ): array {
		$normal = array();

		foreach ( $headers as $name => $value ) {
			$normal[ str_replace( '-', '_', strtolower( (string) $name ) ) ] = trim( (string) $value );
		}

		$signed = array(
			'key'       => $normal['x_zipline_key'] ?? '',
			'timestamp' => $normal['x_zipline_timestamp'] ?? '',
			'nonce'     => $normal['x_zipline_nonce'] ?? '',
			'body'      => strtolower( $normal['x_zipline_content_sha256'] ?? '' ),
			'signature' => strtolower( $normal['x_zipline_signature'] ?? '' ),
		);

		if (
			1 !== preg_match( ConnectionKey::ID_PATTERN, $signed['key'] )
			|| 1 !== preg_match( '/^\d{1,12}$/', $signed['timestamp'] )
			|| 1 !== preg_match( Signer::NONCE_PATTERN, $signed['nonce'] )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $signed['body'] )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $signed['signature'] )
		) {
			throw new RemoteException( 'zipline_remote_unsigned', __( 'This request is not signed with a Zipline connection key.', 'zipline' ), 401 );
		}

		return $signed;
	}
}
