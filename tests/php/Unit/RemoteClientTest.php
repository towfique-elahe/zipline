<?php
/**
 * Tests for the remote client, connections and riding out lost contact.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\StepResult;
use Zipline\Jobs\Steps\RemoteStep;
use Zipline\Remote\Client;
use Zipline\Remote\ConnectionKey;
use Zipline\Remote\Connections;
use Zipline\Remote\RemoteException;
use Zipline\Support\Logger;
use Zipline\Tests\Support\FakeRemoteSite;
use Zipline\Tests\Support\ScriptedRemoteStep;

/**
 * Client, Connections and RemoteStep.
 */
final class RemoteClientTest extends TestCase {

	/**
	 * Temporary folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * The other site's key.
	 *
	 * @var ConnectionKey
	 */
	private ConnectionKey $key;

	/**
	 * The other site.
	 *
	 * @var FakeRemoteSite
	 */
	private FakeRemoteSite $site;

	/**
	 * Sets up a key and a pretend site.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zipline-client-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir . '/jobs', 0755, true );
		$this->key  = ConnectionKey::generate( 'https://remote.test/wp-json/zipline/v1' );
		$this->site = new FakeRemoteSite( $this->key, $this->dir );

		$this->site->routes['POST /remote/handshake'] = static fn(): array => array(
			200,
			array(
				'protocol' => 1,
				'zipline'  => '0.1.0',
				'site'     => array(
					'name' => 'Remote',
					'home' => 'https://remote.test',
				),
				'engine'   => array( 'label' => 'MariaDB 11.4' ),
			),
		);
		$this->site->routes['POST /remote/echo']      = static fn( array $query, string $body ): array => array(
			201,
			array(
				'query' => $query,
				'body'  => $body,
			),
		);

		$GLOBALS['zipline_test_options'] = array();
	}

	/**
	 * Removes the temporary folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $this->dir );
		$GLOBALS['zipline_test_options'] = array();
	}

	/**
	 * Routes go under /wp-json/ or into ?rest_route=, as the key's address has it.
	 */
	public function test_urls(): void {
		$pretty = new Client( $this->key );
		$this->assertSame( 'https://remote.test/index.php?rest_route=%2Fzipline%2Fv1%2Fremote%2Fjobs%2Fx%2Ftick&seconds=5', $pretty->url( '/zipline/v1/remote/jobs/x/tick', array( 'seconds' => 5 ) ) );

		$blog = new Client( new ConnectionKey( 'https://example.com/blog/api/zipline/v1/', $this->key->id, $this->key->secret ) );
		$this->assertSame( 'https://example.com/blog/index.php?rest_route=%2Fzipline%2Fv1%2Fremote%2Fhandshake', $blog->url( '/zipline/v1/remote/handshake' ) );

		$plain = new Client( new ConnectionKey( 'http://localhost:8881/index.php?rest_route=/zipline/v1', $this->key->id, $this->key->secret ) );
		$this->assertSame( 'http://localhost:8881/index.php?rest_route=%2Fzipline%2Fv1%2Fremote%2Fhandshake', $plain->url( '/zipline/v1/remote/handshake' ) );
		$this->assertSame( 'http://localhost:8881/index.php?rest_route=%2Fzipline%2Fv1%2Fremote%2Fuploads%2Fab&offset=0', $plain->url( '/zipline/v1/remote/uploads/ab', array( 'offset' => 0 ) ) );
	}

	/**
	 * A genuine answer comes back, through either address form, and the
	 * request the site saw was signed for exactly what was sent.
	 */
	public function test_signed_round_trip(): void {
		$client = new Client( $this->key, 0, $this->site );

		$this->assertSame( 'Remote', $client->handshake()['site']['name'] );

		$answer = $client->call( 'POST', '/remote/echo', array( 'offset' => 7 ), array( 'a' => 'ü' ) );
		$this->assertSame( '7', $answer['query']['offset'] );
		$this->assertSame( '{"a":"\u00fc"}', $answer['body'] );

		$plain        = new ConnectionKey( 'http://remote.test/?rest_route=/zipline/v1', $this->key->id, $this->key->secret );
		$site         = new FakeRemoteSite( $plain, $this->dir );
		$site->routes = $this->site->routes;
		$answer       = ( new Client( $plain, 0, $site ) )->call( 'POST', '/remote/echo', array( 'offset' => 7 ) );
		$this->assertSame( '7', $answer['query']['offset'] );
		$this->assertStringContainsString( 'rest_route=', $site->requests[0]['url'] );
	}

	/**
	 * An answer without the site's signature for this request is never
	 * taken as success, even with a good status.
	 */
	public function test_forged_answers_are_refused(): void {
		$client = new Client( $this->key, 0, $this->site );

		$this->site->intercept = array(
			'status'  => 200,
			'body'    => '{"protocol":1}',
			'headers' => array(),
		);
		$e                     = $this->refused( fn() => $client->handshake() );
		$this->assertSame( 'zipline_remote_unsigned_answer', $e->error );

		$this->site->intercept = array(
			'status'  => 200,
			'body'    => '{"protocol":1}',
			'headers' => array( 'x-zipline-signature' => str_repeat( 'a', 64 ) ),
		);
		$this->assertSame( 'zipline_remote_unsigned_answer', $this->refused( fn() => $client->handshake() )->error );
	}

	/**
	 * What the other side's refusals and the things in between look like.
	 */
	public function test_failures_explain_themselves(): void {
		$client = new Client( $this->key, 0, $this->site );

		$other = new Client( ConnectionKey::generate( $this->key->api ), 0, $this->site );
		$e     = $this->refused( fn() => $other->handshake() );
		$this->assertSame( array( 'zipline_remote_unknown_key', 401, true, false ), array( $e->error, $e->status, $e->data['unverified'] ?? null, $e->retryable() ) );
		$this->assertSame( 'remote.test has a new connection key. Copy it from its Connections screen and add it here again.', $e->getMessage() );

		$local = new Client( new ConnectionKey( 'http://127.0.0.1:8893/index.php?rest_route=/zipline/v1', $this->key->id, ConnectionKey::generate( $this->key->api )->secret ), 0, $this->site );
		$this->assertStringStartsWith( '127.0.0.1:8893 did not accept', $this->refused( fn() => $local->handshake() )->getMessage(), 'The host keeps its port.' );

		$e = $this->refused( fn() => $client->call( 'GET', '/remote/nothing' ) );
		$this->assertSame( array( 'zipline_remote_missing', 404 ), array( $e->error, $e->status ) );

		$this->site->intercept = array(
			'status'  => 403,
			'body'    => '<html><body><h1>Access denied</h1> by the firewall</body></html>',
			'headers' => array(),
		);
		$e                     = $this->refused( fn() => $client->handshake() );
		$this->assertSame( array( 'zipline_remote_unexpected', 403, false ), array( $e->error, $e->status, $e->retryable() ) );
		$this->assertStringContainsString( 'Access denied', $e->data['body'] );

		$this->site->intercept = array(
			'status'  => 503,
			'body'    => 'Service Unavailable',
			'headers' => array(),
		);
		$this->assertTrue( $this->refused( fn() => $client->handshake() )->retryable() );

		$this->site->intercept = array(
			'status'  => 301,
			'body'    => '',
			'headers' => array( 'location' => 'https://www.remote.test/wp-json/zipline/v1/remote/handshake' ),
		);
		$e                     = $this->refused( fn() => $client->handshake() );
		$this->assertSame( 'zipline_remote_moved', $e->error );
		$this->assertStringContainsString( 'https://www.remote.test/', $e->getMessage() );

		$down = new Client(
			$this->key,
			0,
			static function (): array {
				throw new RemoteException( 'zipline_remote_unreachable', 'Could not reach remote.test: timed out', 0 );
			}
		);
		$this->assertTrue( $this->refused( fn() => $down->handshake() )->retryable() );

		$this->site->intercept                        = null;
		$this->site->routes['POST /remote/handshake'] = static fn(): array => array(
			200,
			array(
				'protocol' => 2,
				'zipline'  => '2.0.0',
			),
		);
		$e = $this->refused( fn() => $client->handshake() );
		$this->assertSame( 'zipline_remote_protocol', $e->error );
		$this->assertStringContainsString( '2.0.0', $e->getMessage() );
	}

	/**
	 * When the clocks differ, the client takes the other site's time and
	 * keeps using it; a bogus time is not believed.
	 */
	public function test_clock_difference_is_learned(): void {
		$this->site->skew = 3600;
		$client           = new Client( $this->key, 0, $this->site );

		$this->assertSame( 'Remote', $client->handshake()['site']['name'] );
		$this->assertEqualsWithDelta( 3600, $client->offset(), 2 );
		$this->assertCount( 2, $this->site->requests );

		$client->handshake();
		$this->assertCount( 3, $this->site->requests, 'No second clock error.' );

		$this->site->skew = 30 * 86400;
		$this->assertSame( 'zipline_remote_clock', $this->refused( fn() => ( new Client( $this->key, 0, $this->site ) )->handshake() )->error );
	}

	/**
	 * A clock refusal that is not signed could come from anyone on the way,
	 * to have requests signed for a later time and replayed then: the
	 * client reports it and keeps its own clock.
	 */
	public function test_unsigned_clock_is_not_believed(): void {
		$this->site->skew              = 3600;
		$this->site->unsigned_refusals = true;
		$client                        = new Client( $this->key, 0, $this->site );

		$this->assertSame( 'zipline_remote_clock', $this->refused( fn() => $client->handshake() )->error );
		$this->assertSame( 0, $client->offset() );
		$this->assertCount( 1, $this->site->requests, 'No second request with the forged time.' );
	}

	/**
	 * Which failures are worth waiting out.
	 */
	public function test_retryable(): void {
		$cases = array(
			array( 0, 'zipline_remote_unreachable', true ),
			array( 500, 'zipline_job_error', true ),
			array( 502, 'zipline_remote_unexpected', true ),
			array( 507, 'zipline_upload_disk', false ),
			array( 429, 'zipline_remote_busy', true ),
			array( 409, 'zipline_job_busy', true ),
			array( 409, 'zipline_job_active', false ),
			array( 401, 'zipline_remote_signature', false ),
			array( 400, 'zipline_confirm_required', false ),
		);

		foreach ( $cases as [ $status, $code, $expected ] ) {
			$this->assertSame( $expected, ( new RemoteException( $code, '', $status ) )->retryable(), "{$code} {$status}" );
		}
	}

	/**
	 * Connections keep keys out of what they show, and a new key for the
	 * same site replaces the old one.
	 */
	public function test_connections(): void {
		$hello = array(
			'zipline' => '0.1.0',
			'site'    => array(
				'name' => 'Remote',
				'home' => 'https://remote.test',
			),
			'engine'  => array( 'label' => 'MariaDB 11.4' ),
		);

		$first = Connections::save( $this->key, $hello );
		$this->assertMatchesRegularExpression( Connections::ID_PATTERN, $first['id'] );
		$this->assertEquals( $this->key, Connections::key( $first['id'] ) );

		$shown = Connections::present( $first );
		$this->assertSame( array( 'Remote', true, 'MariaDB 11.4' ), array( $shown['label'], $shown['secure'], $shown['site']['engine'] ) );
		$this->assertStringNotContainsString( $this->key->secret, (string) json_encode( $shown ) );

		$replaced = ConnectionKey::generate( $this->key->api );
		$second   = Connections::save( $replaced, $hello, 'Live shop' );
		$this->assertSame( $first['id'], $second['id'] );
		$this->assertCount( 1, Connections::all() );
		$this->assertSame( 'Live shop', Connections::present( $second )['label'] );
		$this->assertEquals( $replaced, Connections::key( $first['id'] ) );

		$GLOBALS['zipline_test_options'][ Connections::OPTION ]['zzz'] = array( 'key' => 'junk' );
		$this->assertCount( 1, Connections::all(), 'Malformed entries are ignored.' );

		$this->assertTrue( Connections::remove( $first['id'] ) );
		$this->assertFalse( Connections::remove( $first['id'] ) );
		$this->assertNull( Connections::key( $first['id'] ) );
	}

	/**
	 * Lost contact is waited out with growing pauses (or the other site's
	 * Retry-After), the wait clears once contact is back, and only lasting
	 * silence or a final refusal fails the job.
	 */
	public function test_remote_step_waits_out_lost_contact(): void {
		$step    = new ScriptedRemoteStep( new JobStore( $this->dir . '/jobs' ) );
		$log     = new Logger( $this->dir . '/log.txt' );
		[ $job ] = Job::create( 'push', array( 'scripted' ) );

		$down         = new RemoteException( 'zipline_remote_unreachable', 'Could not reach remote.test: timed out', 0 );
		$step->script = array( $down, $down, new RemoteException( 'zipline_remote_busy', 'Too many requests.', 429, array( 'retry_after' => 45 ) ), StepResult::more( 0.5, 'Sending' ) );

		$result = $step->run( $job, microtime( true ) + 5, $log );
		$wait   = (array) $job->state( RemoteStep::WAIT );
		$this->assertFalse( $result->done );
		$this->assertStringContainsString( 'Trying again in 2 s', $result->message );
		$this->assertSame( 1, $wait['attempts'] );

		// Still waiting: a run that cannot wait it out waits until its deadline, then returns.
		$started = microtime( true );
		$step->run( $job, microtime( true ) + 0.5, $log );
		$waited = microtime( true ) - $started;
		$this->assertGreaterThanOrEqual( 0.45, $waited, 'Used its slice up.' );
		$this->assertLessThan( 1.5, $waited, 'Stopped at its deadline, not after the whole 2 s pause.' );
		$this->assertCount( 3, $step->script, 'Nothing was tried.' );

		$job->set_state( RemoteStep::WAIT, array( 'until' => microtime( true ) ) + $wait );
		$this->assertStringContainsString( 'Trying again in 4 s', $step->run( $job, microtime( true ) + 5, $log )->message );

		$job->set_state( RemoteStep::WAIT, array( 'until' => microtime( true ) ) + (array) $job->state( RemoteStep::WAIT ) );
		$this->assertStringContainsString( 'Trying again in 45 s', $step->run( $job, microtime( true ) + 5, $log )->message, 'Retry-After wins.' );

		$job->set_state( RemoteStep::WAIT, array( 'until' => microtime( true ) ) + (array) $job->state( RemoteStep::WAIT ) );
		$this->assertSame( 'Sending', $step->run( $job, microtime( true ) + 5, $log )->message );
		$this->assertSame( array(), $job->state( RemoteStep::WAIT ), 'Back in touch.' );

		// Silence for longer than MAX_OUTAGE fails the job.
		$job->set_state(
			RemoteStep::WAIT,
			array(
				'since'    => time() - RemoteStep::MAX_OUTAGE,
				'attempts' => 9,
			)
		);
		$step->script = array( $down );
		$this->assertStringContainsString( 'Lost contact with the other site for more than 10 minutes', $this->fatal( fn() => $step->run( $job, microtime( true ) + 5, $log ) ) );

		// A refusal that waiting cannot fix fails it at once.
		$job->set_state( RemoteStep::WAIT, array() );
		$step->script = array( new RemoteException( 'zipline_upload_disk', 'Only 1 GB of disk space is free there.', 507 ) );
		$this->assertSame( 'Only 1 GB of disk space is free there.', $this->fatal( fn() => $step->run( $job, microtime( true ) + 5, $log ) ) );
	}

	/**
	 * A pull checks the other site, has it export, downloads, then runs
	 * every import step; its result reports both halves.
	 */
	public function test_pull_pipeline(): void {
		$steps = Pipelines::steps_for( Pipelines::PULL );

		$this->assertSame( array( 'connect', 'remote_export', 'download' ), array_slice( $steps, 0, 3 ) );
		$this->assertSame( Pipelines::steps_for( Pipelines::IMPORT ), array_slice( $steps, 3, -1 ) );
		$this->assertSame( 'finish_pull', end( $steps ) );

		[ $job ] = Job::create(
			Pipelines::PULL,
			$steps,
			array(
				'connection' => 'ab12cd34',
				'archive'    => '/tmp/pull-remote.test-1.zipline',
			)
		);
		$job->set_state(
			'connect',
			array(
				'home'   => 'https://remote.test',
				'name'   => 'Remote',
				'engine' => 'MariaDB 11.4',
			)
		);
		$job->set_state(
			'remote_export',
			array(
				'job'    => 'export-20261220-abcdef',
				'status' => 'done',
				'result' => array(
					'archive' => array(
						'name' => 'remote.zipline',
						'size' => 5000,
					),
				),
			)
		);
		$job->set_state(
			'download',
			array(
				'offset' => 2000,
				'size'   => 5000,
			)
		);

		$result = Pipelines::result( $job );
		$this->assertSame( array( 'https://remote.test', 'export-20261220-abcdef', 2000, 5000, 'pull-remote.test-1.zipline', false, null ), array( $result['remote']['home'], $result['remoteJob'], $result['downloaded'], $result['size'], $result['archive'], $result['swapped'], $result['backup'] ) );
	}

	/**
	 * Asserts a call throws a RemoteException and returns it.
	 *
	 * @param callable $call Call.
	 */
	private function refused( callable $call ): RemoteException {
		try {
			$call();
		} catch ( RemoteException $e ) {
			return $e;
		}

		$this->fail( 'Expected a RemoteException.' );
	}

	/**
	 * Asserts a call fails the job and returns the reason.
	 *
	 * @param callable $call Call.
	 */
	private function fatal( callable $call ): string {
		try {
			$call();
		} catch ( FatalStepException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'Expected a FatalStepException.' );
	}
}
