<?php
/**
 * Writes .zipline archives, one part at a time, resumable after a crash.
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
 * Appends entries to an archive.
 *
 * Every add_* call writes one complete entry and flushes it; offset() is
 * then the committed size. A later request resumes with resume($path,
 * $offset), which cuts off anything a crashed request half-wrote.
 *
 * Files are streamed through in 1 MB chunks: the header is written with
 * placeholder sizes, the data is (optionally) deflated as it is read, and
 * the header is then rewritten with the real sizes and CRC. Memory use stays
 * flat whatever the file size.
 */
final class Writer {

	/**
	 * Archive file handle.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Committed archive size.
	 *
	 * @var int
	 */
	private int $committed;

	/**
	 * Opens an archive handle.
	 *
	 * @param resource $handle     Open archive.
	 * @param int      $committed  Committed size.
	 * @param int      $part_bytes Largest part per entry.
	 */
	private function __construct( $handle, int $committed, private readonly int $part_bytes ) {
		$this->handle    = $handle;
		$this->committed = $committed;
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Creates a new archive (overwriting any file at the path).
	 *
	 * @param string $path       Archive path.
	 * @param int    $part_bytes Largest part per entry.
	 * @throws ArchiveException When the file cannot be created.
	 */
	public static function create( string $path, int $part_bytes = Format::PART_BYTES ): self {
		$handle = fopen( $path, 'w+b' );

		if ( false === $handle ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: archive file path. */
					__( 'Cannot create the archive %s.', 'zipline' ),
					$path
				)
			);
		}

		$writer = new self( $handle, 0, max( 1, $part_bytes ) );
		$writer->write( Format::MAGIC );
		$writer->commit();

		return $writer;
	}

	/**
	 * Reopens an archive to continue writing at a committed offset.
	 *
	 * @param string $path       Archive path.
	 * @param int    $offset     Offset returned by offset() after the last completed entry.
	 * @param int    $part_bytes Largest part per entry.
	 * @throws ArchiveException When the archive is missing, not a .zipline file, or shorter than the offset.
	 */
	public static function resume( string $path, int $offset, int $part_bytes = Format::PART_BYTES ): self {
		$handle = is_file( $path ) ? fopen( $path, 'c+b' ) : false;

		if ( false === $handle ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: archive file path. */
					__( 'Cannot reopen the archive %s.', 'zipline' ),
					$path
				)
			);
		}

		$size = fstat( $handle )['size'] ?? 0;

		if ( fread( $handle, strlen( Format::MAGIC ) ) !== Format::MAGIC || $offset < strlen( Format::MAGIC ) || $offset > $size ) {
			fclose( $handle );
			throw new ArchiveException( __( 'Cannot resume: the archive does not match the saved progress.', 'zipline' ) );
		}

		ftruncate( $handle, $offset );
		fseek( $handle, $offset );

		return new self( $handle, $offset, max( 1, $part_bytes ) );
	}

	/**
	 * Committed archive size: resume from here.
	 */
	public function offset(): int {
		return $this->committed;
	}

	/**
	 * Adds one part of a file, starting at $from.
	 *
	 * Call again with the returned "next" offset until "done" is true. A file
	 * that shrinks while being read simply ends early.
	 *
	 * @param string $source       Absolute path of the file.
	 * @param string $archive_path Path inside the archive.
	 * @param int    $from         Offset in the file to start at.
	 * @return array{next: int, done: bool}
	 * @throws ArchiveException When the file cannot be read or the archive written.
	 */
	public function add_file( string $source, string $archive_path, int $from = 0 ): array {
		Format::validate_path( $archive_path );

		$input = is_file( $source ) && is_readable( $source ) ? fopen( $source, 'rb' ) : false;

		if ( false === $input ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot read %s.', 'zipline' ),
					$source
				)
			);
		}

		try {
			$stat = fstat( $input );
			$size = (int) ( $stat['size'] ?? 0 );

			if ( $from > 0 && $from >= $size ) {
				return array(
					'next' => $size,
					'done' => true,
				);
			}

			fseek( $input, $from );

			$wanted   = min( $this->part_bytes, $size - $from );
			$compress = $wanted > 0 && Format::can_compress() && Format::worth_compressing( $archive_path ) && self::compressible( $input, $from );
			$start    = $this->committed;
			$data     = $start + Format::HEADER_SIZE + strlen( $archive_path );

			// Placeholder header; rewritten below once sizes and CRC are known.
			$this->write( str_repeat( "\0", Format::HEADER_SIZE ) . $archive_path );

			[ $read, $crc ] = $this->copy( $input, $wanted, $compress );
			$stored         = (int) ftell( $this->handle ) - $data;

			if ( $compress && $stored >= $read ) {
				// Did not shrink (already-compressed data): store it as is instead.
				ftruncate( $this->handle, $data );
				fseek( $this->handle, $data );
				fseek( $input, $from );
				[ $read, $crc ] = $this->copy( $input, $read, false );
				$stored         = $read;
				$compress       = false;
			}

			$file_size = $read < $wanted ? $from + $read : $size;

			$entry = new Entry(
				$archive_path,
				$compress ? Format::FLAG_DEFLATE : 0,
				$from,
				$read,
				$stored,
				$file_size,
				(int) ( $stat['mtime'] ?? 0 ),
				(int) ( $stat['mode'] ?? 0644 ) & 0777,
				$crc
			);

			fseek( $this->handle, $start );
			$this->write( Format::pack_header( $entry ) );
			fseek( $this->handle, $data + $stored );
			$this->commit();

			return array(
				'next' => $from + $read,
				'done' => $from + $read >= $file_size,
			);
		} finally {
			fclose( $input );
		}
	}

	/**
	 * Adds an (empty) directory entry, so empty folders survive the move.
	 *
	 * @param string $archive_path Directory path inside the archive.
	 * @param int    $mtime        Modification time.
	 * @throws ArchiveException When the path is unsafe or the archive cannot be written.
	 */
	public function add_directory( string $archive_path, int $mtime = 0 ): void {
		$archive_path = rtrim( $archive_path, '/' );
		Format::validate_path( $archive_path );

		$this->write( Format::pack_header( new Entry( $archive_path, Format::FLAG_DIRECTORY, 0, 0, 0, 0, $mtime, 0755, 0 ) ) . $archive_path );
		$this->commit();
	}

	/**
	 * Adds an entry from a string (for small internal records such as the manifest).
	 *
	 * @param string $archive_path Path inside the archive.
	 * @param string $contents     Contents.
	 * @throws ArchiveException When the path is unsafe or the archive cannot be written.
	 */
	public function add_string( string $archive_path, string $contents ): void {
		Format::validate_path( $archive_path );

		$length   = strlen( $contents );
		$stored   = $contents;
		$flags    = 0;
		$deflated = $length > 0 && Format::can_compress() ? gzdeflate( $contents, 6 ) : false;

		if ( false !== $deflated && strlen( $deflated ) < $length ) {
			$stored = $deflated;
			$flags  = Format::FLAG_DEFLATE;
		}

		$entry = new Entry( $archive_path, $flags, 0, $length, strlen( $stored ), $length, time(), 0644, (int) hexdec( hash( 'crc32b', $contents ) ) );

		$this->write( Format::pack_header( $entry ) . $archive_path . $stored );
		$this->commit();
	}

	/**
	 * Writes the manifest and the footer. Nothing may be added afterwards.
	 *
	 * @param Manifest $manifest Manifest.
	 * @throws ArchiveException When the archive cannot be written.
	 */
	public function finish( Manifest $manifest ): void {
		$offset = $this->committed;

		$this->add_string( Format::MANIFEST_PATH, $manifest->to_json() );
		$this->write( Format::pack_footer( $offset ) );
		$this->commit();
	}

	/**
	 * Closes the archive.
	 */
	public function close(): void {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * Whether a sample at the start of the part shrinks by at least 5%.
	 *
	 * Saves deflating, then re-copying, whole parts of data that will not
	 * compress (archives, encrypted or already-compressed files with unusual
	 * extensions).
	 *
	 * @param resource $input Source.
	 * @param int      $from  Part start; the stream is left positioned there.
	 */
	private static function compressible( $input, int $from ): bool {
		$sample = (string) fread( $input, 65536 );
		fseek( $input, $from );

		if ( strlen( $sample ) < 512 ) {
			return true;
		}

		$deflated = gzdeflate( $sample, 1 );

		return false !== $deflated && strlen( $deflated ) < 0.95 * strlen( $sample );
	}

	/**
	 * Streams up to $length bytes from $input into the archive.
	 *
	 * @param resource $input    Source, positioned at the start of the part.
	 * @param int      $length   Bytes to copy.
	 * @param bool     $compress Whether to deflate.
	 * @return array{0: int, 1: int} Bytes read, and their CRC-32.
	 * @throws ArchiveException When compression or writing fails.
	 */
	private function copy( $input, int $length, bool $compress ): array {
		$crc     = hash_init( 'crc32b' );
		$read    = 0;
		$deflate = $compress ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) ) : false;

		if ( $compress && false === $deflate ) {
			throw new ArchiveException( __( 'Cannot start compression.', 'zipline' ) );
		}

		while ( $read < $length ) {
			$chunk = fread( $input, min( Format::CHUNK_BYTES, $length - $read ) );

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$read += strlen( $chunk );
			hash_update( $crc, $chunk );
			$this->write( $deflate ? (string) deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH ) : $chunk );
		}

		if ( $deflate ) {
			$this->write( (string) deflate_add( $deflate, '', ZLIB_FINISH ) );
		}

		return array( $read, (int) hexdec( hash_final( $crc ) ) );
	}

	/**
	 * Writes all bytes or fails.
	 *
	 * @param string $data Bytes.
	 * @throws ArchiveException When the write fails (usually a full disk).
	 */
	private function write( string $data ): void {
		if ( '' !== $data && fwrite( $this->handle, $data ) !== strlen( $data ) ) {
			throw new ArchiveException( __( 'Writing the archive failed. The disk may be full.', 'zipline' ) );
		}
	}

	/**
	 * Flushes and records the committed size.
	 */
	private function commit(): void {
		fflush( $this->handle );
		$this->committed = (int) ftell( $this->handle );
	}
}
