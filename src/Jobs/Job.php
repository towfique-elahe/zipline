<?php
/**
 * A migration job (export, import, push or pull) and its saved progress.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Everything needed to continue a job in a later request.
 *
 * Jobs live as JSON files in Zipline's storage folder, not in the database,
 * so an import's own job survives the moment its tables are swapped.
 *
 * A job runs a fixed list of steps. Each step keeps its own cursor in
 * state[<step name>]; steps can also read earlier steps' state (the import
 * step reads where the export step put the SQL file, for example).
 */
final class Job {

	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const DONE      = 'done';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	/**
	 * Job IDs look like export-20261220-1a2b3c.
	 */
	public const ID_PATTERN = '/^[a-z]+-\d{8}-[a-f0-9]{6}$/';

	/**
	 * How long a job's token keeps working after the job stops, in seconds:
	 * long enough for the admin screen to show the final report.
	 */
	public const TOKEN_GRACE = 3600;

	/**
	 * Smallest pace: each failure halves the pace, down to 1/16 of normal
	 * slice time and batch size.
	 */
	public const MIN_PACE = 0.0625;

	/**
	 * Creates a job from saved fields.
	 *
	 * @param array $data Fields, as to_array() returns them.
	 * @phpstan-param array{
	 *     id: string,
	 *     type: string,
	 *     status: string,
	 *     steps: list<string>,
	 *     step: int,
	 *     options: array<string, mixed>,
	 *     state: array<string, mixed>,
	 *     progress: float,
	 *     message: string,
	 *     error: string|null,
	 *     attempts: int,
	 *     token_hash: string,
	 *     created: int,
	 *     updated: int,
	 *     finished: int|null,
	 *     slice?: array{step: string, started: int}|null,
	 *     pace?: float,
	 *     retry_at?: float|null
	 * } $data
	 */
	public function __construct( private array $data ) {}

	/**
	 * A new job and its one-time access token.
	 *
	 * The token lets the admin screen keep driving the job after an import
	 * swaps the users table and logs the admin out. Only its hash is stored.
	 *
	 * @param string               $type    Job type, such as "export".
	 * @param string[]             $steps   Step names, in order.
	 * @phpstan-param list<string> $steps
	 * @param array<string, mixed> $options Options chosen by the user.
	 * @return array{0: Job, 1: string} The job and its plain token.
	 */
	public static function create( string $type, array $steps, array $options = array() ): array {
		$token = bin2hex( random_bytes( 24 ) );
		$now   = time();

		$job = new self(
			array(
				'id'         => strtolower( (string) preg_replace( '/[^a-z]/i', '', $type ) ) . '-' . gmdate( 'Ymd', $now ) . '-' . bin2hex( random_bytes( 3 ) ),
				'type'       => $type,
				'status'     => self::QUEUED,
				'steps'      => $steps,
				'step'       => 0,
				'options'    => $options,
				'state'      => array(),
				'progress'   => 0.0,
				'message'    => '',
				'error'      => null,
				'attempts'   => 0,
				'token_hash' => hash( 'sha256', $token ),
				'created'    => $now,
				'updated'    => $now,
				'finished'   => null,
			)
		);

		return array( $job, $token );
	}

	/**
	 * Job ID.
	 */
	public function id(): string {
		return $this->data['id'];
	}

	/**
	 * Job type.
	 */
	public function type(): string {
		return $this->data['type'];
	}

	/**
	 * Current status.
	 */
	public function status(): string {
		return $this->data['status'];
	}

	/**
	 * Whether the job has stopped for good (done, failed or cancelled).
	 */
	public function is_finished(): bool {
		return in_array( $this->data['status'], array( self::DONE, self::FAILED, self::CANCELLED ), true );
	}

	/**
	 * Step names, in order.
	 *
	 * @return list<string>
	 */
	public function steps(): array {
		return $this->data['steps'];
	}

	/**
	 * Index of the current step.
	 */
	public function step_index(): int {
		return $this->data['step'];
	}

	/**
	 * Name of the current step, or null when all steps are done.
	 */
	public function current_step(): ?string {
		return $this->data['steps'][ $this->data['step'] ] ?? null;
	}

	/**
	 * An option chosen when the job was created.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Value when missing.
	 */
	public function option( string $name, mixed $fallback = null ): mixed {
		return $this->data['options'][ $name ] ?? $fallback;
	}

	/**
	 * A step's saved state.
	 *
	 * @param string $step Step name.
	 * @return array<string, mixed>|null
	 */
	public function state( string $step ): ?array {
		$state = $this->data['state'][ $step ] ?? null;

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Saves a step's state.
	 *
	 * @param string               $step  Step name.
	 * @param array<string, mixed> $state State.
	 */
	public function set_state( string $step, array $state ): void {
		$this->data['state'][ $step ] = $state;
	}

	/**
	 * Overall progress, 0 to 1.
	 */
	public function progress(): float {
		return $this->data['progress'];
	}

	/**
	 * What the job is doing, for people.
	 */
	public function message(): string {
		return $this->data['message'];
	}

	/**
	 * Why the job failed, if it did.
	 */
	public function error(): ?string {
		return $this->data['error'];
	}

	/**
	 * Failed attempts of the current step in a row.
	 */
	public function attempts(): int {
		return $this->data['attempts'];
	}

	/**
	 * Marks the job running.
	 */
	public function start(): void {
		if ( self::QUEUED === $this->data['status'] ) {
			$this->data['status'] = self::RUNNING;
		}
	}

	/**
	 * Records progress within the current step.
	 *
	 * @param float  $step_progress Share of the current step done, 0 to 1.
	 * @param string $message       What is happening.
	 */
	public function report( float $step_progress, string $message ): void {
		$count = max( 1, count( $this->data['steps'] ) );
		$done  = min( $this->data['step'], $count );

		$this->data['progress'] = min( 1.0, ( $done + max( 0.0, min( 1.0, $step_progress ) ) ) / $count );
		$this->data['message']  = $message;
		$this->data['attempts'] = 0;
		$this->data['retry_at'] = null;
	}

	/**
	 * Moves to the next step, finishing the job after the last one.
	 */
	public function advance(): void {
		++$this->data['step'];
		$this->data['attempts'] = 0;
		$this->data['retry_at'] = null;

		if ( $this->data['step'] >= count( $this->data['steps'] ) ) {
			$this->data['status']   = self::DONE;
			$this->data['progress'] = 1.0;
			$this->data['finished'] = time();
		} else {
			$this->data['progress'] = $this->data['step'] / count( $this->data['steps'] );
		}
	}

	/**
	 * Counts a failed attempt of the current step, halves the pace, and
	 * schedules the next attempt.
	 *
	 * @param string $message Error.
	 * @param float  $delay   Seconds to wait before the next attempt.
	 * @return int Failed attempts in a row.
	 */
	public function record_failure( string $message, float $delay = 0.0 ): int {
		++$this->data['attempts'];
		$this->data['message']  = $message;
		$this->data['pace']     = max( self::MIN_PACE, $this->pace() / 2 );
		$this->data['retry_at'] = $delay > 0 ? microtime( true ) + $delay : null;

		return $this->data['attempts'];
	}

	/**
	 * Share of the normal slice time and batch size to use: 1 until a step
	 * fails or its request is killed, then halved each time. It does not grow
	 * back: whatever stopped the server once (a time limit, a memory limit,
	 * one huge row) is likely to stop it again.
	 */
	public function pace(): float {
		return (float) ( $this->data['pace'] ?? 1.0 );
	}

	/**
	 * Seconds to wait before retrying the current step (0 when it may run now).
	 *
	 * @param float|null $now Current time (default: microtime(true)).
	 */
	public function retry_in( ?float $now = null ): float {
		$at = $this->data['retry_at'] ?? null;

		return null === $at ? 0.0 : max( 0.0, (float) $at - ( $now ?? microtime( true ) ) );
	}

	/**
	 * Notes that a slice of the current step is starting. Saved before the
	 * step runs and cleared after, so a request that dies in between (killed
	 * at a time limit, out of memory, the server restarting) leaves the mark
	 * behind for the next request to find.
	 */
	public function begin_slice(): void {
		$step = $this->current_step();

		$this->data['slice'] = null === $step ? null : array(
			'step'    => $step,
			'started' => time(),
		);
	}

	/**
	 * Notes that the slice in progress has ended.
	 */
	public function end_slice(): void {
		$this->data['slice'] = null;
	}

	/**
	 * The step whose slice was in progress when its request died, if one did.
	 */
	public function interrupted(): ?string {
		$slice = $this->data['slice'] ?? null;

		return is_array( $slice ) ? $slice['step'] : null;
	}

	/**
	 * Stops the job for good with an error.
	 *
	 * @param string $message Error, for people.
	 */
	public function fail( string $message ): void {
		$this->data['status']   = self::FAILED;
		$this->data['error']    = $message;
		$this->data['message']  = $message;
		$this->data['finished'] = time();
		$this->data['slice']    = null;
		$this->data['retry_at'] = null;
	}

	/**
	 * Stops the job for good at the user's request.
	 */
	public function cancel(): void {
		$this->data['status']   = self::CANCELLED;
		$this->data['message']  = __( 'Cancelled.', 'zipline' );
		$this->data['finished'] = time();
		$this->data['slice']    = null;
		$this->data['retry_at'] = null;
	}

	/**
	 * Whether a token is this job's.
	 *
	 * @param string $token Token to check.
	 */
	public function verify_token( string $token ): bool {
		return '' !== $token && hash_equals( $this->data['token_hash'], hash( 'sha256', $token ) );
	}

	/**
	 * Whether a token may act on this job now: it must be the job's token,
	 * and the job must still be running or have stopped within TOKEN_GRACE.
	 *
	 * @param string   $token Token to check.
	 * @param int|null $now   Current time (default: time()).
	 */
	public function accepts_token( string $token, ?int $now = null ): bool {
		if ( ! $this->verify_token( $token ) ) {
			return false;
		}

		$finished = $this->data['finished'];

		return null === $finished || ( $now ?? time() ) - $finished <= self::TOKEN_GRACE;
	}

	/**
	 * Marks the job as changed now.
	 */
	public function touch(): void {
		$this->data['updated'] = time();
	}

	/**
	 * When the job was last changed.
	 */
	public function updated(): int {
		return $this->data['updated'];
	}

	/**
	 * All fields, for saving.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Fields safe to show in the admin screen (no token hash, no step internals).
	 *
	 * @return array<string, mixed>
	 */
	public function summary(): array {
		$retry = null;

		if ( ! $this->is_finished() && $this->data['attempts'] > 0 ) {
			$retry = array(
				'attempt' => $this->data['attempts'],
				'of'      => Runner::MAX_ATTEMPTS,
				'in'      => (int) ceil( $this->retry_in() ),
			);
		}

		return array(
			'id'       => $this->data['id'],
			'type'     => $this->data['type'],
			'status'   => $this->data['status'],
			'step'     => $this->current_step(),
			'steps'    => $this->data['steps'],
			'progress' => round( $this->data['progress'], 4 ),
			'message'  => $this->data['message'],
			'error'    => $this->data['error'],
			'created'  => $this->data['created'],
			'updated'  => $this->data['updated'],
			'finished' => $this->data['finished'],
			'retry'    => $retry,
		);
	}
}
