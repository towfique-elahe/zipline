<?php
/**
 * /zipline/v1/jobs: start, drive, watch and cancel export and import jobs.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Database\Target\Targets;
use Zipline\Jobs\Job;
use Zipline\Jobs\JobBusyException;
use Zipline\Jobs\JobCommittedException;
use Zipline\Jobs\JobException;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\Steps\SwapTables;
use Zipline\Remote\Connections;
use Zipline\Support\Archives;
use Zipline\Support\Backups;
use Zipline\Support\Compatibility;
use Zipline\Support\Limits;
use Zipline\Support\Settings;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The admin screen drives jobs from the browser: it creates a job, then calls
 * POST /jobs/{id}/tick again and again, each call doing up to about 20
 * seconds of work, until the job is done.
 *
 * Routes:
 * - GET    /jobs                 list jobs, newest first (administrators)
 * - POST   /jobs                 start an export, import, rollback, push or pull (administrators)
 * - GET    /jobs/{id}            one job (administrator or job token)
 * - DELETE /jobs/{id}            delete a stopped job's working files (administrators)
 * - POST   /jobs/{id}/tick       work on the job for one slice, optionally ?seconds=N (administrator or job token)
 * - POST   /jobs/{id}/cancel     cancel the job (administrator or job token)
 * - POST   /jobs/{id}/undo       roll back a finished import or pull, or a push on the other site (administrator or that job's token)
 * - GET    /jobs/{id}/log        the job's log (administrator or job token)
 *
 * Job token: POST /jobs returns a token, once. Halfway through an import the
 * users table is replaced and the administrator who started it is logged
 * out, so cookie authentication stops working. The routes for that one job
 * also accept the token in the X-Zipline-Job-Token header instead. A request
 * using the token must not send X-WP-Nonce: WordPress rejects a nonce that no
 * longer matches the logged-in user before Zipline sees the request. The
 * token is stored hashed, works only for its own job, and stops working an
 * hour after the job stops.
 *
 * The same token lets the import screen undo the import it just ran (POST
 * /jobs/{id}/undo), which starts a rollback job with a token of its own.
 */
final class JobsController extends \WP_REST_Controller {

	/**
	 * Header carrying a job token.
	 */
	public const TOKEN_HEADER = 'X-Zipline-Job-Token';

	/**
	 * Route pattern of a job ID (see Job::ID_PATTERN).
	 */
	private const ID_ROUTE = '(?P<id>[a-z]+-\d{8}-[a-f0-9]{6})';

	/**
	 * Seconds the browser should wait before ticking again when the job is busy.
	 */
	private const RETRY_AFTER = 2;

	/**
	 * Job storage.
	 *
	 * @var JobStore|null
	 */
	private ?JobStore $store;

	/**
	 * Sets the namespace and route base.
	 *
	 * @param JobStore|null $store  Job storage (default: the storage folder's jobs/).
	 * @param string|null   $origin Who starts jobs through this controller: null for
	 *                              this site's administrators, who see every job;
	 *                              'remote' for another site (RemoteController), whose
	 *                              jobs are tagged so and who sees only those.
	 */
	public function __construct( ?JobStore $store = null, private readonly ?string $origin = null ) {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'jobs';
		$this->store     = $store;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$base = '/' . $this->rest_base;
		$item = $base . '/' . self::ID_ROUTE;

		register_rest_route(
			$this->namespace,
			$base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'description' => __( 'Most jobs to return.', 'zipline' ),
							'type'        => 'integer',
							'default'     => 20,
							'minimum'     => 1,
							'maximum'     => 100,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'type'    => array(
							'description' => __( 'What the job does.', 'zipline' ),
							'type'        => 'string',
							'enum'        => array( Pipelines::EXPORT, Pipelines::IMPORT, Pipelines::ROLLBACK, Pipelines::PUSH, Pipelines::PULL ),
							'required'    => true,
						),
						'options' => array(
							'description' => __( 'Choices for the job. Which ones apply depends on the type.', 'zipline' ),
							'type'        => 'object',
							'default'     => array(),
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			$item,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			$item . '/tick',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'tick_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'seconds' => array(
							'description' => __( 'Work for at most this long. Shorter slices update progress more often; the server’s own limit still applies.', 'zipline' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => (int) Limits::MAX_SLICE_SECONDS,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			$item . '/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			$item . '/undo',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'undo_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			$item . '/log',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_log' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'lines' => array(
							'description' => __( 'Most recent log lines to return.', 'zipline' ),
							'type'        => 'integer',
							'default'     => 200,
							'minimum'     => 1,
							'maximum'     => 2000,
						),
					),
				),
			)
		);
	}

	/**
	 * Only administrators may list jobs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return self::administrator();
	}

	/**
	 * Only administrators may start jobs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return self::administrator();
	}

	/**
	 * Only administrators may delete jobs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return self::administrator();
	}

	/**
	 * Administrators, or whoever holds this job's token.
	 *
	 * A wrong token and a job that does not exist get the same answer, so
	 * the check reveals nothing to someone without access.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$token = trim( (string) $request->get_header( self::TOKEN_HEADER ) );

		if ( '' !== $token ) {
			try {
				if ( $this->store()->load( (string) $request['id'] )->accepts_token( $token ) ) {
					return true;
				}
			} catch ( JobException $e ) {
				unset( $e );
			}
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to work on this Zipline job.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Lists jobs, newest first.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		// A good moment to forget jobs older than the settings keep.
		$this->store()->prune( Settings::get()['keep_jobs_days'] );

		$jobs  = $this->store()->all();
		$items = array();

		foreach ( array_slice( $jobs, 0, (int) $request['per_page'] ) as $job ) {
			$items[] = self::present( $job );
		}

		$response = self::no_store( rest_ensure_response( $items ) );
		$response->header( 'X-WP-Total', (string) count( $jobs ) );

		return $response;
	}

	/**
	 * Starts a job and returns it with its token.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$blocker = Compatibility::blocker();

		if ( null !== $blocker ) {
			return self::error( 'zipline_multisite', $blocker, 400 );
		}

		$type    = (string) $request['type'];
		$options = $request['options'];
		$schema  = self::options_schema( $type );
		$valid   = rest_validate_value_from_schema( $options, $schema, 'options' );

		if ( is_wp_error( $valid ) ) {
			$valid->add_data( array( 'status' => 400 ) );
			return $valid;
		}

		$options = (array) rest_sanitize_value_from_schema( $options, $schema, 'options' );

		if ( Pipelines::IMPORT === $type ) {
			$options = self::import_options( $options );
		} elseif ( Pipelines::PUSH === $type || Pipelines::PULL === $type ) {
			$options = self::remote_options( $type, $options );
		} elseif ( Pipelines::ROLLBACK === $type ) {
			$options = self::rollback_options( $options );
		} else {
			$options = self::export_options( $options );
		}

		return is_wp_error( $options ) ? $options : $this->start( $type, $options );
	}

	/**
	 * Undoes a finished import: starts a rollback job to the backup it made.
	 * The import's token is enough, so the import screen can offer this
	 * after the swap has logged the administrator out.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo_item( $request ) {
		$job = $this->job( $request );

		if ( ! $job instanceof Job ) {
			return $job;
		}

		// A push is undone on the other site, by a job that drives its rollback.
		if ( Pipelines::PUSH === $job->type() ) {
			$result = Pipelines::result( $job );

			if ( Job::DONE !== $job->status() || empty( $result['swapped'] ) || ! is_string( $result['remoteJob'] ?? null ) ) {
				return self::error( 'zipline_undo_unavailable', __( 'Only a finished push can be undone.', 'zipline' ), 409 );
			}

			if ( null === Connections::get( (string) $job->option( 'connection', '' ) ) ) {
				return self::error( 'zipline_connection_not_found', __( 'The connection this push used has been removed. Add the other site again, or undo the import there from its Backups screen.', 'zipline' ), 404 );
			}

			return $this->start(
				Pipelines::UNDO_PUSH,
				array(
					'connection' => (string) $job->option( 'connection', '' ),
					'remote_job' => $result['remoteJob'],
				)
			);
		}

		$swap = $job->state( SwapTables::NAME );

		if ( ! in_array( $job->type(), array( Pipelines::IMPORT, Pipelines::PULL ), true ) || Job::DONE !== $job->status() || null === $swap ) {
			return self::error( 'zipline_undo_unavailable', __( 'Only a finished import, pull or push can be undone.', 'zipline' ), 409 );
		}

		$options = self::rollback_options(
			array(
				'backup'  => (string) ( $swap['backup_prefix'] ?? '' ),
				'confirm' => true,
			)
		);

		return is_wp_error( $options ) ? $options : $this->start( Pipelines::ROLLBACK, $options );
	}

	/**
	 * Creates a job and returns it with its token.
	 *
	 * @param string               $type    Job type.
	 * @param array<string, mixed> $options Checked options.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function start( string $type, array $options ) {
		$blocker = Compatibility::blocker();

		if ( null !== $blocker ) {
			return self::error( 'zipline_multisite', $blocker, 400 );
		}

		$active = $this->store()->active();

		if ( null !== $active ) {
			return self::error(
				'zipline_job_active',
				sprintf(
					/* translators: 1: job type, such as export or pull, 2: job ID. */
					__( 'Another %1$s is still in progress (%2$s). Finish or cancel it first.', 'zipline' ),
					Pipelines::label( $active->type() ),
					$active->id()
				),
				409,
				array( 'job' => $active->id() )
			);
		}

		if ( ! Storage::ensure() ) {
			return self::error( 'zipline_storage', __( 'Zipline cannot create its storage folder. Make sure wp-content is writable.', 'zipline' ), 500 );
		}

		if ( null !== $this->origin ) {
			$options['origin'] = $this->origin;
		}

		try {
			[ $job, $token ] = $this->store()->create( $type, Pipelines::steps_for( $type ), $options );
		} catch ( JobException $e ) {
			return self::error( 'zipline_job_error', $e->getMessage(), 500 );
		}

		$response = self::no_store( rest_ensure_response( self::present( $job ) + array( 'token' => $token ) ) );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( sprintf( '%s/%s/%s', $this->namespace, $this->rest_base, $job->id() ) ) );

		return $response;
	}

	/**
	 * Returns one job.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$job = $this->job( $request );

		return $job instanceof Job ? self::no_store( rest_ensure_response( self::present( $job ) ) ) : $job;
	}

	/**
	 * Works on a job for one slice (up to about 20 seconds).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function tick_item( $request ) {
		$job = $this->job( $request );

		if ( ! $job instanceof Job ) {
			return $job;
		}

		if ( $job->is_finished() ) {
			return self::no_store( rest_ensure_response( self::present( $job ) ) );
		}

		// A closed browser tab must not stop PHP halfway through a slice.
		ignore_user_abort( true );
		wp_raise_memory_limit( 'zipline' );

		try {
			$deadline = Limits::deadline( null, null, (float) Settings::get()['slice_seconds'] );

			if ( null !== $request['seconds'] ) {
				$deadline = min( $deadline, microtime( true ) + (int) $request['seconds'] );
			}

			Limits::extend_time_limit();

			$job = Pipelines::runner( $this->store() )->tick( $job->id(), $deadline );
		} catch ( JobBusyException $e ) {
			$response = rest_convert_error_to_response(
				self::error( 'zipline_job_busy', __( 'Another request is working on this job. Try again in a moment.', 'zipline' ), 409, array( 'retry_after' => self::RETRY_AFTER ) )
			);
			$response->header( 'Retry-After', (string) self::RETRY_AFTER );

			return self::no_store( $response );
		} catch ( JobException $e ) {
			return self::error( 'zipline_job_error', $e->getMessage(), 500 );
		}

		return self::no_store( rest_ensure_response( self::present( $job ) ) );
	}

	/**
	 * Cancels a job. If a tick is running right now, the job stops at that
	 * tick's next save; the response is then 202 and the job still running.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_item( $request ) {
		$job = $this->job( $request );

		if ( ! $job instanceof Job ) {
			return $job;
		}

		try {
			$job = Pipelines::runner( $this->store() )->cancel( $job->id() );
		} catch ( JobCommittedException $e ) {
			return self::error( 'zipline_job_committed', $e->getMessage(), 409 );
		} catch ( JobException $e ) {
			return self::error( 'zipline_job_error', $e->getMessage(), 500 );
		}

		$response = self::no_store( rest_ensure_response( self::present( $job ) ) );
		$response->set_status( $job->is_finished() ? 200 : 202 );

		return $response;
	}

	/**
	 * Deletes a stopped job's working files (file list, SQL dump, log).
	 * Archives are kept.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$job = $this->job( $request );

		if ( ! $job instanceof Job ) {
			return $job;
		}

		if ( ! $job->is_finished() ) {
			return self::error( 'zipline_job_active', __( 'This job is still in progress. Cancel it before deleting it.', 'zipline' ), 409 );
		}

		try {
			$this->store()->delete( $job->id() );
		} catch ( JobException $e ) {
			return self::error( 'zipline_job_error', $e->getMessage(), 500 );
		}

		return self::no_store(
			rest_ensure_response(
				array(
					'deleted'  => true,
					'previous' => self::present( $job ),
				)
			)
		);
	}

	/**
	 * Returns the last lines of a job's log.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_log( $request ) {
		$job = $this->job( $request );

		if ( ! $job instanceof Job ) {
			return $job;
		}

		return self::no_store( rest_ensure_response( Pipelines::runner( $this->store() )->log( $job->id() )->entries( (int) $request['lines'] ) ) );
	}

	/**
	 * JSON schema of a job.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$string   = array( 'type' => 'string' );
		$nullable = array( 'type' => array( 'string', 'null' ) );
		$time     = array( 'type' => array( 'integer', 'null' ) );

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'zipline-job',
			'type'       => 'object',
			'properties' => array(
				'id'       => $string + array( 'description' => __( 'Job ID.', 'zipline' ) ),
				'type'     => array(
					'type' => 'string',
					'enum' => array( Pipelines::EXPORT, Pipelines::IMPORT, Pipelines::CHECK, Pipelines::ROLLBACK ),
				),
				'status'   => array(
					'type' => 'string',
					'enum' => array( Job::QUEUED, Job::RUNNING, Job::DONE, Job::FAILED, Job::CANCELLED ),
				),
				'step'     => $nullable + array( 'description' => __( 'Step in progress; null once all steps are done.', 'zipline' ) ),
				'steps'    => array(
					'type'  => 'array',
					'items' => $string,
				),
				'progress' => array(
					'type'        => 'number',
					'minimum'     => 0,
					'maximum'     => 1,
					'description' => __( 'Share of the whole job done.', 'zipline' ),
				),
				'message'  => $string,
				'error'    => $nullable,
				'created'  => array( 'type' => 'integer' ),
				'updated'  => array( 'type' => 'integer' ),
				'finished' => $time,
				'retry'    => array(
					'type'        => array( 'object', 'null' ),
					'description' => __( 'Set while the current step waits to be tried again after failing: the attempt that failed, the most allowed, and seconds until the next.', 'zipline' ),
					'properties'  => array(
						'attempt' => array( 'type' => 'integer' ),
						'of'      => array( 'type' => 'integer' ),
						'in'      => array( 'type' => 'integer' ),
					),
				),
				'origin'   => array(
					'type'        => 'string',
					'enum'        => array( 'local', 'remote' ),
					'description' => __( 'Who started the job: this site, or another site over a connection key.', 'zipline' ),
				),
				'result'   => array(
					'type'        => 'object',
					'description' => __( 'What the job has produced: the archive of an export; the source, warnings and swap state of an import.', 'zipline' ),
				),
				'token'    => $string + array( 'description' => __( 'Job token. Only in the response that creates the job.', 'zipline' ) ),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Schema of the options a job type takes.
	 *
	 * @param string $type Job type.
	 * @return array<string, mixed>
	 */
	private static function options_schema( string $type ): array {
		$flag = array( 'type' => 'boolean' );

		if ( Pipelines::ROLLBACK === $type ) {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'backup', 'confirm' ),
				'properties'           => array(
					'backup'  => array(
						'type'        => 'string',
						'pattern'     => '^zlb_[a-z0-9]{6}_$',
						'description' => __( 'Backup prefix, such as zlb_ab12cd_. Only the newest backup can be rolled back to.', 'zipline' ),
					),
					'confirm' => $flag + array( 'description' => __( 'Must be true: the rollback replaces this site’s database and files with the backup.', 'zipline' ) ),
				),
			);
		}

		if ( Pipelines::IMPORT === $type ) {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'archive', 'confirm' ),
				'properties'           => array(
					'archive'       => array(
						'type'        => 'string',
						'pattern'     => trim( Archives::NAME_PATTERN, '/' ),
						'description' => __( 'File name of an archive in Zipline’s storage folder.', 'zipline' ),
					),
					'confirm'       => $flag + array( 'description' => __( 'Must be true: the import replaces this site’s database and overwrites its files.', 'zipline' ) ),
					'replace_guids' => $flag,
				),
			);
		}

		$export = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'exclude'               => array(
					'type'     => 'array',
					'maxItems' => 200,
					'items'    => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 500,
					),
				),
				'skip_media'            => $flag,
				'skip_inactive_plugins' => $flag,
				'skip_inactive_themes'  => $flag,
				'skip_spam'             => $flag,
				'skip_revisions'        => $flag,
				'skip_transients'       => $flag,
			),
		);

		if ( Pipelines::PUSH === $type || Pipelines::PULL === $type ) {
			$export['required']   = array( 'connection', 'confirm' );
			$export['properties'] = array(
				'connection'    => array(
					'type'        => 'string',
					'pattern'     => trim( Connections::ID_PATTERN, '/' ),
					'description' => __( 'The other site, from GET /connections.', 'zipline' ),
				),
				'confirm'       => $flag + array( 'description' => __( 'Must be true: a push replaces the other site’s database and files; a pull replaces this site’s.', 'zipline' ) ),
				'replace_guids' => $flag,
				'keep_archive'  => $flag + array( 'description' => __( 'Keep the archive on this site afterwards.', 'zipline' ) ),
			) + $export['properties'];
		}

		return $export;
	}

	/**
	 * Export options as the steps read them.
	 *
	 * @param array<string, mixed> $options Validated options.
	 * @return array<string, mixed>
	 */
	private static function export_options( array $options ): array {
		$clean = array();

		foreach ( array( 'skip_media', 'skip_inactive_plugins', 'skip_inactive_themes', 'skip_spam', 'skip_revisions', 'skip_transients' ) as $flag ) {
			$clean[ $flag ] = ! empty( $options[ $flag ] );
		}

		$clean['exclude'] = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', (array) ( $options['exclude'] ?? array() ) ) ) ) ) );

		return $clean;
	}

	/**
	 * Push or pull options as the steps read them. A pull also gets the
	 * path its download goes to, which the import steps then read.
	 *
	 * @param string               $type    Pipelines::PUSH or Pipelines::PULL.
	 * @param array<string, mixed> $options Validated options.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function remote_options( string $type, array $options ) {
		if ( true !== ( $options['confirm'] ?? false ) ) {
			return Pipelines::PULL === $type
				? self::error( 'zipline_confirm_required', __( 'A pull replaces this site’s database and overwrites its files. Confirm it to continue.', 'zipline' ), 400 )
				: self::error( 'zipline_confirm_required', __( 'A push replaces the other site’s database and overwrites its files. Confirm it to continue.', 'zipline' ), 400 );
		}

		$connection = (string) ( $options['connection'] ?? '' );
		$found      = Connections::get( $connection );

		if ( null === $found ) {
			return self::error( 'zipline_connection_not_found', __( 'That connection does not exist. Add the other site on the Connections screen first.', 'zipline' ), 404 );
		}

		$clean = self::export_options( $options ) + array(
			'connection'    => $connection,
			'replace_guids' => ! empty( $options['replace_guids'] ),
			'keep_archive'  => ! empty( $options['keep_archive'] ),
		);

		if ( Pipelines::PULL === $type ) {
			$home             = (string) ( $found['site']['home'] ?? '' );
			$clean['archive'] = Archives::pull_path( '' !== $home ? $home : $found['key']['api'] );
		}

		return $clean;
	}

	/**
	 * Import options as the steps read them: the archive becomes a full path.
	 *
	 * @param array<string, mixed> $options Validated options.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function import_options( array $options ) {
		if ( true !== ( $options['confirm'] ?? false ) ) {
			return self::error( 'zipline_confirm_required', __( 'An import replaces this site’s database and overwrites its files. Confirm it to continue.', 'zipline' ), 400 );
		}

		$archive = Archives::find( (string) $options['archive'] );

		if ( null === $archive ) {
			return self::error( 'zipline_archive_not_found', __( 'That archive is not in Zipline’s storage folder.', 'zipline' ), 404 );
		}

		return array(
			'archive'       => $archive,
			'replace_guids' => ! empty( $options['replace_guids'] ),
		);
	}

	/**
	 * Rollback options, once the backup is known to be the newest and intact.
	 *
	 * @param array<string, mixed> $options Validated options.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function rollback_options( array $options ) {
		if ( true !== ( $options['confirm'] ?? false ) ) {
			return self::error( 'zipline_confirm_required', __( 'A rollback replaces this site’s database and files with the backup. Confirm it to continue.', 'zipline' ), 400 );
		}

		$backup  = (string) ( $options['backup'] ?? '' );
		$problem = Backups::rollback_problem( Targets::current(), $backup );

		if ( null !== $problem ) {
			return self::error( 'zipline_rollback_unavailable', $problem, 409 );
		}

		return array( 'backup' => $backup );
	}

	/**
	 * The job a request names.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return Job|\WP_Error
	 */
	private function job( $request ) {
		try {
			$job = $this->store()->load( (string) $request['id'] );
		} catch ( JobException $e ) {
			$job = null;
		}

		if ( null === $job || ( null !== $this->origin && $this->origin !== $job->option( 'origin' ) ) ) {
			return self::error( 'zipline_job_not_found', __( 'This job does not exist.', 'zipline' ), 404 );
		}

		return $job;
	}

	/**
	 * A job as the API shows it.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed>
	 */
	private static function present( Job $job ): array {
		return $job->summary() + array(
			'origin' => 'remote' === $job->option( 'origin' ) ? 'remote' : 'local',
			'result' => (object) Pipelines::result( $job ),
		);
	}

	/**
	 * Job storage.
	 */
	private function store(): JobStore {
		$this->store = $this->store ?? new JobStore();

		return $this->store;
	}

	/**
	 * Stops browsers, proxies and page caches from keeping job responses:
	 * token requests look anonymous to a cache, and progress changes by the second.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}

	/**
	 * Allows administrators only.
	 *
	 * @return true|\WP_Error
	 */
	private static function administrator() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage Zipline jobs.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * A REST error.
	 *
	 * @param string               $code    Error code.
	 * @param string               $message Message.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra data.
	 */
	private static function error( string $code, string $message, int $status, array $data = array() ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) + $data );
	}
}
