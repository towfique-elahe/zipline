<?php
/**
 * Lists the site's files for export, resumably, into a file list.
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
 * Walks the site's content folders and writes one JSON line per file or
 * empty folder to a list file:
 *
 *     {"t":"f","p":"wp-content/uploads/2026/12/a.jpg","s":48213,"m":1797700000}
 *     {"t":"d","p":"wp-content/upgrade-keep","s":0,"m":1797700000}
 *
 * Archive paths always start with "wp-content/", whatever the content folder
 * is called on this server; the importer maps them back to the destination's
 * folders. WordPress core files are not exported: the destination runs its
 * own WordPress, and the manifest records the source version so the importer
 * can warn about a mismatch.
 *
 * The walk is depth-first with an explicit stack kept in the cursor, one
 * folder per unit of work, so it can stop at the deadline and resume in a
 * later request. The list file is cut back to its committed size on resume,
 * like the exporter's SQL file. Symlinked folders are not followed (they can
 * loop); symlinked files are exported as regular files.
 *
 * @phpstan-type Root array{path: string, as: string}
 * @phpstan-type Cursor array{
 *     list: string,
 *     roots: list<Root>,
 *     exclusions: array{patterns: list<string>, paths: list<string>},
 *     stack: list<Root>,
 *     files: int,
 *     folders: int,
 *     bytes: int,
 *     committed: int,
 *     warnings: list<string>,
 *     done: bool
 * }
 */
final class Scanner {

	private const MAX_WARNINGS = 50;

	/**
	 * The folders to export for this site, as archive roots.
	 *
	 * The content folder becomes "wp-content". Plugins and uploads folders that
	 * a site moved outside the content folder become "wp-content/plugins" and
	 * "wp-content/uploads".
	 *
	 * @return array
	 * @phpstan-return list<Root>
	 */
	public static function site_roots(): array {
		$content = Environment::normalize( WP_CONTENT_DIR );
		$roots   = array(
			array(
				'path' => $content,
				'as'   => 'wp-content',
			),
		);
		$uploads = wp_upload_dir( null, false );

		foreach ( array(
			'plugins' => WP_PLUGIN_DIR,
			'uploads' => (string) $uploads['basedir'],
		) as $name => $dir ) {
			$dir = Environment::normalize( $dir );

			if ( '' !== $dir && ! str_starts_with( $dir . '/', $content . '/' ) && is_dir( $dir ) ) {
				$roots[] = array(
					'path' => $dir,
					'as'   => 'wp-content/' . $name,
				);
			}
		}

		return $roots;
	}

	/**
	 * Converts absolute paths to archive paths under the given roots.
	 *
	 * @param string[] $absolute Absolute paths.
	 * @param array    $roots    Archive roots.
	 * @return list<string> Archive paths of those inside a root.
	 * @phpstan-param list<string> $absolute
	 * @phpstan-param list<Root> $roots
	 */
	public static function archive_paths( array $absolute, array $roots ): array {
		$paths = array();

		foreach ( $absolute as $path ) {
			$path = Environment::normalize( $path );

			foreach ( $roots as $root ) {
				if ( $path === $root['path'] || str_starts_with( $path, $root['path'] . '/' ) ) {
					$paths[] = $root['as'] . substr( $path, strlen( $root['path'] ) );
				}
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Starts a scan, creating an empty list file.
	 *
	 * @param string     $list_file  Absolute path of the list file to write.
	 * @param array      $roots      Folders to scan.
	 * @param Exclusions $exclusions What to leave out.
	 * @return array
	 * @throws FilesystemException When the list file cannot be created.
	 * @phpstan-param list<Root> $roots
	 * @phpstan-return Cursor
	 */
	public static function start( string $list_file, array $roots, Exclusions $exclusions ): array {
		if ( false === file_put_contents( $list_file, '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Starts a file list that is then appended to line by line.
			throw new FilesystemException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot create the file list %s.', 'zipline' ),
					$list_file
				)
			);
		}

		$roots = array_map(
			static fn( array $root ): array => array(
				'path' => Environment::normalize( $root['path'] ),
				'as'   => trim( $root['as'], '/' ),
			),
			$roots
		);

		return array(
			'list'       => $list_file,
			'roots'      => $roots,
			'exclusions' => $exclusions->to_array(),
			'stack'      => array_reverse( $roots ),
			'files'      => 0,
			'folders'    => 0,
			'bytes'      => 0,
			'committed'  => 0,
			'warnings'   => array(),
			'done'       => false,
		);
	}

	/**
	 * Scans folders until the stack is empty or the deadline passes. Always scans at least one folder.
	 *
	 * @param array $cursor   Cursor from start() or a previous step().
	 * @param float $deadline microtime(true) value after which no new folder starts.
	 * @return array
	 * @throws FilesystemException When the list file cannot be written.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	public static function step( array $cursor, float $deadline ): array {
		if ( $cursor['done'] ) {
			return $cursor;
		}

		$exclusions = Exclusions::from_array( $cursor['exclusions'] );
		$handle     = fopen( $cursor['list'], 'c+b' );

		if ( false === $handle ) {
			throw new FilesystemException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot open the file list %s.', 'zipline' ),
					$cursor['list']
				)
			);
		}

		try {
			ftruncate( $handle, $cursor['committed'] );
			fseek( $handle, $cursor['committed'] );

			do {
				$folder = array_pop( $cursor['stack'] );

				if ( null === $folder ) {
					$cursor['done'] = true;
					break;
				}

				$cursor = self::scan_folder( $folder, $cursor, $exclusions, $handle );

				fflush( $handle );
				$cursor['committed'] = (int) ftell( $handle );
			} while ( Limits::within( $deadline ) );

			$cursor['done'] = $cursor['done'] || array() === $cursor['stack'];
		} finally {
			fclose( $handle );
		}

		return $cursor;
	}

	/**
	 * Lists one folder: writes its files, queues its subfolders.
	 *
	 * @param array      $folder     Folder and its archive path.
	 * @param array      $cursor     Cursor.
	 * @param Exclusions $exclusions Exclusions.
	 * @param resource   $handle     List file.
	 * @return array
	 * @throws FilesystemException When the list file cannot be written.
	 * @phpstan-param Root $folder
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function scan_folder( array $folder, array $cursor, Exclusions $exclusions, $handle ): array {
		$names = is_readable( $folder['path'] ) ? scandir( $folder['path'] ) : false;

		if ( false === $names ) {
			return self::warn(
				$cursor,
				sprintf(
					/* translators: %s: folder path, relative to the site folder. */
					__( 'Skipped %s: the folder cannot be read.', 'zipline' ),
					$folder['as']
				)
			);
		}

		$subfolders = array();
		$included   = 0;

		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$path    = $folder['path'] . '/' . $name;
			$archive = $folder['as'] . '/' . $name;

			// An archive holds UTF-8 paths with forward slashes only. Saying so
			// here beats failing the export on it later (a backslash), or losing
			// the file to a changed name (bytes that are not UTF-8).
			if ( str_contains( $name, '\\' ) || 1 !== preg_match( '//u', $name ) ) {
				$cursor = self::warn(
					$cursor,
					sprintf(
						/* translators: %s: file or folder path, relative to the site folder. */
						__( 'Skipped %s: its name has a backslash or characters that are not UTF-8, which an archive cannot hold. Rename it to take it along.', 'zipline' ),
						1 === preg_match( '//u', $archive ) ? $archive : (string) preg_replace( '/[\x80-\xFF]/', '?', $archive )
					)
				);
				continue;
			}

			if ( is_dir( $path ) ) {
				if ( $exclusions->excludes( $archive, true ) ) {
					continue;
				}

				if ( is_link( $path ) ) {
					$cursor = self::warn(
						$cursor,
						sprintf(
							/* translators: %s: folder path, relative to the site folder. */
							__( 'Skipped %s: it is a symbolic link to a folder.', 'zipline' ),
							$archive
						)
					);
					continue;
				}

				$subfolders[] = array(
					'path' => $path,
					'as'   => $archive,
				);
				++$included;
				continue;
			}

			if ( $exclusions->excludes( $archive ) ) {
				continue;
			}

			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				$cursor = self::warn(
					$cursor,
					sprintf(
						/* translators: %s: file path, relative to the site folder. */
						__( 'Skipped %s: the file cannot be read.', 'zipline' ),
						$archive
					)
				);
				continue;
			}

			$size = (int) filesize( $path );

			self::write_line( $handle, 'f', $archive, $size, (int) filemtime( $path ) );
			++$cursor['files'];
			$cursor['bytes'] += $size;
			++$included;
		}

		// Keep empty folders (such as wp-content/upgrade-keep): plugins sometimes expect them.
		if ( 0 === $included && ! in_array( $folder, $cursor['roots'], true ) ) {
			self::write_line( $handle, 'd', $folder['as'], 0, (int) filemtime( $folder['path'] ) );
			++$cursor['folders'];
		}

		// Reverse so that popping the stack visits folders in name order.
		foreach ( array_reverse( $subfolders ) as $subfolder ) {
			$cursor['stack'][] = $subfolder;
		}

		return $cursor;
	}

	/**
	 * Appends one JSON line.
	 *
	 * @param resource $handle List file.
	 * @param string   $type   "f" or "d".
	 * @param string   $path   Archive path.
	 * @param int      $size   Size in bytes.
	 * @param int      $mtime  Modification time.
	 * @throws FilesystemException When the write fails.
	 */
	private static function write_line( $handle, string $type, string $path, int $size, int $mtime ): void {
		$line = json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress dependency here.
			array(
				't' => $type,
				'p' => $path,
				's' => $size,
				'm' => $mtime,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		) . "\n";

		if ( fwrite( $handle, $line ) !== strlen( $line ) ) {
			throw new FilesystemException( __( 'Writing the file list failed. The disk may be full.', 'zipline' ) );
		}
	}

	/**
	 * Adds a warning, up to a limit.
	 *
	 * @param array  $cursor  Cursor.
	 * @param string $message Warning.
	 * @return array
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function warn( array $cursor, string $message ): array {
		if ( count( $cursor['warnings'] ) < self::MAX_WARNINGS ) {
			$cursor['warnings'][] = $message;
		}

		return $cursor;
	}
}
