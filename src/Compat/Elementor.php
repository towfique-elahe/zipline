<?php
/**
 * Elementor (and Pro Elements / Elementor Pro) after a move.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Replace\SerializedReplacer;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor keeps generated copies of what the page data says, and those
 * copies hold absolute URLs and folder paths of the site they were made on:
 *
 * - per-page CSS (_elementor_css meta and uploads/elementor/css/*.css),
 *   element and asset caches, and the global and breakpoint CSS options.
 *   They are deleted, and Elementor builds them again on the next page view
 *   (its own "Regenerate files & data" does the same);
 * - Google Fonts it stored locally (uploads/elementor/google-fonts/css/*.css),
 *   whose CSS points at the font files by URL. Elementor would have to
 *   download them again, which a site without internet access (Studio on a
 *   train) cannot do, so the addresses in them are rewritten instead.
 *
 * The page data itself (_elementor_data, JSON with escaped slashes) is
 * rewritten with the rest of the database (ReplacePairs).
 */
final class Elementor implements PostProcessor {

	private const OPTIONS = array( '_elementor_global_css', 'elementor-custom-breakpoints-files', '_elementor_assets_data' );

	private const POST_META = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets' );

	/**
	 * Name for the log.
	 */
	public function name(): string {
		return 'Elementor';
	}

	/**
	 * Clears generated CSS and caches; rewrites local font CSS.
	 *
	 * @param Context $context What changed.
	 * @param Logger  $log     Log.
	 */
	public function run( Context $context, Logger $log ): void {
		$quote = static fn( array $names ): string => "'" . implode( "', '", $names ) . "'";

		$context->db->execute( 'DELETE FROM ' . $context->table( 'options' ) . ' WHERE `option_name` IN (' . $quote( self::OPTIONS ) . ')' );
		$pages = $context->db->execute( 'DELETE FROM ' . $context->table( 'postmeta' ) . ' WHERE `meta_key` IN (' . $quote( self::POST_META ) . ')' );
		$files = self::delete_files( $context->uploads_dir . '/elementor/css', '*.css' );

		// Elementor's own clean-up, when this site runs it, also resets what it keeps in memory.
		$plugin = 'Elementor\Plugin';

		if ( class_exists( $plugin ) ) {
			$manager = $plugin::$instance->files_manager ?? null;

			if ( is_object( $manager ) && method_exists( $manager, 'clear_cache' ) ) {
				$manager->clear_cache();
			}
		}

		$fonts = array() === $context->pairs ? 0 : self::rewrite_files( $context->uploads_dir . '/elementor/google-fonts/css', '*.css', $context->pairs );

		if ( $pages + $files + $fonts > 0 ) {
			$log->info(
				$fonts > 0
					? sprintf(
						/* translators: 1: number of database records, 2: number of CSS files, 3: number of font files. */
						_n( 'Elementor: cleared generated CSS (%1$d record, %2$d files), rebuilt on the next page view; updated the address in %3$d local Google Fonts files.', 'Elementor: cleared generated CSS (%1$d records, %2$d files), rebuilt on the next page view; updated the address in %3$d local Google Fonts files.', $pages, 'zipline' ),
						$pages,
						$files,
						$fonts
					)
					: sprintf(
						/* translators: 1: number of database records, 2: number of CSS files. */
						_n( 'Elementor: cleared generated CSS (%1$d record, %2$d files), rebuilt on the next page view.', 'Elementor: cleared generated CSS (%1$d records, %2$d files), rebuilt on the next page view.', $pages, 'zipline' ),
						$pages,
						$files
					)
			);
		}
	}

	/**
	 * Deletes the files matching a pattern in one folder.
	 *
	 * @param string $dir     Folder.
	 * @param string $pattern Glob pattern.
	 * @return int Files deleted.
	 */
	public static function delete_files( string $dir, string $pattern ): int {
		$count = 0;

		foreach ( is_dir( $dir ) && ! is_link( $dir ) ? (array) glob( $dir . '/' . $pattern ) : array() as $file ) {
			if ( is_file( (string) $file ) && ! is_link( (string) $file ) ) {
				wp_delete_file( (string) $file );
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Replaces the import's search => replace pairs in text files.
	 *
	 * @param string                $dir     Folder.
	 * @param string                $pattern Glob pattern.
	 * @param array<string, string> $pairs   Search => replace.
	 * @return int Files changed.
	 */
	public static function rewrite_files( string $dir, string $pattern, array $pairs ): int {
		$count    = 0;
		$replacer = new SerializedReplacer( $pairs );

		foreach ( is_dir( $dir ) && ! is_link( $dir ) ? (array) glob( $dir . '/' . $pattern ) : array() as $file ) {
			$file = (string) $file;

			if ( ! is_file( $file ) || is_link( $file ) || filesize( $file ) > 2097152 ) {
				continue;
			}

			$text    = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local generated file.
			$changed = $replacer->replace_text( $text );

			if ( $changed !== $text && false !== file_put_contents( $file, $changed ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Elementor's own generated CSS, rewritten in place.
				++$count;
			}
		}

		return $count;
	}
}
