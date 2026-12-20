<?php
/**
 * Pull step: have the other site export itself, and follow it.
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
use Zipline\Support\Bytes;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Starts an export job on the other site, with this job's export choices
 * (media, revisions, exclusions…), and drives it (RemoteStep::follow) until
 * its archive is ready.
 *
 * If the answer that started the remote export was lost, the next try finds
 * the other site busy with an export that a connected site started since
 * this job began, and follows it instead of starting a second one.
 */
final class RemoteExport extends RemoteStep {

	public const NAME = 'remote_export';

	/**
	 * Export choices passed on to the other site.
	 */
	private const EXPORT_OPTIONS = array( 'exclude', 'skip_media', 'skip_inactive_plugins', 'skip_inactive_themes', 'skip_spam', 'skip_revisions', 'skip_transients' );

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Starts or follows the remote export until it ends or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the remote export fails; a RemoteException from the other site passes through.
	 */
	protected function work( Job $job, float $deadline, Logger $log ): StepResult {
		$client = $this->client( $job );
		$state  = $job->state( self::NAME ) ?? array();

		try {
			if ( ! is_string( $state['job'] ?? null ) ) {
				$remote = $this->start( $client, $job );
				$state  = array( 'job' => (string) ( $remote['id'] ?? '' ) );
				$job->set_state( self::NAME, $state );
				$log->info( sprintf( 'Export started on %s (job %s).', self::remote_name( $job ), $state['job'] ) );
			}

			$state = $this->follow( $job, $client, self::NAME, $state['job'], $deadline );
		} finally {
			self::keep_clock( $job, $client );
		}

		$where = self::remote_name( $job );

		if ( in_array( $state['status'], array( 'failed', 'cancelled' ), true ) ) {
			throw new FatalStepException(
				sprintf(
					'The export on %s %s%s Nothing on this site was changed.',
					$where,
					'failed' === $state['status'] ? 'failed' : 'was cancelled there',
					'' !== $state['error'] ? ': ' . rtrim( $state['error'], '.' ) . '.' : '.'
				)
			);
		}

		if ( 'done' !== $state['status'] ) {
			return StepResult::more( $this->progress( $job ), sprintf( 'On %s: %s', $where, '' !== $state['message'] ? $state['message'] : 'exporting' ) );
		}

		$archive = is_array( $state['result']['archive'] ?? null ) ? $state['result']['archive'] : array();

		if ( ! is_string( $archive['name'] ?? null ) || (int) ( $archive['size'] ?? 0 ) <= 0 ) {
			throw new FatalStepException( sprintf( 'The export on %s finished without an archive.', $where ) );
		}

		return StepResult::done( sprintf( '%s exported itself (%s).', $where, Bytes::format( (int) $archive['size'] ) ) );
	}

	/**
	 * The remote export's progress.
	 *
	 * @param Job $job Job.
	 */
	protected function progress( Job $job ): float {
		return min( 1.0, (float) ( $job->state( self::NAME )['progress'] ?? 0 ) );
	}

	/**
	 * Cancels the remote export if this job stops before it ends.
	 *
	 * @param Job    $job Job.
	 * @param Logger $log Log.
	 */
	public function cleanup( Job $job, Logger $log ): void {
		$this->cancel_remote( $job, self::NAME, 'export', $log );
	}

	/**
	 * The archive the other site wrote: its name and size.
	 *
	 * @param Job $job Job.
	 * @return array{name: string, size: int}|null
	 */
	public static function archive( Job $job ): ?array {
		$archive = $job->state( self::NAME )['result']['archive'] ?? null;

		return is_array( $archive ) && is_string( $archive['name'] ?? null ) ? array(
			'name' => $archive['name'],
			'size' => (int) ( $archive['size'] ?? 0 ),
		) : null;
	}

	/**
	 * Starts the remote export, or finds the one an earlier try started.
	 *
	 * @param Client $client Client.
	 * @param Job    $job    Job.
	 * @return array<string, mixed> The remote job.
	 * @throws RemoteException When it cannot be started.
	 */
	private function start( Client $client, Job $job ): array {
		$options = array();

		foreach ( self::EXPORT_OPTIONS as $name ) {
			if ( null !== $job->option( $name ) ) {
				$options[ $name ] = $job->option( $name );
			}
		}

		try {
			return $client->call(
				'POST',
				'/remote/jobs',
				array(),
				array(
					'type'    => 'export',
					'options' => (object) $options,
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
				throw $e; // Not a connected site's job: that site is busy with its own.
			}

			if ( 'export' === ( $running['type'] ?? '' ) && (int) ( $running['created'] ?? 0 ) >= (int) $job->summary()['created'] + $client->offset() - 5 ) {
				return $running;
			}

			throw $e;
		}
	}
}
