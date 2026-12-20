<?php
/**
 * Maps archive paths ("wp-content/…") to this server's folders and back.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Archive paths always start with "wp-content/". On a given server that may
 * mean a content folder with another name, and plugins or uploads folders
 * moved elsewhere. The longest matching root wins, so
 * "wp-content/uploads/a.jpg" goes to the uploads folder even when it lives
 * outside the content folder.
 *
 * @phpstan-import-type Root from Scanner
 */
final class PathMap {

	/**
	 * Roots, longest archive prefix first.
	 *
	 * @var list<array{path: string, as: string}>
	 */
	private array $roots;

	/**
	 * Creates the map.
	 *
	 * @param array $roots Roots as Scanner::site_roots() returns them.
	 * @phpstan-param list<Root> $roots
	 */
	public function __construct( array $roots ) {
		usort( $roots, static fn( array $a, array $b ): int => strlen( $b['as'] ) <=> strlen( $a['as'] ) );
		$this->roots = $roots;
	}

	/**
	 * The map for this site.
	 */
	public static function site(): self {
		return new self( Scanner::site_roots() );
	}

	/**
	 * Absolute path for an archive path, or null when it is outside every root.
	 *
	 * @param string $archive_path Archive path.
	 */
	public function absolute( string $archive_path ): ?string {
		foreach ( $this->roots as $root ) {
			if ( $archive_path === $root['as'] || str_starts_with( $archive_path, $root['as'] . '/' ) ) {
				return $root['path'] . substr( $archive_path, strlen( $root['as'] ) );
			}
		}

		return null;
	}

	/**
	 * Archive path for an absolute path, or null when it is outside every root.
	 *
	 * @param string $path Absolute path.
	 */
	public function archive_path( string $path ): ?string {
		$path = Environment::normalize( $path );
		$best = null;

		foreach ( $this->roots as $root ) {
			if ( ( $path === $root['path'] || str_starts_with( $path, $root['path'] . '/' ) ) && ( null === $best || strlen( $root['path'] ) > strlen( $best['path'] ) ) ) {
				$best = $root;
			}
		}

		return null === $best ? null : $best['as'] . substr( $path, strlen( $best['path'] ) );
	}
}
