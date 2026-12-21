<?php
/**
 * Tests for connection keys, request signing and the checks on signed requests.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Remote\ConnectionKey;
use Zipline\Remote\RateLimiter;
use Zipline\Remote\RemoteException;
use Zipline\Remote\ReplayCache;
use Zipline\Remote\Signer;
use Zipline\Remote\Verifier;

/**
 * Remote authentication.
 */
final class RemoteAuthTest extends TestCase {

	private const NOW = 1797750000;

	private const API = 'https://example.com/wp-json/zipline/v1';

	private const ROUTE = '/zipline/v1/remote/upload';

	/**
	 * Storage folder for nonces and counters.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * The site's key.
	 *
	 * @var ConnectionKey
	 */
	private ConnectionKey $key;

	/**
	 * Makes a key and an empty storage folder.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zipline-remote-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir );
		$this->key = ConnectionKey::generate( self::API, null, self::NOW - 60 );
	}

	/**
	 * Deletes the storage folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $this->dir );
	}

	/**
	 * A key survives being pasted (even broken across lines), and its parts are what was generated.
	 */
	public function test_key_round_trip(): void {
		$key = ConnectionKey::generate( 'http://localhost:8886/?rest_route=/zipline/v1', self::NOW + 3600, self::NOW );

		$this->assertMatchesRegularExpression( ConnectionKey::ID_PATTERN, $key->id );
		$this->assertSame( 32, strlen( (string) base64_decode( strtr( $key->secret, '-_', '+/' ), true ) ) );
		$this->assertStringStartsWith( ConnectionKey::PREFIX, $key->encode() );

		$pasted = "  \n" . chunk_split( $key->encode(), 40, "\r\n" ) . "\t";
		$this->assertEquals( $key, ConnectionKey::decode( $pasted ) );
		$this->assertEquals( $key, ConnectionKey::from_array( $key->to_array() ) );

		$this->assertFalse( $key->expired( self::NOW + 3599 ) );
		$this->assertTrue( $key->expired( self::NOW + 3600 ) );
		$this->assertFalse( $this->key->expired( PHP_INT_MAX ), 'No expiry.' );

		$this->assertNotSame( $key->id, ConnectionKey::generate( self::API )->id );
		$this->assertNotSame( $key->secret, ConnectionKey::generate( self::API )->secret );
	}

	/**
	 * Things that are not keys, or are damaged ones.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function bad_keys(): array {
		$encode = static fn( array $data ): string => ConnectionKey::PREFIX . rtrim( strtr( base64_encode( (string) json_encode( $data ) ), '+/', '-_' ), '=' );
		$good   = array(
			'api'    => self::API,
			'id'     => 'abcdefghij12',
			'secret' => rtrim( strtr( base64_encode( str_repeat( 'x', 32 ) ), '+/', '-_' ), '=' ),
		);

		return array(
			'empty'               => array( '' ),
			'a password'          => array( 'correct horse battery staple' ),
			'other prefix'        => array( 'zipline2_' . substr( $encode( $good ), 9 ) ),
			'not base64'          => array( ConnectionKey::PREFIX . '!!!' ),
			'not JSON'            => array( ConnectionKey::PREFIX . 'bm90IGpzb24' ),
			'cut short'           => array( substr( $encode( $good ), 0, 60 ) ),
			'missing secret'      => array( $encode( array( 'secret' => null ) + $good ) ),
			'short secret'        => array( $encode( array( 'secret' => 'c2hvcnQ' ) + $good ) ),
			'upper-case id'       => array( $encode( array( 'id' => 'ABCDEFGHIJ12' ) + $good ) ),
			'ftp address'         => array( $encode( array( 'api' => 'ftp://example.com/zipline/v1' ) + $good ) ),
			'address with login'  => array( $encode( array( 'api' => 'https://admin:pw@example.com/wp-json/zipline/v1' ) + $good ) ),
			'address with a hash' => array( $encode( array( 'api' => 'https://example.com/#/zipline/v1' ) + $good ) ),
			'no host'             => array( $encode( array( 'api' => 'https:///zipline/v1' ) + $good ) ),
			'javascript address'  => array( $encode( array( 'api' => 'javascript:alert(1)' ) + $good ) ),
		);
	}

	/**
	 * Damaged keys are refused with one error code.
	 *
	 * @param string $text Pasted text.
	 */
	#[DataProvider( 'bad_keys' )]
	public function test_bad_keys( string $text ): void {
		try {
			ConnectionKey::decode( $text );
			$this->fail( 'Accepted a bad key.' );
		} catch ( RemoteException $e ) {
			$this->assertSame( 'zipline_key_invalid', $e->error );
		}
	}

	/**
	 * A stored value that is not a key reads as no key.
	 */
	public function test_stored_garbage(): void {
		$this->assertNull( ConnectionKey::from_array( false ) );
		$this->assertNull( ConnectionKey::from_array( 'zipline1_x' ) );
		$this->assertNull( ConnectionKey::from_array( array( 'secret' => 'short' ) + $this->key->to_array() ) );
	}

	/**
	 * The request string is exactly as documented, so another implementation
	 * can sign requests from the description alone.
	 */
	public function test_signature_known_answer(): void {
		$signer  = new Signer( 'abcdefghij12', 'c2VjcmV0LXNlY3JldC1zZWNyZXQtc2VjcmV0LXNlY3I' );
		$headers = $signer->sign_request(
			'post',
			'zipline/v1/remote/upload/',
			array(
				'offset'     => 1048576,
				'rest_route' => '/x',
				'a b'        => 'ü/&',
			),
			'chunk',
			1797750000,
			'nonce-nonce-nonce-1'
		);

		$string = "ZIPLINE-HMAC-SHA256\nabcdefghij12\nPOST\n/zipline/v1/remote/upload\na%20b=%C3%BC%2F%26&offset=1048576\n1797750000\nnonce-nonce-nonce-1\n" . hash( 'sha256', 'chunk' );

		$this->assertSame(
			array(
				'X-Zipline-Key'            => 'abcdefghij12',
				'X-Zipline-Timestamp'      => '1797750000',
				'X-Zipline-Nonce'          => 'nonce-nonce-nonce-1',
				'X-Zipline-Content-SHA256' => hash( 'sha256', 'chunk' ),
				'X-Zipline-Signature'      => hash_hmac( 'sha256', $string, 'c2VjcmV0LXNlY3JldC1zZWNyZXQtc2VjcmV0LXNlY3I' ),
			),
			$headers
		);

		$this->assertSame( '', Signer::canonical_query( array( 'rest_route' => '/zipline/v1/x' ) ) );
		$this->assertSame(
			'a=1&b=0&c=',
			Signer::canonical_query(
				array(
					'c' => null,
					'b' => false,
					'a' => true,
				)
			)
		);
		$this->assertSame( '/', Signer::canonical_route( '' ) );

		$this->expectException( RemoteException::class );
		Signer::canonical_query( array( 'ids' => array( 1, 2 ) ) );
	}

	/**
	 * An answer verifies only for its own request, status and body.
	 */
	public function test_response_signature(): void {
		$signer    = Signer::for_key( $this->key );
		$signature = $signer->response_signature( 'nonce-nonce-nonce-1', 200, '{"offset":2097152}' );

		$this->assertTrue( $signer->verify_response( 'nonce-nonce-nonce-1', 200, '{"offset":2097152}', $signature ) );
		$this->assertFalse( $signer->verify_response( 'nonce-nonce-nonce-2', 200, '{"offset":2097152}', $signature ), 'Old answer replayed to a new request.' );
		$this->assertFalse( $signer->verify_response( 'nonce-nonce-nonce-1', 500, '{"offset":2097152}', $signature ), 'Status changed.' );
		$this->assertFalse( $signer->verify_response( 'nonce-nonce-nonce-1', 200, '{"offset":0}', $signature ), 'Body changed.' );
		$this->assertFalse( $signer->verify_response( 'nonce-nonce-nonce-1', 200, '{"offset":2097152}', '' ), 'Unsigned.' );
		$this->assertFalse( Signer::for_key( ConnectionKey::generate( self::API ) )->verify_response( 'nonce-nonce-nonce-1', 200, '{"offset":2097152}', $signature ), 'Another key.' );
	}

	/**
	 * A correctly signed request passes once, however the site is addressed
	 * and however the server spells header names.
	 */
	public function test_valid_request(): void {
		$headers = $this->sign( 'POST', array( 'offset' => '0' ), 'chunk' );

		$lower = array();
		foreach ( $headers as $name => $value ) {
			$lower[ str_replace( '-', '_', strtolower( $name ) ) ] = $value;
		}

		$this->assertSame(
			$this->key,
			$this->verifier()->verify(
				'POST',
				self::ROUTE . '/',
				array(
					'offset'     => '0',
					'rest_route' => self::ROUTE . '/',
				),
				$lower,
				'chunk',
				'203.0.113.7',
				self::NOW
			)
		);

		$this->assertRefused( 'zipline_remote_replay', 401, fn() => $this->verifier()->verify( 'POST', self::ROUTE, array( 'offset' => '0' ), $headers, 'chunk', '203.0.113.7', self::NOW + 10 ) );

		// Fresh nonces keep working, up to the edges of the allowed clock difference.
		foreach ( array( -Verifier::MAX_SKEW, Verifier::MAX_SKEW ) as $skew ) {
			$this->verifier()->verify( 'POST', self::ROUTE, array(), $this->sign( 'POST', array(), 'x', self::NOW + $skew ), 'x', '203.0.113.7', self::NOW );
		}
	}

	/**
	 * Every way a request can be wrong, with the answer it gets.
	 */
	public function test_refusals(): void {
		$headers = $this->sign( 'POST', array( 'offset' => '0' ), 'chunk' );
		// A new address each time, so the failures do not add up to a lockout.
		$verify = fn( array $headers, string $method = 'POST', array $query = array( 'offset' => '0' ), string $body = 'chunk', ?ConnectionKey $key = null, string $route = self::ROUTE ): ConnectionKey => $this->verifier( $key ?? $this->key )->verify( $method, $route, $query, $headers, $body, bin2hex( random_bytes( 4 ) ), self::NOW );

		$this->assertRefused( 'zipline_remote_unsigned', 401, fn() => $verify( array() ) );
		$this->assertRefused( 'zipline_remote_unsigned', 401, fn() => $verify( array( 'X-Zipline-Nonce' => 'short' ) + $headers ) );
		$this->assertRefused( 'zipline_remote_unsigned', 401, fn() => $verify( array( 'X-Zipline-Signature' => 'abc' ) + $headers ) );
		$this->assertRefused( 'zipline_remote_unsigned', 401, fn() => $verify( array( 'X-Zipline-Timestamp' => '-5' ) + $headers ) );
		$this->assertRefused( 'zipline_remote_no_key', 401, fn() => ( new Verifier( null, new ReplayCache( $this->dir . '/nonces', Verifier::MAX_SKEW ), new RateLimiter( $this->dir . '/limits' ) ) )->verify( 'POST', self::ROUTE, array( 'offset' => '0' ), $headers, 'chunk', '203.0.113.7', self::NOW ) );

		$replaced = ConnectionKey::generate( self::API );
		$this->assertRefused( 'zipline_remote_unknown_key', 401, fn() => $verify( $headers, key: $replaced ) );

		$expired = new ConnectionKey( self::API, $this->key->id, $this->key->secret, self::NOW, self::NOW - 3600 );
		$this->assertRefused( 'zipline_remote_key_expired', 401, fn() => $verify( $headers, key: $expired ) );

		$late = $this->assertRefused( 'zipline_remote_clock', 401, fn() => $verify( $this->sign( 'POST', array( 'offset' => '0' ), 'chunk', self::NOW - Verifier::MAX_SKEW - 1 ) ) );
		$this->assertSame( array( 'server_time' => self::NOW ), $late->data );
		$this->assertTrue( $late->authenticated, 'A clock refusal of a signed request may be signed.' );

		// The signature is checked before the clock: a forged request learns nothing about it.
		$stale = array( 'X-Zipline-Signature' => str_repeat( 'b', 64 ) ) + $this->sign( 'POST', array( 'offset' => '0' ), 'chunk', self::NOW - Verifier::MAX_SKEW - 1 );
		$this->assertFalse( $this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $stale ) )->authenticated );
		$this->assertRefused( 'zipline_remote_clock', 401, fn() => $verify( $this->sign( 'POST', array( 'offset' => '0' ), 'chunk', self::NOW + Verifier::MAX_SKEW + 1 ) ) );

		$this->assertRefused( 'zipline_remote_body', 400, fn() => $verify( $headers, body: 'chunk, changed' ) );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $headers, method: 'DELETE' ) );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $headers, query: array( 'offset' => '1' ) ) );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $headers, route: '/zipline/v1/remote/import' ) );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( array( 'X-Zipline-Nonce' => 'another-nonce-123' ) + $headers ) );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( array( 'X-Zipline-Timestamp' => (string) ( self::NOW + 1 ) ) + $headers ) );

		$forged = Signer::for_key( new ConnectionKey( self::API, $this->key->id, $replaced->secret ) )->sign_request( 'POST', self::ROUTE, array( 'offset' => '0' ), 'chunk', self::NOW );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $forged ) );

		// After all that, the genuine request still gets in once.
		$verify( $headers );
	}

	/**
	 * Failed attempts lock an address out for the rest of the window; requests
	 * without signatures do not count, other addresses are not affected, and
	 * correctly signed requests still get in (behind a proxy every client
	 * shares one address).
	 */
	public function test_failure_lockout(): void {
		$verify = fn( array $headers, string $client, int $now ): ConnectionKey => $this->verifier()->verify( 'GET', self::ROUTE, array(), $headers, '', $client, $now );
		$forged = array( 'X-Zipline-Signature' => str_repeat( 'a', 64 ) ) + $this->sign( 'GET' );

		for ( $i = 0; $i < 25; $i++ ) {
			$this->assertRefused( 'zipline_remote_unsigned', 401, fn() => $verify( array(), '198.51.100.1', self::NOW ) );
		}

		for ( $i = 0; $i < Verifier::FAILURE_LIMIT; $i++ ) {
			$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $forged, '198.51.100.1', self::NOW + $i ) );
		}

		$locked = $this->assertRefused( 'zipline_remote_locked', 429, fn() => $verify( $forged, '198.51.100.1', self::NOW + 20 ) );
		$this->assertSame( array( 'retry_after' => Verifier::FAILURE_WINDOW - 20 ), $locked->data );

		// A correctly signed request from the locked address gets in; replaying it does not.
		$genuine = $this->sign( 'GET', array(), '', self::NOW + 20 );
		$verify( $genuine, '198.51.100.1', self::NOW + 20 );
		$this->assertRefused( 'zipline_remote_locked', 429, fn() => $verify( $genuine, '198.51.100.1', self::NOW + 21 ) );

		$verify( $this->sign( 'GET', array(), '', self::NOW + 20 ), '198.51.100.2', self::NOW + 20 );
		$this->assertRefused( 'zipline_remote_signature', 401, fn() => $verify( $forged, '198.51.100.1', self::NOW + Verifier::FAILURE_WINDOW ) );
	}

	/**
	 * A key making far more requests than a transfer would is slowed down.
	 */
	public function test_request_limit(): void {
		$limiter = new RateLimiter( $this->dir . '/limits' );
		for ( $i = 0; $i < Verifier::REQUEST_LIMIT; $i++ ) {
			$this->assertSame( 0, $limiter->hit( 'key:' . $this->key->id, Verifier::REQUEST_LIMIT, Verifier::REQUEST_WINDOW, self::NOW ) );
		}

		$busy = $this->assertRefused( 'zipline_remote_busy', 429, fn() => $this->verifier()->verify( 'GET', self::ROUTE, array(), $this->sign( 'GET', array(), '', self::NOW + 5 ), '', '203.0.113.7', self::NOW + 5 ) );
		$this->assertSame( array( 'retry_after' => Verifier::REQUEST_WINDOW - 5 ), $busy->data );

		$this->verifier()->verify( 'GET', self::ROUTE, array(), $this->sign( 'GET', array(), '', self::NOW + 60 ), '', '203.0.113.7', self::NOW + 60 );
		$this->assertSame( 0, $limiter->wait( 'fail:203.0.113.7', Verifier::FAILURE_LIMIT, Verifier::FAILURE_WINDOW, self::NOW + 60 ), 'Being slowed down is not a failure.' );
	}

	/**
	 * Nonce folders are removed once their timestamps can no longer be accepted.
	 */
	public function test_replay_cache_sweep(): void {
		$cache = new ReplayCache( $this->dir . '/nonces', Verifier::MAX_SKEW );
		$slot  = fn( int $timestamp ): string => $this->dir . '/nonces/' . intdiv( $timestamp, ReplayCache::WINDOW );

		$this->assertTrue( $cache->remember( 'nonce-old-0000000', self::NOW - 400, self::NOW - 400 ) );
		$this->assertTrue( $cache->remember( 'nonce-now-0000000', self::NOW, self::NOW ) );
		$this->assertSame( array( $slot( self::NOW - 400 ), $slot( self::NOW ) ), glob( $this->dir . '/nonces/*' ), 'Timestamps up to NOW - 1 in the older folder are still accepted.' );

		$this->assertFalse( $cache->remember( 'nonce-now-0000000', self::NOW, self::NOW + 1 ) );
		$this->assertSame( array( $slot( self::NOW ) ), glob( $this->dir . '/nonces/*' ), 'No timestamp in the older folder can be accepted any more.' );

		$last = ( intdiv( self::NOW, ReplayCache::WINDOW ) + 1 ) * ReplayCache::WINDOW - 1 + Verifier::MAX_SKEW;
		$cache->sweep( $last );
		$this->assertCount( 1, glob( $this->dir . '/nonces/*' ), 'The newest timestamp in the folder is accepted until now.' );
		$cache->sweep( $last + 2 );
		$this->assertSame( array(), glob( $this->dir . '/nonces/*' ) );
	}

	/**
	 * Counters reset each window and old ones are deleted.
	 */
	public function test_rate_limiter(): void {
		$limiter = new RateLimiter( $this->dir . '/limits' );

		$this->assertSame( 0, $limiter->wait( 'b', 2, 60, self::NOW ) );
		$this->assertSame( 0, $limiter->hit( 'b', 2, 60, self::NOW ) );
		$this->assertSame( 0, $limiter->hit( 'b', 2, 60, self::NOW + 1 ) );
		$this->assertSame( 50, $limiter->wait( 'b', 2, 60, self::NOW + 10 ) );
		$this->assertSame( 50, $limiter->hit( 'b', 2, 60, self::NOW + 10 ) );
		$this->assertSame( 0, $limiter->wait( 'b', 2, 60, self::NOW + 60 ) );
		$this->assertSame( 0, $limiter->hit( 'b', 2, 60, self::NOW + 60 ) );

		$files = glob( $this->dir . '/limits/*.count' );
		$this->assertCount( 1, $files );
		$this->assertSame( hash( 'sha256', 'b' ) . '.count', basename( $files[0] ), 'Bucket names are hashed.' );

		touch( $files[0], self::NOW - RateLimiter::STALE - 1 );
		$limiter->sweep( self::NOW );
		$this->assertSame( array(), glob( $this->dir . '/limits/*.count' ) );
	}

	/**
	 * Signature headers for a request to self::ROUTE.
	 *
	 * @param string                $method Method.
	 * @param array<string, string> $query  Query.
	 * @param string                $body   Body.
	 * @param int                   $now    Signing time.
	 * @return array<string, string>
	 */
	private function sign( string $method, array $query = array(), string $body = '', int $now = self::NOW ): array {
		return Signer::for_key( $this->key )->sign_request( $method, self::ROUTE, $query, $body, $now );
	}

	/**
	 * A verifier over the test folder.
	 *
	 * @param ConnectionKey|null $key Site key (default: the test key).
	 */
	private function verifier( ?ConnectionKey $key = null ): Verifier {
		return new Verifier( $key ?? $this->key, new ReplayCache( $this->dir . '/nonces', Verifier::MAX_SKEW ), new RateLimiter( $this->dir . '/limits' ) );
	}

	/**
	 * Asserts a call is refused with a code and status.
	 *
	 * @param string   $error  Expected code.
	 * @param int      $status Expected HTTP status.
	 * @param callable $call   Call.
	 */
	private function assertRefused( string $error, int $status, callable $call ): RemoteException {
		try {
			$call();
		} catch ( RemoteException $e ) {
			$this->assertSame( array( $error, $status ), array( $e->error, $e->status ), $e->getMessage() );
			return $e;
		}

		$this->fail( "Expected {$error}." );
	}
}
