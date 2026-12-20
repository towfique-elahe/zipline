<?php
/**
 * Pull step: download the other site's archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Archive\Reader;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Remote\Client;
use Zipline\Remote\RemoteException;
use Zipline\Support\Bytes;
use Zipline\Support\Limits;
use Zipline\Support\Logger;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads the archive in signed chunks into "<archive>.part" (a name the
 * archive list ignores, so a half-downloaded file can never be imported),
 * saving the offset after every chunk. A stopped pull carries on where it
 * was: the file is first cut back to the saved offset, in case a chunk was
 * written but not recorded.
 *
 * Once complete, the archive must read back whole (its manifest and footer)
 * before it gets its real name, which is the path the import steps read
 * (option "archive"). Then the copy on the other site is deleted.
 *
 * @phpstan-type State array{offset: int, size: int, chunk: int, done: bool, removed: bool}
 */
final class DownloadArchive extends RemoteStep {

	public const NAME = 'download';

	/**
	 * Smallest chunk asked for.
	 */
	private const MIN_CHUNK = 262144;

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Downloads chunks until the archive is here or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the archive cannot be stored or arrives broken; a RemoteException from the other site passes through.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$remote = RemoteExport::archive( $job );
		$path   = (string) $job->option( 'archive', '' );
		$where  = self::remote_name( $job );

		if ( null === $remote || '' === $path ) {
			throw new FatalStepException( 'There is no archive to download. Start the pull again.' );
		}

		$client = $this->client( $job );
		$state  = $this->state( $job, $remote, $log );

		try {
			if ( ! $state['done'] ) {
				$state = $this->fetch( $job, $client, $remote['name'], $path, $state, $deadline );
			}

			if ( $state['done'] && ! $state['removed'] ) {
				$state['removed'] = $this->remove_remote( $client, $remote['name'], $where, $log );
				$job->set_state( self::NAME, $state );
			}
		} finally {
			self::keep_clock( $job, $client );
		}

		if ( ! $state['done'] ) {
			return StepResult::more( $this->progress( $job ), sprintf( 'Downloading from %s: %s of %s', $where, Bytes::format( $state['offset'] ), Bytes::format( $state['size'] ) ) );
		}

		return StepResult::done( sprintf( 'Downloaded %s from %s.', Bytes::format( $state['size'] ), $where ) );
	}

	/**
	 * Share of the archive downloaded.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		$state = $job->state( self::NAME ) ?? array();
		$size  = (int) ( $state['size'] ?? 0 );

		return $size > 0 ? min( 1.0, (int) ( $state['offset'] ?? 0 ) / $size ) : 0.0;
	}

	/**
	 * Deletes the half-downloaded file, and the archive on the other site if
	 * this job never got to delete it.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$path   = (string) $job->option( 'archive', '' );
		$state  = $job->state( self::NAME ) ?? array();
		$remote = RemoteExport::archive( $job );

		if ( '' !== $path ) {
			self::remove( $path . '.part' );
		}

		if ( null === $remote || ! empty( $state['removed'] ) ) {
			return;
		}

		try {
			$this->remove_remote( $this->client( $job ), $remote['name'], self::remote_name( $job ), $log );
		} catch ( \Throwable $e ) {
			$log->warning( sprintf( 'Could not delete the archive on %s: %s', self::remote_name( $job ), $e->getMessage() ) );
		}
	}

	/**
	 * Downloads chunks into the .part file; renames it when complete.
	 *
	 * @param Job    $job      Job.
	 * @param Client $client   Client.
	 * @param string $name     Archive name on the other site.
	 * @param string $path     Where the archive goes.
	 * @param array  $state    Download state.
	 * @param float  $deadline Deadline.
	 * @phpstan-param State $state
	 * @phpstan-return State
	 * @throws FatalStepException When the file cannot be written or the archive is broken.
	 * @throws RemoteException When the other site sends a chunk of the wrong size (or cannot be reached, or refuses).
	 */
	private function fetch( Job $job, Client $client, string $name, string $path, array $state, float $deadline ): array {
		$part   = $path . '.part';
		$dir    = dirname( $path );
		$handle = ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) ? fopen( $part, 'c' ) : false;

		if ( false === $handle ) {
			throw new FatalStepException( sprintf( 'Zipline cannot write %s. Check that its storage folder is writable.', basename( $part ) ) );
		}

		try {
			// Forget anything written after the last recorded chunk.
			ftruncate( $handle, $state['offset'] );
			fseek( $handle, $state['offset'] );

			do {
				$length = min( $state['chunk'], $state['size'] - $state['offset'] );
				$answer = $client->request(
					'GET',
					'/remote/archives/' . rawurlencode( $name ) . '/chunk',
					array(
						'offset' => $state['offset'],
						'length' => $length,
					),
					'',
					array(),
					120
				);
				$bytes  = $answer['body'];

				if ( '' === $bytes || strlen( $bytes ) > $length ) {
					throw new RemoteException( 'zipline_remote_chunk', sprintf( '%s sent %d bytes where up to %d were asked for.', self::remote_name( $job ), strlen( $bytes ), $length ), 502 );
				}

				if ( strlen( $bytes ) !== fwrite( $handle, $bytes ) ) {
					throw new FatalStepException( sprintf( 'Could not save the download. Only %s of disk space is free here.', Bytes::format( (int) @disk_free_space( $dir ) ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
				}

				fflush( $handle );
				$state['offset'] += strlen( $bytes );
				$job->set_state( self::NAME, $state );
			} while ( $state['offset'] < $state['size'] && Limits::within( $deadline ) );
		} finally {
			fclose( $handle );
		}

		if ( $state['offset'] < $state['size'] ) {
			return $state;
		}

		try {
			( new Reader( $part ) )->manifest();
		} catch ( \Throwable $e ) {
			// Start over: the bytes are signed, so this is more likely a change on the other side.
			self::remove( $part );
			$state['offset'] = 0;
			$job->set_state( self::NAME, $state );
			throw new FatalStepException( sprintf( 'The downloaded archive is not complete: %s Start the pull again.', $e->getMessage() ) );
		}

		if ( ! rename( $part, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder.
			throw new FatalStepException( sprintf( 'The download is complete but could not be saved as %s.', basename( $path ) ) );
		}

		$state['done'] = true;
		$job->set_state( self::NAME, $state );

		return $state;
	}

	/**
	 * Deletes the archive on the other site. A failure only warns (the pull
	 * does not depend on it), so this is never tried twice.
	 *
	 * @param Client $client Client.
	 * @param string $name   Archive name there.
	 * @param string $where  The other site, for messages.
	 * @param Logger $log    Log.
	 * @return bool True: dealt with.
	 */
	private function remove_remote( Client $client, string $name, string $where, Logger $log ): bool {
		try {
			$client->call( 'DELETE', '/remote/archives/' . rawurlencode( $name ), array(), null, 30 );
			return true;
		} catch ( RemoteException $e ) {
			if ( 404 !== $e->status ) {
				$log->warning( sprintf( 'Could not delete the archive on %s: %s You can delete it there on the Backups screen.', $where, $e->getMessage() ) );
			}

			return true;
		}
	}

	/**
	 * The download state; on the first run, checks there is room for it.
	 *
	 * @param Job                            $job    Job.
	 * @param array{name: string, size: int} $remote The archive on the other site.
	 * @param Logger                         $log    Log.
	 * @phpstan-return State
	 * @throws FatalStepException When this site has too little disk space.
	 */
	private function state( Job $job, array $remote, Logger $log ): array {
		$state = $job->state( self::NAME );

		if ( null !== $state ) {
			return array(
				'offset'  => (int) ( $state['offset'] ?? 0 ),
				'size'    => (int) ( $state['size'] ?? $remote['size'] ),
				'chunk'   => max( self::MIN_CHUNK, (int) ( $state['chunk'] ?? self::MIN_CHUNK ) ),
				'done'    => ! empty( $state['done'] ),
				'removed' => ! empty( $state['removed'] ),
			);
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.

		if ( false !== $free && $free < $remote['size'] ) {
			throw new FatalStepException( sprintf( 'The archive is %s, but only %s of disk space is free here.', Bytes::format( $remote['size'] ), Bytes::format( (int) $free ) ) );
		}

		if ( false !== $free && $free < 3 * $remote['size'] ) {
			$log->warning( sprintf( 'Only %s of disk space is free. Importing a %s archive also needs room to unpack it and to back up this site.', Bytes::format( (int) $free ), Bytes::format( $remote['size'] ) ) );
		}

		$state = array(
			'offset'  => 0,
			'size'    => $remote['size'],
			'chunk'   => max( self::MIN_CHUNK, (int) ( $job->state( ConnectRemote::NAME )['download_chunk'] ?? self::MIN_CHUNK ) ),
			'done'    => false,
			'removed' => false,
		);
		$job->set_state( self::NAME, $state );

		return $state;
	}
}
