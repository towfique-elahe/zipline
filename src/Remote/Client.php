<?php
/**
 * Talks to another site's Zipline over signed requests.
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
 * Signs each request with the connection key and trusts an answer only when
 * it carries the other site's signature for that request.
 *
 * Answers without a valid signature are never taken as success. They still
 * explain failures: the other site's own refusals (wrong key, clock, too
 * many attempts) cannot be signed, so their error code is read but marked
 * unverified; anything else unsigned (a firewall's block page, password
 * protection, a proxy error, a redirect) becomes an error that says so.
 *
 * When the other site says the clocks differ, the client takes its time,
 * keeps the difference for later requests and tries once more.
 *
 * @phpstan-type Answer array{status: int, body: string, headers: array<string, string>}
 * @phpstan-type Transport callable(string, string, array<string, string>, string, int): Answer
 */
final class Client {

	/**
	 * Largest answer read from the other site.
	 */
	public const MAX_ANSWER_BYTES = 16777216;

	/**
	 * REST namespace every remote route lives under.
	 */
	public const NAMESPACE_ROUTE = '/zipline/v1';

	/**
	 * Protocol this client speaks (RemoteController::PROTOCOL on the other side).
	 */
	public const PROTOCOL = 1;

	/**
	 * Sends a request and returns the answer, or throws a RemoteException
	 * with status 0 when the other site cannot be reached.
	 *
	 * @var callable
	 * @phpstan-var Transport
	 */
	private $transport;

	/**
	 * Creates the client.
	 *
	 * @param ConnectionKey $key       The other site's key.
	 * @param int           $offset    Seconds the other site's clock is ahead of this one.
	 * @param callable|null $transport Sends requests (default: the WordPress HTTP API).
	 * @phpstan-param Transport|null $transport
	 */
	public function __construct( private readonly ConnectionKey $key, private int $offset = 0, ?callable $transport = null ) {
		$this->transport = $transport ?? array( self::class, 'wordpress_transport' );
	}

	/**
	 * The key in use.
	 */
	public function key(): ConnectionKey {
		return $this->key;
	}

	/**
	 * Seconds the other site's clock is ahead of this one, as last learned.
	 */
	public function offset(): int {
		return $this->offset;
	}

	/**
	 * Asks who the other site is, and checks that it speaks this protocol.
	 *
	 * @return array<string, mixed> The handshake (see RemoteController::handshake).
	 * @throws RemoteException When it cannot be reached, refuses, or is incompatible.
	 */
	public function handshake(): array {
		$answer = $this->call( 'POST', '/remote/handshake' );

		if ( self::PROTOCOL !== ( $answer['protocol'] ?? null ) ) {
			throw new RemoteException(
				'zipline_remote_protocol',
				is_string( $answer['zipline'] ?? null )
					? sprintf(
						/* translators: %s: Zipline version number on the other site. */
						__( 'The other site runs Zipline %s, which cannot talk to this version. Update Zipline on both sites to the same version.', 'zipline' ),
						$answer['zipline']
					)
					: __( 'The other site runs Zipline (unknown), which cannot talk to this version. Update Zipline on both sites to the same version.', 'zipline' ),
				400
			);
		}

		return $answer;
	}

	/**
	 * A request with an optional JSON body, answered with JSON.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $route   Route under zipline/v1, such as /remote/handshake.
	 * @param array<string, int|string> $query   Query parameters.
	 * @param array<string, mixed>|null $json    Body, sent as JSON.
	 * @param int                       $timeout Seconds to wait.
	 * @return array<string, mixed>
	 * @throws RemoteException When the request fails or is refused.
	 */
	public function call( string $method, string $route, array $query = array(), ?array $json = null, int $timeout = 60 ): array {
		$answer = $this->request(
			$method,
			$route,
			$query,
			null === $json ? '' : (string) wp_json_encode( $json ),
			null === $json ? array() : array( 'Content-Type' => 'application/json' ),
			$timeout
		);

		$data = json_decode( $answer['body'], true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * A signed request; returns the answer when it is genuine and successful.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $route   Route under zipline/v1.
	 * @param array<string, int|string> $query   Query parameters.
	 * @param string                    $body    Body.
	 * @param array<string, string>     $headers Extra headers (not signed).
	 * @param int                       $timeout Seconds to wait.
	 * @return array{status: int, body: string, headers: array<string, string>}
	 * @throws RemoteException When the request fails or is refused.
	 */
	public function request( string $method, string $route, array $query = array(), string $body = '', array $headers = array(), int $timeout = 60 ): array {
		$route = self::NAMESPACE_ROUTE . '/' . ltrim( $route, '/' );

		for ( $attempt = 1; ; $attempt++ ) {
			$signed = Signer::for_key( $this->key )->sign_request( $method, $route, $query, $body, time() + $this->offset );
			$answer = ( $this->transport )( $method, $this->url( $route, $query ), $signed + $headers + array( 'Content-Type' => 'application/octet-stream' ), $body, $timeout );

			try {
				return $this->accept( $answer, $signed[ Signer::HEADER_NONCE ] );
			} catch ( RemoteException $e ) {
				$server_time = $e->data['server_time'] ?? null;

				// One more try with the other site's time, if it is believable:
				// signed by that site (an unsigned one could come from anyone on
				// the way, to have requests signed for later and replayed then)
				// and less than a week off.
				if ( 1 === $attempt && 'zipline_remote_clock' === $e->error && empty( $e->data['unverified'] ) && is_int( $server_time ) && abs( $server_time - time() ) < 7 * 86400 ) {
					$this->offset = $server_time - time();
					continue;
				}

				throw $e;
			}
		}
	}

	/**
	 * The URL of a route, always in the index.php?rest_route= form, which
	 * works whatever the other site's permalink settings (they change when
	 * it imports this site). A key with a /wp-json/ address (from a site
	 * that set one up by other means) is turned into that form: the part
	 * before the REST prefix is the site's address.
	 *
	 * @param string                    $route Full REST route, such as /zipline/v1/remote/handshake.
	 * @param array<string, int|string> $query Query parameters.
	 */
	public function url( string $route, array $query = array() ): string {
		$parts = explode( '?', $this->key->api, 2 );
		$args  = array();

		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $args );
		}

		$base = $parts[0];

		if ( ! isset( $args['rest_route'] ) ) {
			$path = untrailingslashit( $base );

			if ( str_ends_with( $path, self::NAMESPACE_ROUTE ) ) {
				// From https://example.com/wp-json/zipline/v1 to https://example.com/index.php.
				$prefix = substr( $path, 0, -strlen( self::NAMESPACE_ROUTE ) );
				$base   = substr( $prefix, 0, (int) strrpos( $prefix, '/' ) ) . '/index.php';
			}
		}

		$args = array_merge( $args, array( 'rest_route' => $route ), $query );

		return $base . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Returns a genuine successful answer, or throws what went wrong.
	 *
	 * @param array{status: int, body: string, headers: array<string, string>} $answer Answer.
	 * @param string                                                           $nonce  The request's nonce.
	 * @return array{status: int, body: string, headers: array<string, string>}
	 * @throws RemoteException When the answer is not genuine or not a success.
	 */
	private function accept( array $answer, string $nonce ): array {
		$status  = $answer['status'];
		$genuine = Signer::for_key( $this->key )->verify_response( $nonce, $status, $answer['body'], $answer['headers'][ strtolower( Signer::HEADER_SIGNATURE ) ] ?? '' );
		$error   = json_decode( $answer['body'], true );
		$code    = is_array( $error ) && is_string( $error['code'] ?? null ) ? $error['code'] : null;
		$message = is_array( $error ) && is_string( $error['message'] ?? null ) ? $error['message'] : '';
		$data    = is_array( $error ) && is_array( $error['data'] ?? null ) ? $error['data'] : array();
		$host    = self::host( $this->key->api );

		if ( $genuine && $status >= 200 && $status < 300 ) {
			return $answer;
		}

		if ( $genuine && null !== $code ) {
			throw new RemoteException( $code, $message, $status, $data );
		}

		if ( $status >= 300 && $status < 400 ) {
			$location = $answer['headers']['location'] ?? '';
			throw new RemoteException(
				'zipline_remote_moved',
				'' !== $location
					? sprintf(
						/* translators: 1: the other site's host, 2: the address it redirects to. */
						__( '%1$s redirects to %2$s. If the site has moved (or now uses https), create a new connection key there and paste it here.', 'zipline' ),
						$host,
						$location
					)
					: sprintf(
						/* translators: %s: the other site's host. */
						__( '%s redirects to another address. If the site has moved (or now uses https), create a new connection key there and paste it here.', 'zipline' ),
						$host
					),
				$status
			);
		}

		// The other site's own refusals are never signed; read them as such.
		if ( null !== $code && ( str_starts_with( $code, 'zipline_' ) || str_starts_with( $code, 'rest_' ) ) && $status >= 400 ) {
			if ( 'rest_no_route' === $code ) {
				throw new RemoteException(
					'zipline_remote_missing',
					sprintf(
						/* translators: %s: the other site's host. */
						__( 'Zipline is not active on %s, or is too old to accept connections. Install or update it there.', 'zipline' ),
						$host
					),
					404
				);
			}

			throw new RemoteException( $code, self::from_here( $code, $message, $host, $data ), $status, $data + array( 'unverified' => true ) );
		}

		if ( $status >= 200 && $status < 300 ) {
			throw new RemoteException(
				'zipline_remote_unsigned_answer',
				sprintf(
					/* translators: %s: the other site's host. */
					__( 'The answer from %s was not signed with the connection key. Something between the two sites (a proxy or security plugin) may be changing it.', 'zipline' ),
					$host
				),
				502
			);
		}

		throw new RemoteException(
			'zipline_remote_unexpected',
			sprintf(
				/* translators: 1: the other site's host, 2: HTTP status code. */
				__( '%1$s answered with HTTP %2$d instead of Zipline. A firewall, password protection, a security plugin or maintenance mode may be blocking it.', 'zipline' ),
				$host,
				$status
			),
			$status,
			array( 'body' => substr( wp_strip_all_tags( $answer['body'] ), 0, 300 ) )
		);
	}

	/**
	 * The other site's refusal, reworded for this side: its messages speak
	 * of "this site" and its own screens.
	 *
	 * @param string               $code    Error code.
	 * @param string               $message The other site's message.
	 * @param string               $host    The other site's host.
	 * @param array<string, mixed> $data    Error data.
	 */
	private static function from_here( string $code, string $message, string $host, array $data ): string {
		$retry = is_int( $data['retry_after'] ?? null ) ? $data['retry_after'] : null;

		switch ( $code ) {
			case 'zipline_remote_no_key':
				/* translators: %s: the other site's host. */
				return sprintf( __( '%s no longer accepts connections: its connection key was revoked. Create a new key on its Connections screen and add it here again.', 'zipline' ), $host );

			case 'zipline_remote_unknown_key':
				/* translators: %s: the other site's host. */
				return sprintf( __( '%s has a new connection key. Copy it from its Connections screen and add it here again.', 'zipline' ), $host );

			case 'zipline_remote_key_expired':
				/* translators: %s: the other site's host. */
				return sprintf( __( 'The connection key for %s has expired. Create a new one on its Connections screen and add it here again.', 'zipline' ), $host );

			case 'zipline_remote_signature':
				/* translators: %s: the other site's host. */
				return sprintf( __( '%s did not accept this site’s signature. Add its current connection key here again.', 'zipline' ), $host );

			case 'zipline_remote_clock':
				/* translators: %s: the other site's host. */
				return sprintf( __( 'The clocks of this computer and %s differ by more than five minutes. Check the date and time on both.', 'zipline' ), $host );

			case 'zipline_remote_locked':
				if ( null === $retry ) {
					/* translators: %s: the other site's host. */
					return sprintf( __( '%s refuses this address for a while after too many failed attempts.', 'zipline' ), $host );
				}

				/* translators: 1: the other site's host, 2: number of seconds. */
				return sprintf( __( '%1$s refuses this address for a while after too many failed attempts. Try again in %2$d s.', 'zipline' ), $host, $retry );

			case 'zipline_remote_busy':
				/* translators: %s: the other site's host. */
				return sprintf( __( '%s asks this site to slow down.', 'zipline' ), $host );

			case 'zipline_remote_too_large':
				/* translators: %s: the other site's host. */
				return sprintf( __( '%s refused a request as too large.', 'zipline' ), $host );

			default:
				return $message;
		}
	}

	/**
	 * A site's host for messages, with its port when it has one ("127.0.0.1:8893").
	 *
	 * @param string $url Address.
	 */
	private static function host( string $url ): string {
		$port = wp_parse_url( $url, PHP_URL_PORT );

		return (string) wp_parse_url( $url, PHP_URL_HOST ) . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * Sends a request with the WordPress HTTP API.
	 *
	 * Redirects are not followed: a POST that is redirected loses its body,
	 * and a site that moved should be connected again with its new key.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param string                $body    Body.
	 * @param int                   $timeout Seconds to wait.
	 * @return array{status: int, body: string, headers: array<string, string>}
	 * @throws RemoteException When the site cannot be reached.
	 */
	public static function wordpress_transport( string $method, string $url, array $headers, string $body, int $timeout ): array {
		$response = wp_remote_request(
			$url,
			array(
				'method'              => $method,
				'headers'             => $headers,
				'body'                => '' === $body ? null : $body,
				'timeout'             => $timeout,
				'redirection'         => 0,
				// Answers are JSON or one archive chunk (8 MB at most): a bigger
				// one is cut short, fails its signature and is refused, rather
				// than filling this server's memory.
				'limit_response_size' => self::MAX_ANSWER_BYTES,
				'user-agent'          => 'Zipline/' . ( defined( 'ZIPLINE_VERSION' ) ? ZIPLINE_VERSION : 'dev' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RemoteException(
				'zipline_remote_unreachable',
				sprintf(
					/* translators: 1: the other site's host, 2: what went wrong, from the WordPress HTTP API. */
					__( 'Could not reach %1$s: %2$s.', 'zipline' ),
					self::host( $url ),
					rtrim( $response->get_error_message(), '.' )
				),
				0
			);
		}

		$headers = array();

		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => $headers,
		);
	}
}
