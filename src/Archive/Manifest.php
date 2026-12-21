<?php
/**
 * The manifest describing a .zipline archive.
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
 * What an archive contains and where it came from, stored as JSON.
 *
 * Shape (keys added by later tasks are kept as they are):
 *
 *     format     int     archive format version (FORMAT_VERSION)
 *     generator  string  "Zipline 0.1.0"
 *     created    string  ISO 8601 time
 *     site       object  home, siteurl, path, uploads_path, table_prefix,
 *                        wp_version, php_version, engine, theme, plugins
 *     database   object  entry (archive path of the SQL dump), tables, rows
 *     files      object  count, bytes
 */
final class Manifest {

	public const FORMAT_VERSION = 1;

	/**
	 * Creates a manifest.
	 *
	 * @param array<string, mixed> $data Manifest fields. "format" is set automatically.
	 */
	public function __construct( private array $data ) {
		$this->data['format'] = $data['format'] ?? self::FORMAT_VERSION;
	}

	/**
	 * Parses and validates a manifest.
	 *
	 * @param string $json Manifest JSON.
	 * @throws ArchiveException When the JSON is not a manifest this version can read.
	 */
	public static function from_json( string $json ): self {
		$data = json_decode( $json, true );

		if ( ! is_array( $data ) || ! isset( $data['format'] ) || ! is_int( $data['format'] ) ) {
			throw new ArchiveException( __( 'The archive’s manifest is unreadable.', 'zipline' ) );
		}

		if ( $data['format'] > self::FORMAT_VERSION ) {
			throw new ArchiveException( __( 'This archive was made by a newer version of Zipline. Update Zipline on this site to import it.', 'zipline' ) );
		}

		/**
		 * Decoded manifest.
		 *
		 * @var array<string, mixed> $data
		 */
		return new self( $data );
	}

	/**
	 * Encodes the manifest.
	 *
	 * @throws ArchiveException When the data cannot be encoded.
	 */
	public function to_json(): string {
		$json = json_encode( $this->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress dependency here.

		if ( false === $json ) {
			throw new ArchiveException( __( 'Cannot encode the manifest.', 'zipline' ) );
		}

		return $json;
	}

	/**
	 * All fields.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * A field by dotted path, such as "site.home".
	 *
	 * @param string $path     Dotted path.
	 * @param mixed  $fallback Value when missing.
	 */
	public function get( string $path, mixed $fallback = null ): mixed {
		$value = $this->data;

		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return $fallback;
			}
			$value = $value[ $key ];
		}

		return $value;
	}
}
