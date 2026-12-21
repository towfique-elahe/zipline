<?php
/**
 * The key that lets one site talk to another.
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
 * A connection key: where a site's Zipline API is, and the secret that signs
 * requests to it.
 *
 * The site that receives requests (the server a Studio site pushes to or
 * pulls from) creates the key. The user copies it into the other site, which
 * signs every request with it (see Signer). The secret never travels in a
 * request; only signatures made with it do.
 *
 * Pasted form: "zipline1_" followed by base64url JSON of the API address, the
 * key id, the secret and the expiry. Whitespace in a pasted key is ignored,
 * so a key broken across lines by an email client still works.
 */
final class ConnectionKey {

	/**
	 * Start of every pasted key, naming the format version.
	 */
	public const PREFIX = 'zipline1_';

	/**
	 * Bytes of randomness in a secret.
	 */
	public const SECRET_BYTES = 32;

	/**
	 * Key ids: 12 lowercase letters and digits.
	 */
	public const ID_PATTERN = '/^[a-z0-9]{12}$/';

	/**
	 * Creates a key.
	 *
	 * @param string   $api     Address of the site's zipline/v1 REST namespace, such as
	 *                          https://example.com/wp-json/zipline/v1 or
	 *                          https://example.com/?rest_route=/zipline/v1.
	 * @param string   $id      Key id, sent with every request so the site can tell a
	 *                          replaced key from a forged signature.
	 * @param string   $secret  Signing secret: SECRET_BYTES bytes, base64url without padding.
	 * @param int|null $expires Unix time the key stops working, or null for never.
	 * @param int      $created Unix time the key was created (0 when unknown).
	 * @throws RemoteException When a part is malformed.
	 */
	public function __construct(
		public readonly string $api,
		public readonly string $id,
		public readonly string $secret,
		public readonly ?int $expires = null,
		public readonly int $created = 0
	) {
		if ( ! self::valid_api( $api ) ) {
			throw new RemoteException( 'zipline_key_invalid', __( 'The connection key has an invalid site address.', 'zipline' ) );
		}

		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new RemoteException( 'zipline_key_invalid', __( 'The connection key has an invalid id.', 'zipline' ) );
		}

		$raw = self::base64url_decode( $secret );

		if ( null === $raw || self::SECRET_BYTES !== strlen( $raw ) ) {
			throw new RemoteException( 'zipline_key_invalid', __( 'The connection key has an invalid secret.', 'zipline' ) );
		}
	}

	/**
	 * Makes a new key with a random id and secret.
	 *
	 * @param string   $api     Address of the site's zipline/v1 REST namespace.
	 * @param int|null $expires Unix time the key stops working, or null for never.
	 * @param int|null $now     Current time (default: time()).
	 */
	public static function generate( string $api, ?int $expires = null, ?int $now = null ): self {
		$alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
		$id       = '';

		for ( $i = 0; $i < 12; $i++ ) {
			$id .= $alphabet[ random_int( 0, 35 ) ];
		}

		return new self( $api, $id, self::base64url_encode( random_bytes( self::SECRET_BYTES ) ), $expires, $now ?? time() );
	}

	/**
	 * Reads a pasted key.
	 *
	 * @param string $text The key as the user pasted it.
	 * @throws RemoteException When it is not a Zipline connection key.
	 */
	public static function decode( string $text ): self {
		$text = (string) preg_replace( '/\s+/', '', $text );

		if ( ! str_starts_with( $text, self::PREFIX ) ) {
			throw new RemoteException( 'zipline_key_invalid', __( 'This is not a Zipline connection key. Copy the whole key from the other site’s Connections screen.', 'zipline' ) );
		}

		$json = self::base64url_decode( substr( $text, strlen( self::PREFIX ) ) );
		$data = null === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) || ! is_string( $data['api'] ?? null ) || ! is_string( $data['id'] ?? null ) || ! is_string( $data['secret'] ?? null ) ) {
			throw new RemoteException( 'zipline_key_invalid', __( 'The connection key is incomplete. Copy the whole key again.', 'zipline' ) );
		}

		$expires = $data['expires'] ?? null;

		return new self( $data['api'], $data['id'], $data['secret'], is_int( $expires ) ? $expires : null, is_int( $data['created'] ?? null ) ? $data['created'] : 0 );
	}

	/**
	 * The key in its pasted form.
	 */
	public function encode(): string {
		$json = (string) wp_json_encode(
			array(
				'api'     => $this->api,
				'id'      => $this->id,
				'secret'  => $this->secret,
				'expires' => $this->expires,
				'created' => $this->created,
			),
			JSON_UNESCAPED_SLASHES
		);

		return self::PREFIX . self::base64url_encode( $json );
	}

	/**
	 * Whether the key has expired.
	 *
	 * @param int|null $now Current time (default: time()).
	 */
	public function expired( ?int $now = null ): bool {
		return null !== $this->expires && ( $now ?? time() ) >= $this->expires;
	}

	/**
	 * The key for storing in an option.
	 *
	 * @return array{api: string, id: string, secret: string, expires: int|null, created: int}
	 */
	public function to_array(): array {
		return array(
			'api'     => $this->api,
			'id'      => $this->id,
			'secret'  => $this->secret,
			'expires' => $this->expires,
			'created' => $this->created,
		);
	}

	/**
	 * A stored key, or null when the value is not one.
	 *
	 * @param mixed $data Value from to_array(), as stored.
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || ! is_string( $data['api'] ?? null ) || ! is_string( $data['id'] ?? null ) || ! is_string( $data['secret'] ?? null ) ) {
			return null;
		}

		try {
			return new self(
				$data['api'],
				$data['id'],
				$data['secret'],
				is_int( $data['expires'] ?? null ) ? $data['expires'] : null,
				is_int( $data['created'] ?? null ) ? $data['created'] : 0
			);
		} catch ( RemoteException ) {
			return null;
		}
	}

	/**
	 * Whether an address can be a site's REST namespace: http or https, with
	 * a host, and no user name, password or fragment.
	 *
	 * @param string $api Address.
	 */
	private static function valid_api( string $api ): bool {
		if ( strlen( $api ) > 2000 || 1 === preg_match( '/[\s\x00-\x1f]/', $api ) ) {
			return false;
		}

		$parts = parse_url( $api ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs without WordPress in unit tests; PHP 8 parses consistently.

		return is_array( $parts )
			&& in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
			&& '' !== ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 */
	private static function base64url_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encodes a key for copying, not code.
	}

	/**
	 * Decodes base64url (with or without padding), or null when malformed.
	 *
	 * @param string $text Text.
	 */
	private static function base64url_decode( string $text ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]*={0,2}$/', $text ) ) {
			return null;
		}

		$bytes = base64_decode( strtr( rtrim( $text, '=' ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes a pasted key, not code.

		return false === $bytes ? null : $bytes;
	}
}
