<?php
/**
 * One entry (a file part, a directory or an internal record) of a .zipline archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable entry header.
 */
final class Entry {

	/**
	 * Creates the entry.
	 *
	 * @param string $path        Relative path inside the archive.
	 * @param int    $flags       Format::FLAG_* bits.
	 * @param int    $part_offset Where this part starts in the original file.
	 * @param int    $part_length Original bytes in this part.
	 * @param int    $stored_size Bytes stored after the header.
	 * @param int    $file_size   Size of the whole original file.
	 * @param int    $mtime       Modification time.
	 * @param int    $mode        Permission bits.
	 * @param int    $crc32       CRC-32 of this part's original bytes.
	 * @param int    $data_offset Archive offset of the stored data (0 until written or read).
	 */
	public function __construct(
		public readonly string $path,
		public readonly int $flags,
		public readonly int $part_offset,
		public readonly int $part_length,
		public readonly int $stored_size,
		public readonly int $file_size,
		public readonly int $mtime,
		public readonly int $mode,
		public readonly int $crc32,
		public readonly int $data_offset = 0
	) {}

	/**
	 * Whether the data is deflate-compressed.
	 */
	public function is_compressed(): bool {
		return 0 !== ( $this->flags & Format::FLAG_DEFLATE );
	}

	/**
	 * Whether the entry is an (empty) directory.
	 */
	public function is_directory(): bool {
		return 0 !== ( $this->flags & Format::FLAG_DIRECTORY );
	}

	/**
	 * Whether the entry is Zipline's own (manifest, database), not a site file.
	 */
	public function is_internal(): bool {
		return str_starts_with( $this->path, Format::INTERNAL_PREFIX );
	}

	/**
	 * Whether this part is the last of its file.
	 */
	public function is_last_part(): bool {
		return $this->part_offset + $this->part_length >= $this->file_size;
	}

	/**
	 * Archive offset just after this entry.
	 */
	public function end_offset(): int {
		return $this->data_offset + $this->stored_size;
	}
}
