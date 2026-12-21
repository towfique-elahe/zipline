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

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Lets a request in only when it is signed with this site's connection key,
 * is fresh, has not been seen before, and its sender is within its limits.
 *
 * In order:
 *
 * 1. The five X-Zipline-* headers must be present and well-formed (401).
 * 2. This site must have a key, and the request must name it and it must
 *    not have expired (401). A request for a replaced key says so, so the
 *    other site can tell the user to paste the new key.
 * 3. The body must match its hash (400) and the signature must match (401).
 *    The signature covers the timestamp, so everything after this point is
 *    known to come from the key's holder.
 * 4. The timestamp must be within MAX_SKEW seconds of this site's clock
 *    (401, with this site's time, so the client can correct for it). This
 *    answer is signed (RemoteException::$authenticated): a client only
 *    believes a clock it got from the real site, so no one on the way can
 *    make it sign requests for a time days ahead and replay them then.
 * 5. The nonce must be new (401).
 * 6. The key's request rate must be within its limit (429, signed).
 *
 * Failures in 2 and 3, and replays, count against the client address. An
 * address with too many of them gets 429 instead of the reason, until its
 * window ends; a correctly signed request is still let in, because behind
 * a proxy or CDN every client shares one address and anyone could
 * otherwise lock the real sender out. Requests without the headers, and
 * any request to a site without a key, do not count, so crawlers and
 * scanners leave nothing behind.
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
		$now    = $now ?? time();
		$signed = self::signed_headers( $headers );
		$key    = $this->key;

		if ( null === $key ) {
			throw new RemoteException( 'zipline_remote_no_key', __( 'This site does not accept connections: create a connection key on its Zipline Connections screen first.', 'zipline' ), 401 );
		}

		try {
			$this->check( $key, $signed, $method, $route, $query, $body, $now );
		} catch ( RemoteException $e ) {
			$this->failed( $client, $now, $e );
		}

		if ( abs( $now - (int) $signed['timestamp'] ) > self::MAX_SKEW ) {
			throw new RemoteException(
				'zipline_remote_clock',
				__( 'The two sites’ clocks differ by more than five minutes. Check the date and time on both computers.', 'zipline' ),
				401,
				array( 'server_time' => $now ),
				true
			);
		}

		if ( ! $this->nonces->remember( $signed['nonce'], (int) $signed['timestamp'], $now ) ) {
			$this->failed( $client, $now, new RemoteException( 'zipline_remote_replay', __( 'This request was already received once. Sign every request afresh.', 'zipline' ), 401 ) );
		}

		$wait = $this->limiter->hit( 'key:' . $key->id, self::REQUEST_LIMIT, self::REQUEST_WINDOW, $now );

		if ( $wait > 0 ) {
			throw new RemoteException( 'zipline_remote_busy', __( 'Too many requests. Slow down and try again shortly.', 'zipline' ), 429, array( 'retry_after' => $wait ), true );
		}

		return $key;
	}

	/**
	 * Counts a failed attempt against the client address and throws: the
	 * reason, or "locked" once the address has too many failures.
	 *
	 * @param string          $client Client address.
	 * @param int             $now    Current time.
	 * @param RemoteException $reason Why the request was refused.
	 * @throws RemoteException Always.
	 */
	private function failed( string $client, int $now, RemoteException $reason ): never {
		$failure = 'fail:' . $client;
		$wait    = $this->limiter->wait( $failure, self::FAILURE_LIMIT, self::FAILURE_WINDOW, $now );

		if ( 0 === $wait ) {
			$this->limiter->hit( $failure, self::FAILURE_LIMIT, self::FAILURE_WINDOW, $now );
			throw $reason;
		}

		throw new RemoteException( 'zipline_remote_locked', __( 'Too many failed attempts from this address. Try again later.', 'zipline' ), 429, array( 'retry_after' => $wait ) );
	}

	/**
	 * Checks the key, body and signature.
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
