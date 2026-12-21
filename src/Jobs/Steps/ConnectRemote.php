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
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Connections;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Runs first, before minutes of exporting: a handshake that proves the key
 * works and the clocks agree, then the checks that would otherwise only
 * fail at the end. The other site must not be this site, must be a single
 * site, must be able to store an archive (it receives one in a push and
 * writes one in a pull), and must not be busy with a job.
 */
final class ConnectRemote extends RemoteStep {

	/**
	 * Largest chunk to send or fetch in one request, whatever the other site
	 * says (Zipline sites never ask for more than 8 MB).
	 */
	public const MAX_CHUNK = 8388608;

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
			throw new FatalStepException( __( 'This connection points at this site itself. Add the key of the other site.', 'zipline' ) );
		}

		if ( ! empty( $hello['multisite'] ) ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: the other site's address. */
					__( '%s is a multisite network; Zipline 1.0 moves single sites only.', 'zipline' ),
					$home
				)
			);
		}

		if ( empty( $hello['storage']['ready'] ) ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: the other site's address. */
					__( 'Zipline on %s cannot create its storage folder. Make wp-content writable there.', 'zipline' ),
					$home
				)
			);
		}

		if ( is_array( $busy ) ) {
			$type = (string) ( $busy['type'] ?? '' );

			throw new FatalStepException(
				'' !== $type
					? sprintf(
						/* translators: 1: the other site's address, 2: job type, such as export or import, 3: job ID. */
						__( '%1$s is busy with another %2$s (%3$s). Wait for it to finish, or cancel it there.', 'zipline' ),
						$home,
						Pipelines::label( $type ),
						(string) ( $busy['id'] ?? '' )
					)
					: sprintf(
						/* translators: 1: the other site's address, 2: job ID. */
						__( '%1$s is busy with another job (%2$s). Wait for it to finish, or cancel it there.', 'zipline' ),
						$home,
						(string) ( $busy['id'] ?? '' )
					)
			);
		}

		Connections::touch( (string) $job->option( 'connection', '' ), $hello );

		foreach ( (array) ( $hello['checks'] ?? array() ) as $check ) {
			if ( is_array( $check ) && 'warning' === ( $check['level'] ?? '' ) && is_string( $check['message'] ?? null ) ) {
				$log->warning(
					sprintf(
						/* translators: 1: the other site's address, 2: a message from or about that site, a full sentence. */
						__( 'On %1$s: %2$s', 'zipline' ),
						$home,
						$check['message']
					)
				);
			}
		}

		if ( ! str_starts_with( strtolower( $client->key()->api ), 'https://' ) ) {
			$log->warning(
				sprintf(
					/* translators: %s: the other site's address. */
					__( 'The connection to %s is not encrypted (http). Requests are signed, so they cannot be changed or replayed, but the site’s data can be read on the way.', 'zipline' ),
					$home
				)
			);
		}

		$job->set_state(
			self::NAME,
			array(
				'home'           => $home,
				'name'           => (string) ( $site['name'] ?? '' ),
				'engine'         => (string) ( $engine['label'] ?? '' ),
				'zipline'        => (string) ( $hello['zipline'] ?? '' ),
				// Within what any Zipline site asks for: a site that claimed more
				// could make this one read a whole archive into memory at once.
				'upload_chunk'   => min( self::MAX_CHUNK, max( 65536, (int) ( $limits['upload_chunk'] ?? 1048576 ) ) ),
				'download_chunk' => min( self::MAX_CHUNK, max( 65536, (int) ( $limits['download_chunk'] ?? 1048576 ) ) ),
				'slice_seconds'  => max( 1, (int) ( $limits['slice_seconds'] ?? 15 ) ),
				'free'           => isset( $hello['storage']['free'] ) ? (int) $hello['storage']['free'] : null,
				'offset'         => $client->offset(),
			)
		);

		$log->info(
			sprintf(
				/* translators: 1: the other site's address, 2: database engine and version, such as MySQL 8.0, 3: WordPress version, 4: Zipline version. */
				__( 'Connected to %1$s (%2$s, WordPress %3$s, Zipline %4$s).', 'zipline' ),
				$home,
				(string) ( $engine['label'] ?? '?' ),
				(string) ( $hello['wordpress'] ?? '?' ),
				(string) ( $hello['zipline'] ?? '?' )
			)
		);

		return StepResult::done(
			sprintf(
				/* translators: %s: the other site's address. */
				__( 'Connected to %s.', 'zipline' ),
				$home
			)
		);
	}
}
