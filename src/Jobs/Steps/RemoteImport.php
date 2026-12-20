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
 * Starts an import job on the other site and drives it (RemoteStep::follow),
 * showing the other site's progress and messages here as they come.
 *
 * If the answer that started the remote job was lost, the next try finds
 * the other site busy with an import of this very archive, and follows that
 * job instead of starting a second one.
 */
final class RemoteImport extends RemoteStep {

	public const NAME = 'remote_import';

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
	 * @throws FatalStepException When the remote import fails; a RemoteException from the other site passes through.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$client  = $this->client( $job );
		$state   = $job->state( self::NAME ) ?? array();
		$archive = (string) ( $job->state( UploadArchive::NAME )['archive'] ?? '' );

		try {
			if ( ! is_string( $state['job'] ?? null ) ) {
				$remote = $this->start( $client, $archive, (bool) $job->option( 'replace_guids', false ) );
				$state  = array( 'job' => (string) ( $remote['id'] ?? '' ) );
				$job->set_state( self::NAME, $state );
				$log->info( sprintf( 'Import started on %s (job %s).', self::remote_name( $job ), $state['job'] ) );
			}

			$state = $this->follow( $job, $client, self::NAME, $state['job'], $deadline );
		} finally {
			self::keep_clock( $job, $client );
		}

		$where = self::remote_name( $job );

		if ( 'done' === $state['status'] ) {
			return StepResult::done( sprintf( '%s imported this site.', $where ) );
		}

		if ( in_array( $state['status'], array( 'failed', 'cancelled' ), true ) ) {
			$error   = $state['error'];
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
		$this->cancel_remote( $job, self::NAME, 'import', $log );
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
