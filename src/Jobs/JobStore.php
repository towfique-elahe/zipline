<?php
/**
 * Saves and loads jobs as files in Zipline's storage folder.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * One folder per job: jobs/<id>/job.json, plus the job's own working files
 * (file list, SQL dump, log). Writes are atomic (temporary file, then rename),
 * so a crash never leaves half a job.json behind.
 */
final class JobStore {

	/**
	 * Folder holding job folders.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Creates the store.
	 *
	 * @param string|null $root Folder for job folders (default: the storage folder's jobs/).
	 */
	public function __construct( ?string $root = null ) {
		$this->root = rtrim( $root ?? Storage::path( 'jobs' ), '/' );
	}

	/**
	 * Creates and saves a new job, unless another job is still active.
	 *
	 * @param string               $type    Job type.
	 * @param string[]             $steps   Step names.
	 * @phpstan-param list<string> $steps
	 * @param array<string, mixed> $options Options.
	 * @return array{0: Job, 1: string} The job and its access token.
	 * @throws JobException When another job is active or the job cannot be saved.
	 */
	public function create( string $type, array $steps, array $options = array() ): array {
		$active = $this->active();

		if ( null !== $active ) {
			throw new JobException(
				sprintf(
					/* translators: 1: job type, such as export or pull, 2: job ID. */
					__( 'Another %1$s is still in progress (%2$s). Finish or cancel it first.', 'zipline' ),
					Pipelines::label( $active->type() ),
					$active->id()
				)
			);
		}

		[ $job, $token ] = Job::create( $type, $steps, $options );

		if ( ! is_dir( $this->dir( $job->id() ) ) && ! mkdir( $this->dir( $job->id() ), 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private storage folder.
			throw new JobException( __( 'Cannot create the job folder.', 'zipline' ) );
		}

		$this->save( $job );

		return array( $job, $token );
	}

	/**
	 * Loads a job.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the ID is invalid or the job does not exist.
	 */
	public function load( string $id ): Job {
		$file = $this->file( $id );
		$json = is_file( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$data = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) || ! isset( $data['id'], $data['steps'], $data['status'] ) ) {
			throw new JobException(
				sprintf(
					/* translators: %s: job ID. */
					__( 'Job %s does not exist.', 'zipline' ),
					$id
				)
			);
		}

		/**
		 * Saved job fields.
		 *
		 * @phpstan-var array{id: string, type: string, status: string, steps: list<string>, step: int, options: array<string, mixed>, state: array<string, mixed>, progress: float, message: string, error: string|null, attempts: int, token_hash: string, created: int, updated: int, finished: int|null, slice?: array{step: string, started: int}|null, pace?: float, retry_at?: float|null} $data
		 */
		return new Job( $data );
	}

	/**
	 * Saves a job atomically.
	 *
	 * @param Job $job Job.
	 * @throws JobException When the job cannot be written.
	 */
	public function save( Job $job ): void {
		$job->touch();

		$file = $this->file( $job->id() );
		$tmp  = $file . '.tmp';
		$json = json_encode( $job->to_array(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Explicit flags.

		if ( false === $json || false === file_put_contents( $tmp, $json ) || ! rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Atomic replace of a job file in Zipline's storage folder.
			throw new JobException( __( 'Cannot save the job. The disk may be full.', 'zipline' ) );
		}
	}

	/**
	 * All jobs, newest first.
	 *
	 * @return list<Job>
	 */
	public function all(): array {
		$jobs = array();

		foreach ( (array) glob( $this->root . '/*/job.json' ) as $file ) {
			try {
				$jobs[] = $this->load( basename( dirname( (string) $file ) ) );
			} catch ( JobException $e ) {
				continue;
			}
		}

		usort(
			$jobs,
			static function ( Job $a, Job $b ): int {
				$by_time = $b->to_array()['created'] <=> $a->to_array()['created'];

				return 0 !== $by_time ? $by_time : strcmp( $b->id(), $a->id() );
			}
		);

		return $jobs;
	}

	/**
	 * The job that is queued or running, if any.
	 */
	public function active(): ?Job {
		foreach ( $this->all() as $job ) {
			if ( ! $job->is_finished() ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * Deletes finished jobs (and their logs) that stopped more than $days days ago.
	 *
	 * @param int      $days Days to keep finished jobs; 0 keeps them all.
	 * @param int|null $now  Current time (default: time()).
	 * @return int Jobs deleted.
	 */
	public function prune( int $days, ?int $now = null ): int {
		if ( $days <= 0 ) {
			return 0;
		}

		$cutoff  = ( $now ?? time() ) - $days * 86400;
		$deleted = 0;

		foreach ( $this->all() as $job ) {
			$finished = $job->to_array()['finished'];

			if ( $job->is_finished() && null !== $finished && (int) $finished < $cutoff ) {
				$this->delete( $job->id() );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Deletes a job and its working files.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the ID is invalid.
	 */
	public function delete( string $id ): void {
		$dir = $this->dir( $id );

		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Private storage folder; also used without WordPress loaded.
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Private storage folder.
	}

	/**
	 * A job's working folder.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the ID is not a valid job ID.
	 */
	public function dir( string $id ): string {
		if ( 1 !== preg_match( Job::ID_PATTERN, $id ) ) {
			throw new JobException( __( 'Invalid job ID.', 'zipline' ) );
		}

		return $this->root . '/' . $id;
	}

	/**
	 * A file in a job's working folder.
	 *
	 * @param string $id   Job ID.
	 * @param string $name File name.
	 * @throws JobException When the ID is invalid.
	 */
	public function path( string $id, string $name ): string {
		return $this->dir( $id ) . '/' . basename( $name );
	}

	/**
	 * Path of a job's job.json.
	 *
	 * @param string $id Job ID.
	 * @throws JobException When the ID is invalid.
	 */
	private function file( string $id ): string {
		return $this->dir( $id ) . '/job.json';
	}
}
