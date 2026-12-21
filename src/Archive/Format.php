<?php
/**
 * The .zipline archive format: constants, header layout and path rules.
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

/**
 * Constants and helpers for the .zipline format.
 *
 * Layout of a .zipline file (all integers big-endian):
 *
 *     magic      8 bytes  "ZPLN\x01\r\n\x1a" (the \r\n and \x1a catch text-mode transfers)
 *     entries    one after another, each:
 *       marker       2 bytes  "ZE"
 *       flags        1 byte   FLAG_DEFLATE, FLAG_DIRECTORY
 *       path length  2 bytes
 *       part offset  8 bytes  where this part starts in the original file
 *       part length  8 bytes  bytes of the original file in this part
 *       stored size  8 bytes  bytes that follow the header (compressed or not)
 *       file size    8 bytes  size of the whole original file
 *       mtime        8 bytes  modification time (Unix seconds)
 *       mode         4 bytes  permission bits
 *       crc32        4 bytes  CRC-32 of this part's original bytes
 *       path         UTF-8, relative, "/" separated
 *       data         stored size bytes
 *     footer     16 bytes "ZPLF", offset of the manifest entry (8 bytes), "END\n"
 *
 * Big files are split into parts of at most a few megabytes, each compressed
 * on its own. That keeps memory flat and lets an export or extraction stop
 * between parts and resume in a later request. The manifest is the last
 * entry (MANIFEST_PATH) and the footer points at it, so a missing footer means
 * an incomplete upload. No ZIP extension is needed; zlib is used when present.
 */
final class Format {

	public const MAGIC = "ZPLN\x01\r\n\x1a";

	public const ENTRY_MARKER = 'ZE';

	public const FOOTER_MAGIC = 'ZPLF';

	public const FOOTER_END = "END\n";

	public const FOOTER_SIZE = 16;

	public const HEADER_SIZE = 53;

	public const FLAG_DEFLATE = 1;

	public const FLAG_DIRECTORY = 2;

	/**
	 * Default largest part of a file stored in one entry.
	 */
	public const PART_BYTES = 33554432;

	/**
	 * Read and write buffer size.
	 */
	public const CHUNK_BYTES = 1048576;

	/**
	 * Entries Zipline writes for itself, outside the site's files.
	 */
	public const INTERNAL_PREFIX = '.zipline/';

	public const MANIFEST_PATH = '.zipline/manifest.json';

	public const DATABASE_PATH = '.zipline/database.sql';

	private const MAX_PATH_BYTES = 4096;

	/**
	 * Extensions of formats that are already compressed; deflating them again wastes time.
	 */
	private const COMPRESSED_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'mp3', 'm4a', 'ogg', 'oga', 'opus', 'flac', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst', 'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx', 'zipline', 'wpress' );

	/**
	 * Packs an entry header (without the path).
	 *
	 * @param Entry $entry Entry.
	 */
	public static function pack_header( Entry $entry ): string {
		return self::ENTRY_MARKER . pack(
			'CnJJJJJNN',
			$entry->flags,
			strlen( $entry->path ),
			$entry->part_offset,
			$entry->part_length,
			$entry->stored_size,
			$entry->file_size,
			$entry->mtime,
			$entry->mode,
			$entry->crc32
		);
	}

	/**
	 * Unpacks an entry header.
	 *
	 * @param string $header      HEADER_SIZE bytes.
	 * @param string $path        Entry path that followed the header.
	 * @param int    $data_offset Archive offset where the entry's data starts.
	 * @throws ArchiveException When the header is not an entry header.
	 */
	public static function unpack_header( string $header, string $path, int $data_offset ): Entry {
		if ( self::HEADER_SIZE !== strlen( $header ) || ! str_starts_with( $header, self::ENTRY_MARKER ) ) {
			throw new ArchiveException( __( 'The archive is damaged: an entry header is missing.', 'zipline' ) );
		}

		$fields = unpack( 'Cflags/npath/Joffset/Jlength/Jstored/Jsize/Jmtime/Nmode/Ncrc', $header, 2 );

		if ( false === $fields ) {
			throw new ArchiveException( __( 'The archive is damaged: an entry header is unreadable.', 'zipline' ) );
		}

		// 64-bit fields above PHP_INT_MAX come out negative. A negative size
		// would point the reader back at an entry it has read already.
		$offset = (int) $fields['offset'];
		$length = (int) $fields['length'];
		$size   = (int) $fields['size'];

		if ( $offset < 0 || $length < 0 || (int) $fields['stored'] < 0 || $size < 0 || $offset > $size - $length ) {
			throw new ArchiveException( __( 'The archive is damaged: an entry header gives impossible sizes.', 'zipline' ) );
		}

		return new Entry(
			$path,
			(int) $fields['flags'],
			(int) $fields['offset'],
			(int) $fields['length'],
			(int) $fields['stored'],
			(int) $fields['size'],
			(int) $fields['mtime'],
			(int) $fields['mode'],
			(int) $fields['crc'],
			$data_offset
		);
	}

	/**
	 * Path length field of a packed header.
	 *
	 * @param string $header HEADER_SIZE bytes.
	 */
	public static function path_length( string $header ): int {
		$fields = unpack( 'npath', $header, 3 );

		return false === $fields ? 0 : (int) $fields['path'];
	}

	/**
	 * Footer pointing at the manifest entry.
	 *
	 * @param int $manifest_offset Archive offset of the manifest entry header.
	 */
	public static function pack_footer( int $manifest_offset ): string {
		return self::FOOTER_MAGIC . pack( 'J', $manifest_offset ) . self::FOOTER_END;
	}

	/**
	 * Reads the manifest offset from a footer, or null if the bytes are not a footer.
	 *
	 * @param string $footer Last FOOTER_SIZE bytes of the archive.
	 */
	public static function unpack_footer( string $footer ): ?int {
		if ( self::FOOTER_SIZE !== strlen( $footer ) || ! str_starts_with( $footer, self::FOOTER_MAGIC ) || ! str_ends_with( $footer, self::FOOTER_END ) ) {
			return null;
		}

		$fields = unpack( 'Joffset', $footer, 4 );

		return false === $fields ? null : (int) $fields['offset'];
	}

	/**
	 * Throws unless a path is a safe relative archive path.
	 *
	 * Rejects empty paths, absolute paths, drive letters, backslashes, NUL
	 * bytes, "." and ".." segments and empty segments, so extraction can never
	 * write outside its target folder.
	 *
	 * @param string $path Archive path.
	 * @throws ArchiveException When the path is unsafe.
	 */
	public static function validate_path( string $path ): void {
		$unsafe = '' === $path
			|| strlen( $path ) > self::MAX_PATH_BYTES
			|| str_starts_with( $path, '/' )
			|| str_contains( $path, '\\' )
			|| str_contains( $path, "\0" )
			|| 1 === preg_match( '/^[A-Za-z]:/', $path )
			|| in_array( '', explode( '/', rtrim( $path, '/' ) ), true )
			|| array_intersect( array( '.', '..' ), explode( '/', $path ) ) !== array();

		if ( $unsafe ) {
			throw new ArchiveException(
				sprintf(
					/* translators: %s: the path found in the archive. */
					__( 'Unsafe path in archive: "%s".', 'zipline' ),
					addcslashes( substr( $path, 0, 200 ), "\0..\37" )
				)
			);
		}
	}

	/**
	 * Whether this server can compress (zlib incremental deflate).
	 */
	public static function can_compress(): bool {
		return function_exists( 'deflate_init' ) && function_exists( 'inflate_init' );
	}

	/**
	 * Whether a file is worth compressing, judged by its extension.
	 *
	 * @param string $path File path.
	 */
	public static function worth_compressing( string $path ): bool {
		return ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::COMPRESSED_EXTENSIONS, true );
	}
}
