<?php
/**
 * Archives sent to this site in chunks.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Archive\Format;
use Zipline\Archive\Reader;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * An upload is a pair of files in the storage folder's uploads/: <id>.json
 * (name and size) and <id>.part (the bytes so far). Each chunk names the
 * offset it starts at, and the server only appends at its own current size,
 * so a chunk sent twice, out of order or after a dropped connection is
 * refused with the right offset instead of corrupting the file; the browser
 * carries on from there, even after a page reload.
 *
 * Every chunk carries its SHA-256; a chunk damaged on the way is refused
 * before it is written, and the browser sends it again. The first chunk must
 * start like a Zipline archive, so a wrong file is turned away at once
 * rather than after gigabytes. When the last byte arrives the archive's
 * footer and manifest are read; only then is the part file renamed to a
 * .zipline archive in the same folder, where Archives::find() looks for it.
 */
final class Uploads {

	public const ID_PATTERN = '/^[a-f0-9]{16}$/';

	/**
	 * Unfinished uploads older than this are removed when a new one starts.
	 */
	public const STALE_SECONDS = 2 * 86400;

	/**
	 * Largest archive accepted (1 TB): a sanity limit, not a feature.
	 */
	private const MAX_SIZE = 1099511627776;

	/**
	 * Storage folder (uploads/ is inside it).
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Creates the store.
	 *
	 * @param string|null $root Storage folder (default: Storage::path()).
	 */
	public function __construct( ?string $root = null ) {
		$this->root = rtrim( $root ?? Storage::path(), '/' );
	}

	/**
	 * Starts an upload.
	 *
	 * @param string   $name Original file name.
	 * @param int      $size Size in bytes.
	 * @param int|null $free Free disk space, when known.
	 * @return array{id: string, name: string, size: int, offset: int}
	 * @throws UploadException When the file cannot be accepted.
	 */
	public function create( string $name, int $size, ?int $free = null ): array {
		if ( ! str_ends_with( strtolower( $name ), '.zipline' ) ) {
			throw new UploadException( __( 'Only .zipline archives can be uploaded.', 'zipline' ), 'zipline_upload_type', 400 );
		}

		if ( $size <= 0 || $size > self::MAX_SIZE ) {
			throw new UploadException( __( 'That file is empty or too large.', 'zipline' ), 'zipline_upload_size', 400 );
		}

		// The archive itself, then its unpacked database and files during import.
		if ( null !== $free && $free < $size ) {
			throw new UploadException(
				sprintf(
					/* translators: 1: size of the archive, such as 53.0 MB, 2: free disk space, such as 12.4 MB. */
					__( 'The archive is %1$s, but only %2$s of disk space is free here.', 'zipline' ),
					Bytes::format( $size ),
					Bytes::format( $free )
				),
				'zipline_upload_disk',
				507
			);
		}

		$this->prune();

		$id   = bin2hex( random_bytes( 8 ) );
		$meta = array(
			'id'      => $id,
			'name'    => $name,
			'size'    => $size,
			'created' => time(),
		);

		if ( ! is_dir( $this->dir() ) || false === file_put_contents( $this->file( $id, 'json' ), (string) wp_json_encode( $meta ) ) || false === file_put_contents( $this->file( $id, 'part' ), '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder.
			throw new UploadException( __( 'Zipline cannot write to its storage folder.', 'zipline' ), 'zipline_storage', 500 );
		}

		return $this->status( $id );
	}

	/**
	 * Where an upload stands.
	 *
	 * @param string $id Upload ID.
	 * @return array{id: string, name: string, size: int, offset: int}
	 * @throws UploadException When there is no such upload.
	 */
	public function status( string $id ): array {
		$meta = $this->meta( $id );
		clearstatcache( true, $this->file( $id, 'part' ) );

		return array(
			'id'     => $id,
			'name'   => $meta['name'],
			'size'   => $meta['size'],
			'offset' => (int) filesize( $this->file( $id, 'part' ) ),
		);
	}

	/**
	 * Appends a chunk; finishes the upload with the last one.
	 *
	 * @param string $id       Upload ID.
	 * @param int    $offset   Where the chunk starts.
	 * @param string $bytes    The chunk.
	 * @param string $checksum The chunk's SHA-256, as 64 hex digits.
	 * @return array{id: string, name: string, size: int, offset: int, archive?: string}
	 * @throws UploadException When the chunk is damaged, does not fit, or the finished file is not an archive.
	 */
	public function append( string $id, int $offset, string $bytes, string $checksum ): array {
		$meta = $this->meta( $id );
		$part = $this->file( $id, 'part' );

		if ( ! hash_equals( hash( 'sha256', $bytes ), strtolower( $checksum ) ) ) {
			throw new UploadException( __( 'This chunk was damaged on the way (its checksum does not match). Sending it again.', 'zipline' ), 'zipline_upload_checksum', 422, $offset );
		}

		if ( 0 === $offset && ! str_starts_with( $bytes, Format::MAGIC ) ) {
			$this->cancel( $id );
			throw new UploadException(
				sprintf(
					/* translators: %s: name of the uploaded file. */
					__( '%s is not a Zipline archive. Export the other site with Zipline and upload that file.', 'zipline' ),
					$meta['name']
				),
				'zipline_upload_type',
				415
			);
		}

		$handle = fopen( $part, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appending chunks; WP_Filesystem cannot.

		if ( false === $handle ) {
			throw new UploadException( __( 'Zipline cannot write to its storage folder.', 'zipline' ), 'zipline_storage', 500 );
		}

		try {
			// Two tabs sending the same file must not interleave.
			if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
				throw new UploadException( __( 'Another request is writing this upload. Try again in a moment.', 'zipline' ), 'zipline_upload_busy', 409, $offset );
			}

			$current = (int) fstat( $handle )['size'];

			if ( $offset !== $current ) {
				throw new UploadException(
					sprintf(
						/* translators: 1: byte offset where the chunk starts, 2: number of bytes the server already has. */
						__( 'This chunk starts at byte %1$d, but the server has %2$d.', 'zipline' ),
						$offset,
						$current
					),
					'zipline_upload_offset',
					409,
					$current
				);
			}

			if ( '' === $bytes || $current + strlen( $bytes ) > $meta['size'] ) {
				throw new UploadException( __( 'This chunk does not fit the file.', 'zipline' ), 'zipline_upload_chunk', 400, $current );
			}

			fseek( $handle, $current );
			$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See fopen.
			fflush( $handle );

			if ( strlen( $bytes ) !== $written ) {
				ftruncate( $handle, $current );
				throw new UploadException( __( 'The chunk could not be saved. The disk may be full.', 'zipline' ), 'zipline_upload_disk', 507, $current );
			}
		} finally {
			flock( $handle, LOCK_UN );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen.
		}

		$status = $this->status( $id );

		if ( $status['offset'] < $status['size'] ) {
			return $status;
		}

		try {
			( new Reader( $part ) )->manifest();
		} catch ( \Throwable $e ) {
			$this->cancel( $id );
			throw new UploadException(
				sprintf(
					/* translators: %s: the reason, an error message. */
					__( 'The upload finished, but the file is not a complete Zipline archive: %s', 'zipline' ),
					$e->getMessage()
				),
				'zipline_upload_invalid',
				422
			);
		}

		$name = Archives::unique_name( $meta['name'], $this->root );

		if ( ! rename( $part, $this->dir() . '/' . $name ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder.
			throw new UploadException( __( 'The upload is complete but could not be saved as an archive.', 'zipline' ), 'zipline_storage', 500 );
		}

		wp_delete_file( $this->file( $id, 'json' ) );

		return $status + array( 'archive' => $name );
	}

	/**
	 * Abandons an upload.
	 *
	 * @param string $id Upload ID.
	 * @throws UploadException When the ID is invalid.
	 */
	public function cancel( string $id ): void {
		wp_delete_file( $this->file( $id, 'part' ) );
		wp_delete_file( $this->file( $id, 'json' ) );
	}

	/**
	 * Removes unfinished uploads nobody has touched for STALE_SECONDS.
	 *
	 * @param int|null $now Current time (default: time()).
	 */
	public function prune( ?int $now = null ): void {
		$now = $now ?? time();

		foreach ( (array) glob( $this->dir() . '/*.json' ) as $file ) {
			$id   = basename( (string) $file, '.json' );
			$part = $this->dir() . '/' . $id . '.part';
			$last = max( (int) @filemtime( (string) $file ), is_file( $part ) ? (int) filemtime( $part ) : 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- May vanish meanwhile.

			if ( 1 === preg_match( self::ID_PATTERN, $id ) && $now - $last > self::STALE_SECONDS ) {
				wp_delete_file( $part );
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * An upload's name and size.
	 *
	 * @param string $id Upload ID.
	 * @return array{name: string, size: int}
	 * @throws UploadException When there is no such upload.
	 */
	private function meta( string $id ): array {
		$file = $this->file( $id, 'json' );
		$json = is_file( $file ) && is_file( $this->file( $id, 'part' ) ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$meta = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $meta ) || ! isset( $meta['name'], $meta['size'] ) ) {
			throw new UploadException( __( 'This upload does not exist. It may have finished or expired.', 'zipline' ), 'zipline_upload_not_found', 404 );
		}

		return array(
			'name' => (string) $meta['name'],
			'size' => (int) $meta['size'],
		);
	}

	/**
	 * The uploads folder.
	 */
	private function dir(): string {
		return $this->root . '/uploads';
	}

	/**
	 * One of an upload's files.
	 *
	 * @param string $id        Upload ID.
	 * @param string $extension "json" or "part".
	 * @throws UploadException When the ID is invalid.
	 */
	private function file( string $id, string $extension ): string {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new UploadException( __( 'Invalid upload ID.', 'zipline' ), 'zipline_upload_not_found', 404 );
		}

		return $this->dir() . '/' . $id . '.' . $extension;
	}
}
