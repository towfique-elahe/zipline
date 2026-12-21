<?php
/**
 * /zipline/v1/remote: what another site calls to push to or pull from this one.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Database\EngineDetector;
use Zipline\Jobs\JobStore;
use Zipline\Jobs\Pipelines;
use Zipline\Remote\Auth;
use Zipline\Remote\RawBody;
use Zipline\Remote\SiteKey;
use Zipline\Support\ArchiveInUseException;
use Zipline\Support\Archives;
use Zipline\Support\Compatibility;
use Zipline\Support\Limits;
use Zipline\Support\Settings;
use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread

/**
 * Every route takes only requests signed with this site's connection key
 * (Remote\Auth), and every answer is signed. The other site always starts
 * the conversation, since a Studio site on a laptop cannot be reached.
 *
 * - POST   /remote/handshake                   who this site is and what it can take
 *
 * Push (the other site sends an archive, then has it imported):
 * - POST   /remote/uploads                     {name, size}: start an upload
 * - GET    /remote/uploads/{id}                bytes received so far (to resume)
 * - POST   /remote/uploads/{id}?offset=N       one chunk as the raw body, with its
 *                                              SHA-256 in X-Zipline-Chunk-Sha256
 * - DELETE /remote/uploads/{id}                abandon it
 *
 * Pull (the other site has this one export, then downloads the archive):
 * - GET    /remote/archives/{name}             name, size and date of an archive
 * - GET    /remote/archives/{name}/chunk       ?offset=N&length=M: raw bytes
 * - DELETE /remote/archives/{name}             delete it once downloaded
 *
 * Jobs, driven by the other site as the admin screen drives them here:
 * - POST   /remote/jobs                        {type: export|import, options}
 * - GET    /remote/jobs/{id}                   progress
 * - POST   /remote/jobs/{id}/tick              work for one slice
 * - POST   /remote/jobs/{id}/cancel            cancel
 * - POST   /remote/jobs/{id}/undo              roll back a finished import
 * - GET    /remote/jobs/{id}/log               the log
 *
 * Uploads and jobs work as under /uploads and /jobs, with the same answers
 * and errors. Jobs started here are marked as remote; this site's
 * administrators see them in their history, and the other site sees only
 * those. Job tokens are never sent back: the key already authorizes the
 * other site, and over plain HTTP a token could be read on the way.
 */
final class RemoteController extends \WP_REST_Controller {

	/**
	 * Version of this protocol. The other site checks it in the handshake.
	 */
	public const PROTOCOL = 1;

	/**
	 * Largest archive chunk sent per request.
	 */
	private const MAX_DOWNLOAD_CHUNK = 8388608;

	/**
	 * Smallest chunk size offered.
	 */
	private const MIN_DOWNLOAD_CHUNK = 262144;

	/**
	 * Job routes, run for remote jobs only.
	 *
	 * @var JobsController
	 */
	private JobsController $jobs;

	/**
	 * Upload routes.
	 *
	 * @var UploadsController
	 */
	private UploadsController $uploads;

	/**
	 * Sets the namespace and route base.
	 *
	 * @param JobStore|null $store Job storage (default: the storage folder's jobs/).
	 */
	public function __construct( private readonly ?JobStore $store = null ) {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'remote';
		$this->jobs      = new JobsController( $store, 'remote' );
		$this->uploads   = new UploadsController();
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$base    = '/' . $this->rest_base;
		$auth    = array( Auth::class, 'check' );
		$job     = $base . '/jobs/(?P<id>[a-z]+-\d{8}-[a-f0-9]{6})';
		$upload  = $base . '/uploads/(?P<id>[a-f0-9]{16})';
		$archive = $base . '/archives/(?P<name>[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.zipline)';
		$route   = fn( string $path, string $methods, callable $callback, array $args = array() ): bool => register_rest_route(
			$this->namespace,
			$path,
			array(
				array(
					'methods'             => $methods,
					'callback'            => $callback,
					'permission_callback' => $auth,
					'args'                => $args,
				),
			)
		);

		$route( $base . '/handshake', \WP_REST_Server::CREATABLE, array( $this, 'handshake' ) );

		$route(
			$base . '/uploads',
			\WP_REST_Server::CREATABLE,
			array( $this->uploads, 'create_item' ),
			array(
				'name' => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
					'maxLength' => 255,
				),
				'size' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 1,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			$upload,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this->uploads, 'get_item' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this->uploads, 'append' ),
					'permission_callback' => $auth,
					'args'                => array(
						'offset' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this->uploads, 'delete_item' ),
					'permission_callback' => $auth,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$archive,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_archive' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_archive' ),
					'permission_callback' => $auth,
				),
			)
		);
		$route(
			$archive . '/chunk',
			\WP_REST_Server::READABLE,
			array( $this, 'get_chunk' ),
			array(
				'offset' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 0,
				),
				'length' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			)
		);

		$route(
			$base . '/jobs',
			\WP_REST_Server::CREATABLE,
			array( $this, 'create_job' ),
			array(
				'type'    => array(
					'type'     => 'string',
					'enum'     => array( Pipelines::EXPORT, Pipelines::IMPORT ),
					'required' => true,
				),
				'options' => array(
					'type'    => 'object',
					'default' => array(),
				),
			)
		);
		$route( $job, \WP_REST_Server::READABLE, array( $this->jobs, 'get_item' ) );
		$route(
			$job . '/tick',
			\WP_REST_Server::CREATABLE,
			array( $this->jobs, 'tick_item' ),
			array(
				'seconds' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => (int) Limits::MAX_SLICE_SECONDS,
				),
			)
		);
		$route( $job . '/cancel', \WP_REST_Server::CREATABLE, array( $this->jobs, 'cancel_item' ) );
		$route( $job . '/undo', \WP_REST_Server::CREATABLE, array( $this, 'undo_job' ) );
		$route(
			$job . '/log',
			\WP_REST_Server::READABLE,
			array( $this->jobs, 'get_log' ),
			array(
				'lines' => array(
					'type'    => 'integer',
					'default' => 200,
					'minimum' => 1,
					'maximum' => 2000,
				),
			)
		);
	}

	/**
	 * Who this site is and what it can take, so the other site can check
	 * before it starts: versions, database engine and table prefix, free
	 * disk space, chunk sizes, PHP's limits, this site's clock, and any job
	 * in progress.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function handshake( $request ) {
		global $wpdb, $wp_version;

		$free   = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		$active = ( $this->store ?? new JobStore() )->active();
		$key    = SiteKey::get();

		return rest_ensure_response(
			array(
				'protocol'  => self::PROTOCOL,
				'zipline'   => ZIPLINE_VERSION,
				'site'      => array(
					'name'    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					'home'    => home_url(),
					'siteurl' => site_url(),
					'api'     => SiteKey::api(),
				),
				'wordpress' => (string) $wp_version,
				'php'       => PHP_VERSION,
				'engine'    => EngineDetector::detect()->to_array(),
				'prefix'    => $wpdb->prefix,
				'multisite' => is_multisite(),
				'storage'   => array(
					'ready' => Storage::ensure(),
					'free'  => false === $free ? null : (int) $free,
				),
				'limits'    => array(
					'upload_chunk'        => UploadsController::chunk_size(),
					'download_chunk'      => self::download_chunk(),
					'slice_seconds'       => (int) round( Limits::deadline( 0.0, null, (float) Settings::get()['slice_seconds'] ) ),
					'max_execution_time'  => (int) ini_get( 'max_execution_time' ),
					'memory_limit'        => (string) ini_get( 'memory_limit' ),
					'post_max_size'       => (string) ini_get( 'post_max_size' ),
					'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
				),
				'key'       => array(
					'id'      => $key?->id,
					'expires' => $key?->expires,
				),
				'checks'    => Compatibility::checks( false ),
				'time'      => time(),
				'job'       => null === $active ? null : array(
					'id'     => $active->id(),
					'type'   => $active->type(),
					'origin' => 'remote' === $active->option( 'origin' ) ? 'remote' : 'local',
				),
			)
		);
	}

	/**
	 * Starts an export or import.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_job( $request ) {
		return self::without_token( $this->jobs->create_item( $request ) );
	}

	/**
	 * Undoes a finished import that the other site started.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo_job( $request ) {
		return self::without_token( $this->jobs->undo_item( $request ) );
	}

	/**
	 * An archive's name, size and date.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_archive( $request ) {
		$path = Archives::find( (string) $request['name'] );

		if ( null === $path ) {
			return self::archive_not_found();
		}

		clearstatcache( true, $path );

		return rest_ensure_response(
			array(
				'name'     => basename( $path ),
				'size'     => (int) filesize( $path ),
				'modified' => (int) filemtime( $path ),
				'chunk'    => self::download_chunk(),
			)
		);
	}

	/**
	 * Part of an archive, as raw bytes: from ?offset=, at most ?length= bytes
	 * and never more than this site's download chunk. The answer's
	 * X-Zipline-Offset and X-Zipline-Size headers repeat where the part
	 * starts and how big the archive is.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_chunk( $request ) {
		$path = Archives::find( (string) $request['name'] );

		if ( null === $path ) {
			return self::archive_not_found();
		}

		$writer = Archives::in_use( $path, $this->store );

		if ( null !== $writer && Pipelines::EXPORT === $writer->type() ) {
			return new \WP_Error( 'zipline_archive_in_use', __( 'This archive is still being written. Wait for the export to finish.', 'zipline' ), array( 'status' => 409 ) );
		}

		clearstatcache( true, $path );

		$size   = (int) filesize( $path );
		$offset = (int) $request['offset'];

		if ( $offset >= $size ) {
			return new \WP_Error(
				'zipline_range',
				__( 'That part of the archive does not exist.', 'zipline' ),
				array(
					'status' => 416,
					'size'   => $size,
				)
			);
		}

		$length = min( $size - $offset, self::download_chunk(), null === $request['length'] ? PHP_INT_MAX : (int) $request['length'] );
		$handle = fopen( $path, 'rb' );

		if ( false === $handle || 0 !== fseek( $handle, $offset ) ) {
			return new \WP_Error( 'zipline_archive_unreadable', __( 'The archive cannot be read.', 'zipline' ), array( 'status' => 500 ) );
		}

		$bytes = '';
		$left  = $length;

		while ( $left > 0 && ! feof( $handle ) ) {
			$read = fread( $handle, $left );

			if ( false === $read || '' === $read ) {
				break;
			}

			$bytes .= $read;
			$left  -= strlen( $read );
		}

		fclose( $handle );

		$response = new \WP_REST_Response( new RawBody( $bytes ) );
		$response->header( 'X-Zipline-Offset', (string) $offset );
		$response->header( 'X-Zipline-Size', (string) $size );

		return $response;
	}

	/**
	 * Deletes an archive, unless a job is using it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_archive( $request ) {
		$path = Archives::find( (string) $request['name'] );

		if ( null === $path ) {
			return self::archive_not_found();
		}

		try {
			Archives::delete( $path, $this->store );
		} catch ( ArchiveInUseException $e ) {
			return new \WP_Error(
				'zipline_archive_in_use',
				sprintf(
					/* translators: %s: job ID. */
					__( 'Job %s is using this archive.', 'zipline' ),
					$e->job
				),
				array( 'status' => 409 )
			);
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'zipline_archive_delete_failed', __( 'The archive could not be deleted.', 'zipline' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Bytes of archive sent per request: under an eighth of memory_limit
	 * (the chunk is held in memory to sign it), at most 8 MB.
	 */
	public static function download_chunk(): int {
		$memory = Limits::to_bytes( (string) ini_get( 'memory_limit' ) );
		$chunk  = $memory > 0 ? min( self::MAX_DOWNLOAD_CHUNK, intdiv( $memory, 8 ) ) : self::MAX_DOWNLOAD_CHUNK;

		return max( self::MIN_DOWNLOAD_CHUNK, $chunk );
	}

	/**
	 * Takes the job token out of a job answer.
	 *
	 * @param \WP_REST_Response|\WP_Error $response Answer.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function without_token( $response ) {
		if ( $response instanceof \WP_REST_Response ) {
			$data = $response->get_data();

			if ( is_array( $data ) ) {
				unset( $data['token'] );
				$response->set_data( $data );
			}

			$response->set_headers( array_diff_key( $response->get_headers(), array( 'Location' => true ) ) );
		}

		return $response;
	}

	/**
	 * The answer for an archive that is not there.
	 */
	private static function archive_not_found(): \WP_Error {
		return new \WP_Error( 'zipline_archive_not_found', __( 'That archive is not in Zipline’s storage folder.', 'zipline' ), array( 'status' => 404 ) );
	}
}
