<?php
/**
 * Signs requests to another site, and checks that site's answers.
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
 * HMAC-SHA256 signatures with a connection key's secret.
 *
 * A request carries five headers (X-Zipline-* rather than Authorization,
 * which many Apache/CGI hosts strip before PHP sees it):
 *
 * - X-Zipline-Key:            the key id
 * - X-Zipline-Timestamp:      Unix time of signing
 * - X-Zipline-Nonce:          random, never reused
 * - X-Zipline-Content-SHA256: hex SHA-256 of the body ("" for none)
 * - X-Zipline-Signature:      hex HMAC-SHA256 of the request string
 *
 * Request string, lines joined with "\n":
 *
 *     ZIPLINE-HMAC-SHA256
 *     <key id>
 *     <METHOD>
 *     <route, such as /zipline/v1/remote/handshake>
 *     <query: name=value pairs sorted by name, RFC 3986 encoded, joined with &>
 *     <timestamp>
 *     <nonce>
 *     <body SHA-256>
 *
 * The route is the REST route, not the URL path, so a request signs the same
 * whether the site serves /wp-json/ or ?rest_route= (rest_route itself is
 * left out of the query).
 *
 * The answer to a signed request is signed too, over the request's nonce,
 * the status and the body, so a proxy or an attacker on a plain-HTTP
 * connection cannot change it or answer with an old one:
 *
 *     ZIPLINE-HMAC-SHA256-RESPONSE
 *     <key id>
 *     <request nonce>
 *     <status>
 *     <body SHA-256>
 */
final class Signer {

	public const ALGORITHM = 'ZIPLINE-HMAC-SHA256';

	public const HEADER_KEY       = 'X-Zipline-Key';
	public const HEADER_TIMESTAMP = 'X-Zipline-Timestamp';
	public const HEADER_NONCE     = 'X-Zipline-Nonce';
	public const HEADER_BODY      = 'X-Zipline-Content-SHA256';
	public const HEADER_SIGNATURE = 'X-Zipline-Signature';

	/**
	 * Allowed nonces: 16 to 64 base64url characters.
	 */
	public const NONCE_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/';

	/**
	 * Creates the signer.
	 *
	 * @param string $id     Key id.
	 * @param string $secret Secret, as in the connection key.
	 */
	public function __construct( private readonly string $id, private readonly string $secret ) {}

	/**
	 * The signer for a connection key.
	 *
	 * @param ConnectionKey $key Key.
	 */
	public static function for_key( ConnectionKey $key ): self {
		return new self( $key->id, $key->secret );
	}

	/**
	 * Headers that sign a request.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $route  REST route, such as /zipline/v1/remote/handshake.
	 * @param array<string, int|string> $query  Query parameters (without rest_route).
	 * @param string                    $body   Request body.
	 * @param int|null                  $now    Current time (default: time()).
	 * @param string|null               $nonce  Nonce (default: random).
	 * @return array<string, string>
	 */
	public function sign_request( string $method, string $route, array $query = array(), string $body = '', ?int $now = null, ?string $nonce = null ): array {
		$timestamp = (string) ( $now ?? time() );
		$nonce     = $nonce ?? bin2hex( random_bytes( 16 ) );
		$hash      = hash( 'sha256', $body );

		return array(
			self::HEADER_KEY       => $this->id,
			self::HEADER_TIMESTAMP => $timestamp,
			self::HEADER_NONCE     => $nonce,
			self::HEADER_BODY      => $hash,
			self::HEADER_SIGNATURE => $this->request_signature( $method, $route, $query, $timestamp, $nonce, $hash ),
		);
	}

	/**
	 * The signature of a request.
	 *
	 * @param string               $method    HTTP method.
	 * @param string               $route     REST route.
	 * @param array<string, mixed> $query     Query parameters.
	 * @param string               $timestamp Timestamp, as sent.
	 * @param string               $nonce     Nonce.
	 * @param string               $body_hash Hex SHA-256 of the body.
	 */
	public function request_signature( string $method, string $route, array $query, string $timestamp, string $nonce, string $body_hash ): string {
		return hash_hmac(
			'sha256',
			implode(
				"\n",
				array(
					self::ALGORITHM,
					$this->id,
					strtoupper( $method ),
					self::canonical_route( $route ),
					self::canonical_query( $query ),
					$timestamp,
					$nonce,
					strtolower( $body_hash ),
				)
			),
			$this->secret
		);
	}

	/**
	 * The signature of an answer to a signed request.
	 *
	 * @param string $nonce  The request's nonce.
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 */
	public function response_signature( string $nonce, int $status, string $body ): string {
		return hash_hmac(
			'sha256',
			implode( "\n", array( self::ALGORITHM . '-RESPONSE', $this->id, $nonce, (string) $status, hash( 'sha256', $body ) ) ),
			$this->secret
		);
	}

	/**
	 * Whether an answer really comes from the site holding the key, for the
	 * request with this nonce.
	 *
	 * @param string $nonce     The request's nonce.
	 * @param int    $status    HTTP status received.
	 * @param string $body      Body received.
	 * @param string $signature X-Zipline-Signature received ('' when missing).
	 */
	public function verify_response( string $nonce, int $status, string $body, string $signature ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}$/', $signature ) && hash_equals( $this->response_signature( $nonce, $status, $body ), $signature );
	}

	/**
	 * The route as signed: one leading slash, no trailing slash.
	 *
	 * @param string $route REST route.
	 */
	public static function canonical_route( string $route ): string {
		return '/' . trim( $route, '/' );
	}

	/**
	 * The query as signed: rest_route left out, names sorted, names and
	 * values RFC 3986 encoded. Only plain values are signed; requests between
	 * Zipline sites never send arrays in the query.
	 *
	 * @param array<string, mixed> $query Query parameters.
	 * @throws RemoteException When a value is not a plain value.
	 */
	public static function canonical_query( array $query ): string {
		unset( $query['rest_route'] );
		ksort( $query, SORT_STRING );

		$pairs = array();

		foreach ( $query as $name => $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				throw new RemoteException( 'zipline_remote_query', __( 'Signed requests cannot carry lists in the query.', 'zipline' ), 400 );
			}

			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value );
		}

		return implode( '&', $pairs );
	}
}
