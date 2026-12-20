<?php
/**
 * Push and pull step: make sure the other site can take part.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Connections;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs first, before minutes of exporting: a handshake that proves the key
 * works and the clocks agree, then the checks that would otherwise only
 * fail at the end. The other site must not be this site, must be a single
 * site, must be able to store an archive (it receives one in a push and
 * writes one in a pull), and must not be busy with a job.
 */
final class ConnectRemote extends RemoteStep {

	public const NAME = 'connect';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Shakes hands.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the other site cannot take this one.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$client = $this->client( $job );
		$hello  = $client->handshake();
		$site   = (array) ( $hello['site'] ?? array() );
		$home   = (string) ( $site['home'] ?? '' );
		$engine = (array) ( $hello['engine'] ?? array() );
		$limits = (array) ( $hello['limits'] ?? array() );
		$busy   = $hello['job'] ?? null;

		if ( untrailingslashit( $home ) === untrailingslashit( home_url() ) ) {
			throw new FatalStepException( 'This connection points at this site itself. Add the key of the other site.' );
		}

		if ( ! empty( $hello['multisite'] ) ) {
			throw new FatalStepException( sprintf( '%s is a multisite network; Zipline 1.0 moves single sites only.', $home ) );
		}

		if ( empty( $hello['storage']['ready'] ) ) {
			throw new FatalStepException( sprintf( 'Zipline on %s cannot create its storage folder. Make wp-content writable there.', $home ) );
		}

		if ( is_array( $busy ) ) {
			throw new FatalStepException( sprintf( '%s is busy with another %s (%s). Wait for it to finish, or cancel it there.', $home, (string) ( $busy['type'] ?? 'job' ), (string) ( $busy['id'] ?? '' ) ) );
		}

		Connections::touch( (string) $job->option( 'connection', '' ), $hello );

		foreach ( (array) ( $hello['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && 'warning' === ( $check['level'] ?? '' ) && is_string( $check['message'] ?? null ) ) {
				$log->warning( sprintf( 'On %s: %s', $home, $check['message'] ) );
			}
		}

		if ( ! str_starts_with( strtolower( $client->key()->api ), 'https://' ) ) {
			$log->warning( sprintf( 'The connection to %s is not encrypted (http). Requests are signed, so they cannot be changed or replayed, but the site’s data can be read on the way.', $home ) );
		}

		$job->set_state(
			self::NAME,
			array(
				'home'           => $home,
				'name'           => (string) ( $site['name'] ?? '' ),
				'engine'         => (string) ( $engine['label'] ?? '' ),
				'zipline'        => (string) ( $hello['zipline'] ?? '' ),
				'upload_chunk'   => max( 65536, (int) ( $limits['upload_chunk'] ?? 1048576 ) ),
				'download_chunk' => max( 65536, (int) ( $limits['download_chunk'] ?? 1048576 ) ),
				'slice_seconds'  => max( 1, (int) ( $limits['slice_seconds'] ?? 15 ) ),
				'free'           => isset( $hello['storage']['free'] ) ? (int) $hello['storage']['free'] : null,
				'offset'         => $client->offset(),
			)
		);

		$log->info( sprintf( 'Connected to %s (%s, WordPress %s, Zipline %s).', $home, (string) ( $engine['label'] ?? '?' ), (string) ( $hello['wordpress'] ?? '?' ), (string) ( $hello['zipline'] ?? '?' ) ) );

		return StepResult::done( sprintf( 'Connected to %s.', $home ) );
	}
}
