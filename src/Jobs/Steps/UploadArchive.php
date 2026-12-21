<?php
/**
 * Push step: send the archive to the other site.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Client;
use Zipline\Remote\RemoteException;
use Zipline\Rest\UploadsController;
use Zipline\Support\Bytes;
use Zipline\Support\Limits;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread

/**
 * Sends the archive in chunks the other site can take, each signed and
 * with its SHA-256, saving the offset after every chunk so a stopped push
 * carries on where it was.
 *
 * - The other site says where it really is when an offset is wrong (409);
 *   the step continues from there.
 * - A chunk damaged on the way (422) is sent again.
 * - A chunk refused as too large (413, from PHP or a proxy) is halved.
 * - An upload the other site no longer has (it expired) starts over; when
 *   that happens after the last chunk, whose answer was lost, the finished
 *   archive is found there instead.
 *
 * @phpstan-type State array{upload: string|null, offset: int, size: int, chunk: int, archive: string|null}
 */
final class UploadArchive extends RemoteStep {

	public const NAME = 'upload';

	/**
	 * Smallest chunk before giving up on halving.
	 */
	private const MIN_CHUNK = 65536;

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Sends chunks until the archive is there or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the archive cannot be read; a RemoteException from the other site passes through.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$path   = self::archive( $job );
		$name   = basename( $path );
		$client = $this->client( $job );
		$state  = $this->state( $job, $path );
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: archive file name. */
					__( 'The archive %s cannot be read.', 'zipline' ),
					$name
				)
			);
		}

		try {
			if ( null === $state['upload'] ) {
				$started         = $client->call(
					'POST',
					'/remote/uploads',
					array(),
					array(
						'name' => $name,
						'size' => $state['size'],
					)
				);
				$state['upload'] = (string) ( $started['id'] ?? '' );
				$state['offset'] = (int) ( $started['offset'] ?? 0 );
				$state['chunk']  = min( $state['chunk'], max( self::MIN_CHUNK, (int) ( $started['chunkSize'] ?? $state['chunk'] ) ) );
				$job->set_state( self::NAME, $state );
				$log->info(
					sprintf(
						/* translators: 1: archive file name, 2: archive size, such as 2.1 GB, 3: largest chunk size, such as 1.0 MB. */
						__( 'Sending %1$s (%2$s) in chunks of up to %3$s.', 'zipline' ),
						$name,
						Bytes::format( $state['size'] ),
						Bytes::format( $state['chunk'] )
					)
				);
			}

			do {
				$state = $this->send_chunk( $client, $handle, $state, $name, $log );
				$job->set_state( self::NAME, $state );
			} while ( null === $state['archive'] && Limits::within( $deadline ) );
		} finally {
			fclose( $handle );
			self::keep_clock( $job, $client );
		}

		if ( null === $state['archive'] ) {
			return StepResult::more(
				$this->progress( $job ),
				sprintf(
					/* translators: 1: the other site's address, 2: size sent so far, such as 12.3 MB, 3: archive size. */
					__( 'Sending the archive to %1$s: %2$s of %3$s', 'zipline' ),
					self::remote_name( $job ),
					Bytes::format( $state['offset'] ),
					Bytes::format( $state['size'] )
				)
			);
		}

		return StepResult::done(
			sprintf(
				/* translators: 1: archive size, such as 53.0 MB, 2: the other site's address. */
				__( 'Sent %1$s to %2$s.', 'zipline' ),
				Bytes::format( $state['size'] ),
				self::remote_name( $job )
			)
		);
	}

	/**
	 * Share of the archive sent.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		$state = $job->state( self::NAME ) ?? array();
		$size  = (int) ( $state['size'] ?? 0 );

		return $size > 0 ? min( 1.0, (int) ( $state['offset'] ?? 0 ) / $size ) : 0.0;
	}

	/**
	 * Abandons an unfinished upload on the other site.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$state = $job->state( self::NAME );

		if ( null === $state || null !== ( $state['archive'] ?? null ) || ! is_string( $state['upload'] ?? null ) || '' === $state['upload'] ) {
			return;
		}

		try {
			$this->client( $job )->call( 'DELETE', '/remote/uploads/' . $state['upload'], array(), null, 15 );
		} catch ( \Throwable $e ) {
			$log->warning(
				sprintf(
					/* translators: 1: the other site's address, 2: what went wrong. */
					__( 'Could not remove the unfinished upload on %1$s: %2$s', 'zipline' ),
					self::remote_name( $job ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Sends one chunk and reads where the other site stands.
	 *
	 * @param Client   $client Client.
	 * @param resource $handle Archive, open for reading.
	 * @param array    $state  Upload state.
	 * @param string   $name   Archive name.
	 * @param Logger   $log    Log.
	 * @phpstan-param State $state
	 * @phpstan-return State
	 * @throws FatalStepException When the archive cannot be read; a RemoteException from the other site passes through.
	 */
	private function send_chunk( Client $client, $handle, array $state, string $name, Logger $log ): array {
		$length = min( $state['chunk'], $state['size'] - $state['offset'] );

		fseek( $handle, $state['offset'] );
		$bytes = (string) fread( $handle, max( 1, $length ) );

		if ( strlen( $bytes ) !== $length ) {
			throw new FatalStepException(
				sprintf(
					/* translators: %s: archive file name. */
					__( 'The archive %s changed or could not be read while it was being sent.', 'zipline' ),
					$name
				)
			);
		}

		try {
			$answer = $client->request(
				'POST',
				'/remote/uploads/' . $state['upload'],
				array( 'offset' => $state['offset'] ),
				$bytes,
				array( UploadsController::CHECKSUM_HEADER => hash( 'sha256', $bytes ) ),
				120
			);
		} catch ( RemoteException $e ) {
			return $this->recover( $client, $state, $length, $name, $e, $log );
		}

		$data = json_decode( $answer['body'], true );

		$state['offset']  = is_array( $data ) ? (int) ( $data['offset'] ?? $state['offset'] ) : $state['offset'];
		$state['archive'] = is_array( $data ) && is_string( $data['archive'] ?? null ) ? $data['archive'] : null;

		return $state;
	}

	/**
	 * Gets an upload back on track after a refused chunk, or rethrows.
	 *
	 * @param Client          $client Client.
	 * @param array           $state  Upload state.
	 * @param int             $length Length of the refused chunk.
	 * @param string          $name   Archive name.
	 * @param RemoteException $e      The refusal.
	 * @param Logger          $log    Log.
	 * @phpstan-param State $state
	 * @phpstan-return State
	 * @throws RemoteException When this refusal cannot be recovered from here.
	 */
	private function recover( Client $client, array $state, int $length, string $name, RemoteException $e, Logger $log ): array {
		$offset = $e->data['offset'] ?? null;

		if ( 'zipline_upload_offset' === $e->error && is_int( $offset ) ) {
			$log->info(
				sprintf(
					/* translators: %s: size received so far, such as 12.3 MB. */
					__( 'The other site has %s; carrying on from there.', 'zipline' ),
					Bytes::format( $offset )
				)
			);
			$state['offset'] = $offset;
			return $state;
		}

		if ( 'zipline_upload_checksum' === $e->error ) {
			$log->warning( __( 'A chunk was damaged on the way; sending it again.', 'zipline' ) );
			return $state;
		}

		if ( 413 === $e->status && $state['chunk'] > self::MIN_CHUNK ) {
			$state['chunk'] = max( self::MIN_CHUNK, intdiv( $state['chunk'], 2 ) );
			$log->warning(
				sprintf(
					/* translators: %s: new chunk size, such as 512 KB. */
					__( 'The other site (or a proxy in front of it) refused a chunk as too large; sending %s at a time.', 'zipline' ),
					Bytes::format( $state['chunk'] )
				)
			);
			return $state;
		}

		if ( 'zipline_upload_not_found' === $e->error ) {
			// The last chunk may have arrived and only the answer got lost.
			if ( $state['offset'] + $length === $state['size'] ) {
				try {
					$there = $client->call( 'GET', '/remote/archives/' . rawurlencode( $name ) );

					if ( (int) ( $there['size'] ?? -1 ) === $state['size'] ) {
						$state['offset']  = $state['size'];
						$state['archive'] = $name;
						return $state;
					}
				} catch ( RemoteException $missing ) {
					unset( $missing ); // Not there: start over below.
				}
			}

			$log->warning( __( 'The other site no longer has this upload (it may have expired); starting it again.', 'zipline' ) );
			$state['upload'] = null;
			$state['offset'] = 0;

			$started         = $client->call(
				'POST',
				'/remote/uploads',
				array(),
				array(
					'name' => $name,
					'size' => $state['size'],
				)
			);
			$state['upload'] = (string) ( $started['id'] ?? '' );

			return $state;
		}

		throw $e;
	}

	/**
	 * The upload state, started fresh on the first run.
	 *
	 * @param Job    $job  Job.
	 * @param string $path Archive.
	 * @phpstan-return State
	 */
	private function state( Job $job, string $path ): array {
		$state   = $job->state( self::NAME );
		$connect = $job->state( ConnectRemote::NAME ) ?? array();

		if ( null !== $state ) {
			return array(
				'upload'  => is_string( $state['upload'] ?? null ) && '' !== $state['upload'] ? $state['upload'] : null,
				'offset'  => (int) ( $state['offset'] ?? 0 ),
				'size'    => (int) ( $state['size'] ?? 0 ),
				'chunk'   => max( self::MIN_CHUNK, (int) ( $state['chunk'] ?? self::MIN_CHUNK ) ),
				'archive' => is_string( $state['archive'] ?? null ) ? $state['archive'] : null,
			);
		}

		return array(
			'upload'  => null,
			'offset'  => 0,
			'size'    => (int) filesize( $path ),
			'chunk'   => max( self::MIN_CHUNK, (int) ( $connect['upload_chunk'] ?? 1048576 ) ),
			'archive' => null,
		);
	}

	/**
	 * The finished archive to send.
	 *
	 * @param Job $job Job.
	 * @throws FatalStepException When the export has not finished.
	 */
	public static function archive( Job $job ): string {
		$path = (string) ( $job->state( WriteManifest::NAME )['archive'] ?? '' );

		if ( '' === $path || ! is_file( $path ) ) {
			throw new FatalStepException( __( 'The archive to send is missing. Start the push again.', 'zipline' ) );
		}

		return $path;
	}
}
