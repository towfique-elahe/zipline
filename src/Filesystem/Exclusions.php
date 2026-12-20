<?php
/**
 * Rules deciding which files an export leaves out.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Matches archive paths (such as "wp-content/cache/page.html") against
 * exclusion patterns.
 *
 * Pattern syntax, kept deliberately small:
 *
 * - "wp-content/cache/"  a folder, anchored at the archive root (trailing slash);
 * - "wp-content/debug.log"  one file, anchored at the archive root;
 * - "** /node_modules/" (without the space)  a folder with that name at any depth;
 * - "*.zipline", ".DS_Store"  a file name, with * and ? wildcards, at any depth.
 *
 * Environment files (Environment::protected_paths()) are added as exact
 * paths and cannot be switched off.
 */
final class Exclusions {

	/**
	 * Patterns used unless the user changes them: caches, temporary upgrade
	 * folders, other backup plugins' archives, version control and OS clutter.
	 */
	public const DEFAULTS = array(
		'wp-content/cache/',
		'wp-content/upgrade/',
		'wp-content/upgrade-temp-backup/',
		'wp-content/ai1wm-backups/',
		'wp-content/updraft/',
		'wp-content/backups-dup-lite/',
		'wp-content/backup-db/',
		'wp-content/backupwordpress/',
		'wp-content/wpvividbackups/',
		'wp-content/et-cache/',
		'wp-content/litespeed/',
		'wp-content/wflogs/',
		'wp-content/debug.log',
		'wp-content/uploads/wc-logs/',
		'**/.git/',
		'**/.svn/',
		'**/.hg/',
		'**/node_modules/',
		'.DS_Store',
		'Thumbs.db',
		'error_log',
		'*.zipline',
		'*.wpress',
	);

	/**
	 * Folders anchored at the root, each ending in "/".
	 *
	 * @var list<string>
	 */
	private array $folders = array();

	/**
	 * Exact files anchored at the root.
	 *
	 * @var array<string, true>
	 */
	private array $files = array();

	/**
	 * Folder names matched at any depth.
	 *
	 * @var array<string, true>
	 */
	private array $folder_names = array();

	/**
	 * File name globs matched at any depth.
	 *
	 * @var list<string>
	 */
	private array $name_globs = array();

	/**
	 * Builds the matcher.
	 *
	 * @param string[] $patterns Patterns, as described in the class comment.
	 * @param string[] $paths    Exact archive paths (files or folders) always excluded.
	 * @phpstan-param list<string> $patterns
	 * @phpstan-param list<string> $paths
	 */
	public function __construct( private readonly array $patterns = self::DEFAULTS, private readonly array $paths = array() ) {
		foreach ( $patterns as $pattern ) {
			$pattern = trim( str_replace( '\\', '/', $pattern ) );

			if ( '' === $pattern ) {
				continue;
			}

			if ( str_starts_with( $pattern, '**/' ) ) {
				$this->folder_names[ trim( substr( $pattern, 3 ), '/' ) ] = true;
			} elseif ( str_ends_with( $pattern, '/' ) ) {
				$this->folders[] = ltrim( $pattern, '/' );
			} elseif ( str_contains( $pattern, '/' ) ) {
				$this->files[ ltrim( $pattern, '/' ) ] = true;
			} else {
				$this->name_globs[] = $pattern;
			}
		}

		foreach ( $paths as $path ) {
			$path                 = trim( $path, '/' );
			$this->folders[]      = $path . '/';
			$this->files[ $path ] = true;
		}
	}

	/**
	 * Rebuilds a matcher saved with to_array().
	 *
	 * @param array{patterns: list<string>, paths: list<string>} $saved Saved rules.
	 */
	public static function from_array( array $saved ): self {
		return new self( $saved['patterns'], $saved['paths'] );
	}

	/**
	 * The rules, for saving in a job cursor.
	 *
	 * @return array{patterns: list<string>, paths: list<string>}
	 */
	public function to_array(): array {
		return array(
			'patterns' => $this->patterns,
			'paths'    => $this->paths,
		);
	}

	/**
	 * Whether an archive path is excluded.
	 *
	 * @param string $path   Archive path, such as "wp-content/uploads/a.jpg".
	 * @param bool   $folder Whether the path is a folder.
	 */
	public function excludes( string $path, bool $folder = false ): bool {
		$path = trim( $path, '/' );

		if ( isset( $this->files[ $path ] ) ) {
			return true;
		}

		$with_slash = $path . '/';
		foreach ( $this->folders as $prefix ) {
			if ( str_starts_with( $with_slash, $prefix ) ) {
				return true;
			}
		}

		$segments = explode( '/', $path );
		$name     = (string) end( $segments );

		// A folder name anywhere in the path, or the folder itself.
		foreach ( $folder ? $segments : array_slice( $segments, 0, -1 ) as $segment ) {
			if ( isset( $this->folder_names[ $segment ] ) ) {
				return true;
			}
		}

		if ( ! $folder ) {
			foreach ( $this->name_globs as $glob ) {
				if ( fnmatch( $glob, $name, FNM_PERIOD ) || ( str_starts_with( $glob, '.' ) && $glob === $name ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
