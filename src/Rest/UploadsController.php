<?php
/**
 * /zipline/v1/uploads: send a .zipline archive to this site in chunks.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Rest;

use Zipline\Support\Limits;
use Zipline\Support\Settings;
use Zipline\Support\Storage;
use Zipline\Support\UploadException;
use Zipline\Support\Uploads;

defined( 'ABSPATH' ) || exit;

/**
 * Archives can be many GB, far beyond upload_max_filesize, so the browser
 * sends them in chunks small enough for this server:
 *
 * - POST   /uploads                 {name, size}: start; returns the upload ID and chunk size
 * - GET    /uploads/{id}            how many bytes the server has (to resume)
 * - POST   /uploads/{id}?offset=N   one chunk as the raw request body, with its SHA-256 in
 *                                   X-Zipline-Chunk-Sha256; the last one turns the upload
 *                                   into an archive and returns its name
 * - DELETE /uploads/{id}            abandon the upload
 *
 * A chunk at the wrong offset is refused with 409 and the server's offset;
 * a damaged chunk with 422; a file that is not a Zipline archive with 415
 * (on its first chunk) or 422 (once complete). Administrators only.
 */
final class UploadsController extends \WP_REST_Controller {

	/**
	 * Header carrying a chunk's SHA-256.
	 */
	public const CHECKSUM_HEADER = 'X-Zipline-Chunk-Sha256';

	/**
	 * Largest chunk asked for, whatever the server allows.
	 */
	private const MAX_CHUNK = 8388608;

	/**
	 * Smallest chunk asked for.
	 */
	private const MIN_CHUNK = 262144;

	/**
	 * Sets the namespace and route base.
	 *
	 * @param Uploads|null $uploads Upload store (default: the storage folder's).
	 */
	public function __construct( private ?Uploads $uploads = null ) {
		$this->namespace = 'zipline/v1';
		$this->rest_base = 'uploads';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$item = '/' . $this->rest_base . '/(?P<id>[a-f0-9]{16})';

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'name' => array(
							'description' => __( 'The archive’s file name.', 'zipline' ),
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 255,
						),
						'size' => array(
							'description' => __( 'The archive’s size in bytes.', 'zipline' ),
							'type'        => 'integer',
							'required'    => true,
							'minimum'     => 1,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$item,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'append' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'offset' => array(
							'description' => __( 'Byte at which this chunk starts.', 'zipline' ),
							'type'        => 'integer',
							'required'    => true,
							'minimum'     => 0,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
	}

	/**
	 * Only administrators may upload archives.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permissions_check( $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to upload Zipline archives.', 'zipline' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Starts an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		if ( ! Storage::ensure() ) {
			return new \WP_Error( 'zipline_storage', __( 'Zipline cannot create its storage folder. Make sure wp-content is writable.', 'zipline' ), array( 'status' => 500 ) );
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.

		try {
			$status = $this->uploads()->create( (string) $request['name'], (int) $request['size'], false === $free ? null : (int) $free );
		} catch ( UploadException $e ) {
			return self::error( $e );
		}

		$response = self::respond( $status );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Where an upload stands.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		try {
			return self::respond( $this->uploads()->status( (string) $request['id'] ) );
		} catch ( UploadException $e ) {
			return self::error( $e );
		}
	}

	/**
	 * Appends one chunk, sent as the raw request body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function append( $request ) {
		$body = $request->get_body();

		if ( '' === $body ) {
			// PHP drops bodies larger than post_max_size without a word.
			return new \WP_Error(
				'zipline_upload_empty',
				__( 'The chunk arrived empty. It may be larger than this server accepts.', 'zipline' ),
				array(
					'status'    => 413,
					'chunkSize' => self::chunk_size(),
				)
			);
		}

		$checksum = trim( (string) $request->get_header( self::CHECKSUM_HEADER ) );

		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/i', $checksum ) ) {
			return new \WP_Error(
				'zipline_upload_checksum_missing',
				sprintf(
					/* translators: %s: HTTP header name, such as X-Zipline-Chunk-Sha256. */
					__( 'Send each chunk with its SHA-256 in the %s header.', 'zipline' ),
					self::CHECKSUM_HEADER
				),
				array( 'status' => 400 )
			);
		}

		try {
			return self::respond( $this->uploads()->append( (string) $request['id'], (int) $request['offset'], $body, $checksum ) );
		} catch ( UploadException $e ) {
			return self::error( $e );
		}
	}

	/**
	 * Abandons an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		try {
			$this->uploads()->cancel( (string) $request['id'] );
		} catch ( UploadException $e ) {
			return self::error( $e );
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * The chunk size this server can take: under post_max_size and a small
	 * share of memory_limit (the body is held in memory), at most 8 MB, or
	 * the upload_chunk_mb setting when one is set. The browser halves it if a
	 * proxy still refuses a chunk.
	 */
	public static function chunk_size(): int {
		$cap   = function_exists( 'get_option' ) ? Settings::get()['upload_chunk_mb'] : 0;
		$sizes = array( $cap > 0 ? $cap * 1048576 : self::MAX_CHUNK );
		$post  = Limits::to_bytes( (string) ini_get( 'post_max_size' ) );
		$mem   = Limits::to_bytes( (string) ini_get( 'memory_limit' ) );

		if ( $post > 0 ) {
			$sizes[] = (int) ( $post * 0.9 );
		}
		if ( $mem > 0 ) {
			$sizes[] = intdiv( $mem, 8 );
		}

		return max( self::MIN_CHUNK, min( $sizes ) );
	}

	/**
	 * An upload's state as JSON.
	 *
	 * @param array<string, mixed> $status Upload state.
	 */
	private static function respond( array $status ): \WP_REST_Response {
		$response = rest_ensure_response( $status + array( 'chunkSize' => self::chunk_size() ) );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0' );

		return $response;
	}

	/**
	 * An UploadException as a REST error.
	 *
	 * @param UploadException $e Exception.
	 */
	private static function error( UploadException $e ): \WP_Error {
		$data = array( 'status' => $e->status );

		if ( null !== $e->offset ) {
			$data['offset'] = $e->offset;
		}

		return new \WP_Error( $e->error_code, $e->getMessage(), $data );
	}

	/**
	 * Upload store.
	 */
	private function uploads(): Uploads {
		$this->uploads = $this->uploads ?? new Uploads();

		return $this->uploads;
	}
}
