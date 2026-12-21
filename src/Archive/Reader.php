<?php
/**
 * Reads .zipline archives as a stream, resumable by entry offset.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Archive;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

/**
 * Lists and extracts entries.
 *
 * The entries() generator walks headers from any entry offset, so an
 * extraction can stop after any entry and continue from Entry::end_offset()
 * in a later request.
 * Every extracted part is checked against its CRC-32.
 */
final class Reader {

	/**
	 * Largest manifest read, stored or unpacked.
	 */
	private const MAX_MANIFEST_BYTES = 16777216;

	/**
	 * Compressed bytes inflated at a time.
	 */
	private const INFLATE_PIECE_BYTES = 16384;

	/**
	 * Archive file handle.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Offset where entries stop (the footer, or the end of an incomplete file).
	 *
	 * @var int
	 */
	private int $entries_end;

	/**
	 * Offset of the manifest entry, or null if the archive has no footer.
	 *
	 * @var int|null
	 */
	private ?int $manifest_offset;

	/**
	 * Opens an archive.
	 *
	 * @param string $path Archive path.
	 * @throws ArchiveException When the file is missing or not a .zipline archive.
	 */
	public function __construct( string $path ) {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false;

		if ( false === $handle ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: archive file path. */
					__( 'Cannot open the archive %s.', 'zipline' ),
					$path
				)
			);
		}

		$this->handle = $handle;

		if ( fread( $handle, strlen( Format::MAGIC ) ) !== Format::MAGIC ) {
			fclose( $handle );
			throw new ArchiveException( __( 'This is not a Zipline archive, or it was changed in transfer (for example by an FTP client in text mode).', 'zipline' ) );
		}

		$size   = (int) ( fstat( $handle )['size'] ?? 0 );
		$footer = null;

		if ( $size >= strlen( Format::MAGIC ) + Format::FOOTER_SIZE ) {
			fseek( $handle, $size - Format::FOOTER_SIZE );
			$footer = Format::unpack_footer( (string) fread( $handle, Format::FOOTER_SIZE ) );
		}

		$this->manifest_offset = null !== $footer && $footer >= strlen( Format::MAGIC ) && $footer < $size ? $footer : null;
		$this->entries_end     = null !== $this->manifest_offset ? $size - Format::FOOTER_SIZE : $size;
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * Whether the archive was finished (it has a footer and manifest).
	 */
	public function is_complete(): bool {
		return null !== $this->manifest_offset;
	}

	/**
	 * Offset of the first entry.
	 */
	public static function first_offset(): int {
		return strlen( Format::MAGIC );
	}

	/**
	 * The archive's manifest.
	 *
	 * @throws ArchiveException When the archive is incomplete or the manifest damaged.
	 */
	public function manifest(): Manifest {
		if ( null === $this->manifest_offset ) {
			throw new ArchiveException( __( 'The archive is incomplete: it has no manifest. The export or upload may have been cut off.', 'zipline' ) );
		}

		$entry = $this->entry_at( $this->manifest_offset );

		if ( null === $entry || Format::MANIFEST_PATH !== $entry->path ) {
			throw new ArchiveException( __( 'The archive is damaged: its manifest is missing.', 'zipline' ) );
		}

		// Read into memory, so kept to a size no real manifest comes near.
		if ( $entry->part_length > self::MAX_MANIFEST_BYTES || $entry->stored_size > self::MAX_MANIFEST_BYTES ) {
			throw new ArchiveException( __( 'The archive is damaged: its manifest is far too large.', 'zipline' ) );
		}

		return Manifest::from_json( $this->read( $entry ) );
	}

	/**
	 * Entries from an offset onwards, in order.
	 *
	 * @param int $from Entry offset: first_offset() or a previous Entry::end_offset().
	 * @return \Generator<int, Entry>
	 * @throws ArchiveException When a header is damaged.
	 */
	public function entries( int $from = 0 ): \Generator {
		$offset = max( self::first_offset(), $from );

		while ( true ) {
			$entry = $this->entry_at( $offset );

			if ( null === $entry ) {
				return;
			}

			yield $entry;

			$offset = $entry->end_offset();
		}
	}

	/**
	 * The entry whose header starts at an offset, or null at the end.
	 *
	 * @param int $offset Header offset.
	 * @throws ArchiveException When the header is damaged or runs past the end.
	 */
	public function entry_at( int $offset ): ?Entry {
		if ( $offset + Format::HEADER_SIZE > $this->entries_end ) {
			return null;
		}

		fseek( $this->handle, $offset );
		$header = (string) fread( $this->handle, Format::HEADER_SIZE );
		$length = Format::path_length( $header );
		$path   = $length > 0 ? (string) fread( $this->handle, $length ) : '';
		$entry  = Format::unpack_header( $header, $path, $offset + Format::HEADER_SIZE + $length );

		Format::validate_path( $entry->path );

		if ( $entry->end_offset() > $this->entries_end ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: path of a file inside the archive. */
					__( 'The archive is damaged or incomplete: %s is cut off.', 'zipline' ),
					$entry->path
				)
			);
		}

		return $entry;
	}

	/**
	 * An entry's original bytes, for small entries such as the manifest.
	 *
	 * @param Entry $entry Entry.
	 * @throws ArchiveException When the data is damaged.
	 */
	public function read( Entry $entry ): string {
		$output = '';

		$this->stream(
			$entry,
			static function ( string $chunk ) use ( &$output ): void {
				$output .= $chunk;
			}
		);

		return $output;
	}

	/**
	 * Writes an entry into place under a base folder.
	 *
	 * Parts land at their offset in the target file, so the parts of a big file
	 * can be extracted in separate requests. The target is created if needed.
	 *
	 * @param Entry  $entry  Entry.
	 * @param string $target Absolute path to write the file or directory to.
	 * @throws ArchiveException When the data is damaged or the target cannot be written.
	 */
	public function extract( Entry $entry, string $target ): void {
		if ( $entry->is_directory() ) {
			if ( ! is_dir( $target ) && ! mkdir( $target, 0755, true ) && ! is_dir( $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Streaming extraction; no WordPress dependency.
				throw new ArchiveException(
					sprintf(
						/* translators: %s: folder path. */
						__( 'Cannot create the folder %s.', 'zipline' ),
						$target
					)
				);
			}
			return;
		}

		$folder = dirname( $target );
		if ( ! is_dir( $folder ) && ! mkdir( $folder, 0755, true ) && ! is_dir( $folder ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Streaming extraction; no WordPress dependency.
			throw new ArchiveException(
				sprintf(
					/* translators: %s: folder path. */
					__( 'Cannot create the folder %s.', 'zipline' ),
					$folder
				)
			);
		}

		$output = fopen( $target, 0 === $entry->part_offset ? 'wb' : 'c+b' );

		if ( false === $output ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot write %s.', 'zipline' ),
					$target
				)
			);
		}

		try {
			fseek( $output, $entry->part_offset );

			$this->stream(
				$entry,
				static function ( string $chunk ) use ( $output, $target ): void {
					if ( fwrite( $output, $chunk ) !== strlen( $chunk ) ) {
						throw new ArchiveException(
							sprintf(
								/* translators: %s: file path. */
								__( 'Writing %s failed. The disk may be full.', 'zipline' ),
								$target
							)
						);
					}
				}
			);

			if ( $entry->is_last_part() ) {
				ftruncate( $output, $entry->file_size );
			}
		} finally {
			fclose( $output );
		}

		// Only the execute bits travel (a plugin's bundled helper program must
		// still run); other permissions follow this server's defaults.
		if ( $entry->is_last_part() && 0 !== ( $entry->mode & 0111 ) ) {
			$perms = (int) fileperms( $target ) & 0777;
			chmod( $target, $perms | ( ( $perms & 0444 ) >> 2 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Streaming extraction; no WordPress dependency.
		}

		if ( $entry->is_last_part() && $entry->mtime > 0 ) {
			touch( $target, $entry->mtime ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Keeps the original modification time.
		}
	}

	/**
	 * Streams an entry's original bytes to a callback, checking the CRC.
	 *
	 * @param Entry    $entry Entry.
	 * @param callable $sink  Receives each chunk.
	 * @phpstan-param callable(string): void $sink
	 * @throws ArchiveException When the data is damaged.
	 */
	private function stream( Entry $entry, callable $sink ): void {
		$crc       = hash_init( 'crc32b' );
		$remaining = $entry->stored_size;
		$length    = 0;
		$inflate   = $entry->is_compressed() ? inflate_init( ZLIB_ENCODING_RAW ) : null;
		// Compressed data is read in small pieces: deflate can grow about a
		// thousandfold, and one piece is inflated in memory at once.
		$piece = null === $inflate ? Format::CHUNK_BYTES : self::INFLATE_PIECE_BYTES;

		if ( false === $inflate ) {
			throw new ArchiveException( __( 'Cannot start decompression.', 'zipline' ) );
		}

		fseek( $this->handle, $entry->data_offset );

		while ( $remaining > 0 ) {
			$chunk = fread( $this->handle, min( $piece, $remaining ) );

			if ( false === $chunk || '' === $chunk ) {
				throw new ArchiveException(
					sprintf(
						/* translators: %s: path of a file inside the archive. */
						__( 'The archive is cut off inside %s.', 'zipline' ),
						$entry->path
					)
				);
			}

			$remaining -= strlen( $chunk );

			if ( null !== $inflate ) {
				$chunk = @inflate_add( $inflate, $chunk, 0 === $remaining ? ZLIB_FINISH : ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damaged data is reported below.

				if ( false === $chunk ) {
					throw new ArchiveException(
						sprintf(
							/* translators: %s: path of a file inside the archive. */
							__( 'The archive is damaged: %s cannot be decompressed.', 'zipline' ),
							$entry->path
						)
					);
				}
			}

			$length += strlen( $chunk );

			// Stop as soon as there is more than the entry says, before writing it:
			// a small archive must not fill the disk on its way to failing its checksum.
			if ( $length > $entry->part_length ) {
				throw new ArchiveException(
					sprintf(
						/* translators: %s: path of a file inside the archive. */
						__( 'The archive is damaged: %s does not match its checksum.', 'zipline' ),
						$entry->path
					)
				);
			}

			hash_update( $crc, $chunk );
			$sink( $chunk );
		}

		if ( $length !== $entry->part_length || (int) hexdec( hash_final( $crc ) ) !== $entry->crc32 ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: path of a file inside the archive. */
					__( 'The archive is damaged: %s does not match its checksum.', 'zipline' ),
					$entry->path
				)
			);
		}
	}
}
