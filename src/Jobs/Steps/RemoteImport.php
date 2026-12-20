<?php
/**
 * Push step: have the other site import the archive, and follow it.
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
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Starts an import job on the other site and drives it, one remote tick at
 * a time, from inside this job's ticks: each remote tick is asked to stop in
 * time for this tick to end by its own deadline. The other site's progress
 * and messages are shown here as they come.
 *
 * If the answer that started the remote job was lost, the next try finds
 * the other site busy with an import of this very archive, and follows that
 * job instead of starting a second one.
 */
final class RemoteImport extends RemoteStep {

	public const NAME = 'remote_import';

	/**
	 * Seconds kept free at the end of this tick around a remote tick.
	 */
	private const MARGIN = 3;

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Starts or follows the remote import until it ends or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws RemoteException When the other site cannot be reached or refuses.
	 * @throws FatalStepException When the remote import fails.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$client  = $this->client( $job );
		$state   = ( $job->state( self::NAME ) ?? array() ) + array(
			'status'   => '',
			'progress' => 0.0,
			'message'  => '',
			'result'   => array(),
		);
		$connect = $job->state( ConnectRemote::NAME ) ?? array();
		$archive = (string) ( $job->state( UploadArchive::NAME )['archive'] ?? '' );
		$slice   = max( 1, (int) ( $connect['slice_seconds'] ?? 15 ) );
		$remote  = null;

		try {
			if ( ! is_string( $state['job'] ?? null ) ) {
				$remote = $this->start( $client, $archive, (bool) $job->option( 'replace_guids', false ) );
				$state  = array(
					'job'      => (string) ( $remote['id'] ?? '' ),
					'status'   => (string) ( $remote['status'] ?? 'queued' ),
					'progress' => 0.0,
					'message'  => '',
					'result'   => array(),
				);
				$job->set_state( self::NAME, $state );
				$log->info( sprintf( 'Import started on %s (job %s).', self::remote_name( $job ), $state['job'] ) );
			}

			while ( true ) {
				$left = (int) floor( $deadline - microtime( true ) ) - self::MARGIN;

				if ( null !== $remote && $left < 1 ) {
					break;
				}

				$seconds = max( 1, min( $slice, $left ) );

				try {
					$remote = $client->call( 'POST', '/remote/jobs/' . $state['job'] . '/tick', array( 'seconds' => $seconds ), null, $seconds + 120 );
				} catch ( RemoteException $e ) {
					if ( 'zipline_job_busy' !== $e->error ) {
						throw $e;
					}

					// Still working on the last tick (an earlier request timed out on our side).
					$remote = $client->call( 'GET', '/remote/jobs/' . $state['job'] );
					sleep( 1 );
				}

				$state = array(
					'job'      => $state['job'],
					'status'   => (string) ( $remote['status'] ?? '' ),
					'progress' => (float) ( $remote['progress'] ?? 0 ),
					'message'  => (string) ( $remote['message'] ?? '' ),
					'result'   => is_array( $remote['result'] ?? null ) ? $remote['result'] : array(),
					'error'    => is_string( $remote['error'] ?? null ) ? $remote['error'] : '',
				);
				$job->set_state( self::NAME, $state );

				if ( in_array( $state['status'], array( 'done', 'failed', 'cancelled' ), true ) ) {
					break;
				}
			}
		} finally {
			self::keep_clock( $job, $client );
		}

		$where = self::remote_name( $job );

		if ( 'done' === $state['status'] ) {
			return StepResult::done( sprintf( '%s imported this site.', $where ) );
		}

		if ( in_array( $state['status'], array( 'failed', 'cancelled' ), true ) ) {
			$error   = (string) ( $state['error'] ?? '' );
			$swapped = ! empty( $state['result']['swapped'] );

			throw new FatalStepException(
				sprintf(
					'The import on %s %s%s %s',
					$where,
					'failed' === $state['status'] ? 'failed' : 'was cancelled there',
					'' !== $error ? ': ' . rtrim( $error, '.' ) . '.' : '.',
					$swapped ? 'Its database had already been replaced; undo the import there from Zipline’s Backups screen.' : 'That site was not changed.'
				)
			);
		}

		return StepResult::more( $this->progress( $job ), sprintf( 'On %s: %s', $where, '' !== $state['message'] ? $state['message'] : 'importing' ) );
	}

	/**
	 * The remote import's progress.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		return min( 1.0, (float) ( $job->state( self::NAME )['progress'] ?? 0 ) );
	}

	/**
	 * Cancels the remote import if this job stops before it ends.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$state = $job->state( self::NAME );

		if ( null === $state || ! is_string( $state['job'] ?? null ) || in_array( $state['status'] ?? '', array( 'done', 'failed', 'cancelled' ), true ) ) {
			return;
		}

		try {
			$this->client( $job )->call( 'POST', '/remote/jobs/' . $state['job'] . '/cancel', array(), null, 30 );
			$log->info( sprintf( 'Asked %s to cancel its import.', self::remote_name( $job ) ) );
		} catch ( \Throwable $e ) {
			$log->warning( sprintf( 'Could not cancel the import on %s: %s Cancel it there.', self::remote_name( $job ), $e->getMessage() ) );
		}
	}

	/**
	 * Starts the remote import, or finds the one an earlier try started.
	 *
	 * @param Client $client        Client.
	 * @param string $archive       Archive name on the other site.
	 * @param bool   $replace_guids Whether to replace GUIDs too.
	 * @return array<string, mixed> The remote job.
	 * @throws RemoteException When it cannot be started.
	 */
	private function start( Client $client, string $archive, bool $replace_guids ): array {
		try {
			return $client->call(
				'POST',
				'/remote/jobs',
				array(),
				array(
					'type'    => 'import',
					'options' => array(
						'archive'       => $archive,
						'confirm'       => true,
						'replace_guids' => $replace_guids,
					),
				)
			);
		} catch ( RemoteException $e ) {
			$busy = $e->data['job'] ?? null;

			if ( 'zipline_job_active' !== $e->error || ! is_string( $busy ) ) {
				throw $e;
			}

			try {
				$running = $client->call( 'GET', '/remote/jobs/' . $busy );
			} catch ( RemoteException $other ) {
				throw $e; // Not ours to see: another job keeps that site busy.
			}

			$found = (string) ( $running['result']['archive'] ?? '' );

			if ( 'import' === ( $running['type'] ?? '' ) && '' !== $found && $found === $archive ) {
				return $running;
			}

			throw $e;
		}
	}
}
