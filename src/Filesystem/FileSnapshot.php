<?php
/**
 * Keeps what an import changes in the site's files, so it can be undone.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Filesystem;

use Zipline\Support\Limits;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

/**
 * A copy-on-write snapshot of the files an import touches.
 *
 * Before the import writes a file, before_write() looks at what is there:
 *
 * - An existing file (or link) is moved aside into files/, under its archive
 *   path. Moving is instant and needs no extra space for the move itself.
 * - A missing file, and any folders that do not exist yet, are noted as
 *   added, so undoing the import removes them.
 *
 * Every change is written to journal.jsonl before it happens, so a request
 * that dies halfway leaves a journal that still describes everything. Files
 * the archive does not contain are never touched, so they need no copy.
 *
 * restore() replays the journal in time-boxed slices: it moves the
 * originals back, deletes added files, then removes added folders that are
 * empty. Running it again after an interruption is safe.
 *
 * @phpstan-type RestoreCursor array{offset: int, dirs: list<string>, restored: int, removed: int, done: bool}
 */
final class FileSnapshot {

	private const JOURNAL = 'journal.jsonl';

	private const FILES = 'files';

	private const SUMMARY = 'summary.json';

	public const REPLACED = 'replaced';

	public const ADDED = 'added';

	/**
	 * Files added by a slice that died before its progress was saved; they
	 * exist now, but were not there before the import.
	 *
	 * @var array<string, true>
	 */
	private array $recent = array();

	/**
	 * Folders known to exist, to skip checking them again.
	 *
	 * @var array<string, true>
	 */
	private array $known_dirs = array();

	/**
	 * Journal, open for appending.
	 *
	 * @var resource|null
	 */
	private $journal = null;

	/**
	 * Creates the snapshot.
	 *
	 * @param string $dir Folder holding the snapshot (created on first use).
	 */
	public function __construct( private readonly string $dir ) {}

	/**
	 * Closes the journal.
	 */
	public function __destruct() {
		if ( null !== $this->journal ) {
			fclose( $this->journal );
		}
	}

	/**
	 * Whether the snapshot holds anything.
	 */
	public function exists(): bool {
		return is_file( $this->dir . '/' . self::JOURNAL );
	}

	/**
	 * Gets ready to record.
	 *
	 * @param int $committed Journal size saved with the job's progress; lines
	 *                       past it come from a slice whose progress was lost.
	 * @throws FilesystemException When the folder or journal cannot be created.
	 */
	public function open( int $committed ): void {
		if ( ! is_dir( $this->dir . '/' . self::FILES ) && ! mkdir( $this->dir . '/' . self::FILES, 0755, true ) && ! is_dir( $this->dir . '/' . self::FILES ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private storage folder.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: folder path. */
					__( 'Cannot create the backup folder %s.', 'zipline' ),
					$this->dir
				)
			);
		}

		foreach ( $this->lines( $committed ) as $entry ) {
			if ( 'f' === $entry['t'] ) {
				$this->recent[ $entry['a'] ] = true;
			}
		}

		$handle = fopen( $this->dir . '/' . self::JOURNAL, 'ab' );

		if ( false === $handle ) {
			throw new FilesystemException( __( 'Cannot write the backup journal.', 'zipline' ) );
		}

		$this->journal = $handle;
	}

	/**
	 * Size of the journal, to save with the job's progress.
	 */
	public function size(): int {
		$file = $this->dir . '/' . self::JOURNAL;
		clearstatcache( true, $file );

		return is_file( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * Keeps what is at $target before the import writes there. Call it once
	 * per file, before writing its first part.
	 *
	 * @param string $target    Absolute path about to be written.
	 * @param string $relative  The archive path (such as wp-content/uploads/a.jpg).
	 * @param bool   $directory Whether a folder is about to be created.
	 * @return array{0: string, 1: int} What happened (REPLACED, ADDED or '') and the bytes moved aside.
	 * @throws FilesystemException When the original cannot be moved aside.
	 */
	public function before_write( string $target, string $relative, bool $directory ): array {
		if ( $directory ) {
			if ( ! is_dir( $target ) ) {
				$this->note_missing_dirs( $target );
			}

			return array( '', 0 );
		}

		$this->note_missing_dirs( dirname( $target ) );

		$backup = $this->dir . '/' . self::FILES . '/' . ltrim( $relative, '/' );

		// Added by a slice that died, or moved aside already: nothing more to keep.
		if ( isset( $this->recent[ $target ] ) || file_exists( $backup ) || is_link( $backup ) ) {
			return array( '', 0 );
		}

		if ( ! file_exists( $target ) && ! is_link( $target ) ) {
			$this->append(
				array(
					't' => 'f',
					'a' => $target,
				)
			);
			$this->recent[ $target ] = true;

			return array( self::ADDED, 0 );
		}

		$bytes = is_file( $target ) && ! is_link( $target ) ? (int) filesize( $target ) : 0;

		if ( ! is_dir( dirname( $backup ) ) && ! mkdir( dirname( $backup ), 0755, true ) && ! is_dir( dirname( $backup ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private storage folder.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: path of a file, relative to the site folder. */
					__( 'Cannot create the backup folder for %s.', 'zipline' ),
					$relative
				)
			);
		}

		// Journal first: a move that happened is then always on record.
		$this->append(
			array(
				't' => 'm',
				'r' => ltrim( $relative, '/' ),
				'a' => $target,
			)
		);

		if ( ! rename( $target, $backup ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moves the original aside, keeping links as links.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: path of a file, relative to the site folder. */
					__( 'Cannot keep a copy of %s before replacing it.', 'zipline' ),
					$relative
				)
			);
		}

		return array( self::REPLACED, $bytes );
	}

	/**
	 * A fresh restore cursor.
	 *
	 * @return array
	 * @phpstan-return RestoreCursor
	 */
	public static function start(): array {
		return array(
			'offset'   => 0,
			'dirs'     => array(),
			'restored' => 0,
			'removed'  => 0,
			'done'     => false,
		);
	}

	/**
	 * Puts the site's files back as they were, until done or the deadline.
	 * Always does some work, even if the deadline has passed.
	 *
	 * @param array $cursor   Cursor from start() or the previous call.
	 * @param float $deadline microtime(true) value after which no new file starts.
	 * @return array
	 * @throws FilesystemException When a file cannot be put back.
	 * @phpstan-param RestoreCursor $cursor
	 * @phpstan-return RestoreCursor
	 */
	public function restore( array $cursor, float $deadline ): array {
		$file   = $this->dir . '/' . self::JOURNAL;
		$handle = is_file( $file ) ? fopen( $file, 'rb' ) : false;

		if ( false === $handle ) {
			$cursor['done'] = true;
			return $cursor;
		}

		try {
			fseek( $handle, $cursor['offset'] );
			$first = true;

			while ( $first || Limits::within( $deadline ) ) {
				$first = false;
				$line  = fgets( $handle );

				if ( false === $line ) {
					$cursor['done'] = true;
					break;
				}

				$cursor['offset'] = (int) ftell( $handle );
				$entry            = self::parse( $line );

				if ( null === $entry ) {
					continue;
				}

				if ( 'm' === $entry['t'] ) {
					$cursor['restored'] += $this->put_back( $entry['r'], $entry['a'] ) ? 1 : 0;
				} elseif ( 'f' === $entry['t'] ) {
					if ( is_file( $entry['a'] ) || is_link( $entry['a'] ) ) {
						unlink( $entry['a'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Undoing the import's own file.
						++$cursor['removed'];
					}
				} else {
					$cursor['dirs'][] = $entry['a'];
				}
			}
		} finally {
			fclose( $handle );
		}

		if ( $cursor['done'] ) {
			// Deepest first, and only folders the import left empty.
			$dirs = array_unique( $cursor['dirs'] );
			usort( $dirs, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

			foreach ( $dirs as $dir ) {
				if ( is_dir( $dir ) && ! is_link( $dir ) && 2 === count( (array) scandir( $dir ) ) ) {
					rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Undoing the import's own folder.
				}
			}

			$cursor['dirs'] = array();
		}

		return $cursor;
	}

	/**
	 * Saves what the snapshot holds, once the import has written every file.
	 *
	 * @param int $replaced Files moved aside.
	 * @param int $added    Files added.
	 * @param int $bytes    Bytes moved aside.
	 */
	public function write_summary( int $replaced, int $added, int $bytes ): void {
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder.
			$this->dir . '/' . self::SUMMARY,
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress dependency.
				array(
					'replaced' => $replaced,
					'added'    => $added,
					'bytes'    => $bytes,
				)
			)
		);
	}

	/**
	 * What the snapshot holds, if the import finished writing files.
	 *
	 * @return array{replaced: int, added: int, bytes: int}|null
	 */
	public function summary(): ?array {
		$file = $this->dir . '/' . self::SUMMARY;
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		if ( ! is_array( $data ) ) {
			return null;
		}

		return array(
			'replaced' => (int) ( $data['replaced'] ?? 0 ),
			'added'    => (int) ( $data['added'] ?? 0 ),
			'bytes'    => (int) ( $data['bytes'] ?? 0 ),
		);
	}

	/**
	 * Deletes the snapshot and the copies it keeps.
	 */
	public function delete(): void {
		if ( null !== $this->journal ) {
			fclose( $this->journal );
			$this->journal = null;
		}

		if ( ! is_dir( $this->dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );

		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Private storage folder.
			}
		}

		rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Private storage folder.
	}

	/**
	 * Moves an original back into place.
	 *
	 * @param string $relative Archive path.
	 * @param string $target   Absolute path.
	 * @return bool Whether there was anything to put back.
	 * @throws FilesystemException When it cannot be put back.
	 */
	private function put_back( string $relative, string $target ): bool {
		$backup = $this->dir . '/' . self::FILES . '/' . $relative;

		if ( ! file_exists( $backup ) && ! is_link( $backup ) ) {
			return false; // Put back already, or never moved (the request died between journal and move).
		}

		if ( is_link( $target ) || is_file( $target ) ) {
			unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The import's version of the file.
		} elseif ( is_dir( $target ) && ! rmdir( $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- An empty folder the import left in the way.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: path of a file, relative to the site folder. */
					__( 'Cannot put %s back: a folder is in the way.', 'zipline' ),
					$relative
				)
			);
		}

		if ( ! is_dir( dirname( $target ) ) && ! mkdir( dirname( $target ), 0755, true ) && ! is_dir( dirname( $target ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Restoring the site's own folder.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: path of a file, relative to the site folder. */
					__( 'Cannot create the folder for %s.', 'zipline' ),
					$relative
				)
			);
		}

		if ( ! rename( $backup, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moves the original back.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: path of a file, relative to the site folder. */
					__( 'Cannot put %s back.', 'zipline' ),
					$relative
				)
			);
		}

		return true;
	}

	/**
	 * Notes every folder on the way to $dir that does not exist yet.
	 *
	 * @param string $dir Absolute folder path.
	 */
	private function note_missing_dirs( string $dir ): void {
		$missing = array();

		while ( '' !== $dir && '.' !== $dir && '/' !== $dir && ! isset( $this->known_dirs[ $dir ] ) && ! is_dir( $dir ) ) {
			$missing[] = $dir;
			$parent    = dirname( $dir );

			if ( $parent === $dir ) {
				break;
			}

			$dir = $parent;
		}

		foreach ( array_reverse( $missing ) as $folder ) {
			$this->append(
				array(
					't' => 'd',
					'a' => $folder,
				)
			);
			$this->known_dirs[ $folder ] = true;
		}

		if ( '' !== $dir ) {
			$this->known_dirs[ $dir ] = true;
		}
	}

	/**
	 * Adds a line to the journal and flushes it.
	 *
	 * @param array<string, string> $entry Entry.
	 * @throws FilesystemException When the journal is not open or cannot be written.
	 */
	private function append( array $entry ): void {
		$line = json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Explicit flags.

		if ( null === $this->journal || fwrite( $this->journal, $line ) !== strlen( $line ) || ! fflush( $this->journal ) ) {
			throw new FilesystemException( __( 'Cannot write the backup journal. The disk may be full.', 'zipline' ) );
		}
	}

	/**
	 * Journal entries from a byte offset on.
	 *
	 * @param int $offset Byte offset.
	 * @return \Generator<int, array{t: string, a: string, r: string}>
	 */
	private function lines( int $offset ): \Generator {
		$file   = $this->dir . '/' . self::JOURNAL;
		$handle = is_file( $file ) ? fopen( $file, 'rb' ) : false;

		if ( false === $handle ) {
			return;
		}

		try {
			fseek( $handle, $offset );

			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading lines.
				$entry = self::parse( $line );

				if ( null !== $entry ) {
					yield $entry;
				}
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Parses a journal line; null for a line cut short by a crash.
	 *
	 * @param string $line Line.
	 * @return array{t: string, a: string, r: string}|null
	 */
	private static function parse( string $line ): ?array {
		$entry = json_decode( $line, true );

		if ( ! is_array( $entry ) || ! in_array( $entry['t'] ?? null, array( 'm', 'f', 'd' ), true ) || ! is_string( $entry['a'] ?? null ) || '' === $entry['a'] ) {
			return null;
		}

		$relative = (string) ( $entry['r'] ?? '' );

		if ( 'm' === $entry['t'] && ( '' === $relative || str_contains( '/' . $relative . '/', '/../' ) ) ) {
			return null;
		}

		return array(
			't' => (string) $entry['t'],
			'a' => $entry['a'],
			'r' => $relative,
		);
	}
}
