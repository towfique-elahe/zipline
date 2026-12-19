<?php
/**
 * Builds the search/replace pairs for moving a site to a new URL and path.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Replace;

defined( 'ABSPATH' ) || exit;

/**
 * Expands "old URL → new URL" and "old path → new path" into every form the
 * old values take inside WordPress data:
 *
 * - http://, https:// and protocol-relative //host forms of the old URL,
 *   with and without "www." (all pointing at the new URL as given);
 * - JSON-escaped forms (https:\/\/host\/path), as in Elementor's _elementor_data;
 * - URL-encoded forms (https%3A%2F%2Fhost), as in redirect parameters.
 *
 * Trailing slashes are dropped, so "https://old.test/" matches the start of
 * every link on the old site.
 */
final class ReplacePairs {

	/**
	 * Paths shorter than this (such as "/" or "/var") are never replaced.
	 */
	private const MIN_PATH_LENGTH = 4;

	/**
	 * Builds the replacement map.
	 *
	 * @param list<array{0: string, 1: string}> $urls  Old and new URLs, most important first (home, then siteurl).
	 * @param list<array{0: string, 1: string}> $paths Old and new absolute paths (ABSPATH, uploads folder).
	 * @return array<string, string> Search => replace, longest search first.
	 */
	public static function build( array $urls, array $paths = array() ): array {
		$pairs = array();

		foreach ( $urls as [ $old_url, $new_url ] ) {
			foreach ( self::url_variants( $old_url, $new_url ) as $search => $replace ) {
				self::add_encoded( $pairs, $search, $replace );
			}
		}

		foreach ( $paths as [ $old_path, $new_path ] ) {
			$old_path = self::trim_slash( $old_path );
			$new_path = self::trim_slash( $new_path );

			if ( strlen( $old_path ) >= self::MIN_PATH_LENGTH ) {
				self::add( $pairs, $old_path, $new_path );
				self::add( $pairs, self::json_escape( $old_path ), self::json_escape( $new_path ) );
			}
		}

		uksort(
			$pairs,
			static function ( string $a, string $b ): int {
				$by_length = strlen( $b ) <=> strlen( $a );

				return 0 !== $by_length ? $by_length : strcmp( $a, $b );
			}
		);

		return $pairs;
	}

	/**
	 * Plain URL forms of an old URL, mapped to the new one.
	 *
	 * @param string $old_url Old URL.
	 * @param string $new_url New URL.
	 * @return array<string, string>
	 */
	private static function url_variants( string $old_url, string $new_url ): array {
		$from = self::parse( $old_url );
		$to   = self::parse( $new_url );

		if ( null === $from || null === $to ) {
			return array();
		}

		$hosts = array( $from['host'] );
		if ( self::has_www_twin( $from['host'] ) ) {
			$hosts[] = str_starts_with( $from['host'], 'www.' ) ? substr( $from['host'], 4 ) : 'www.' . $from['host'];
		}

		$new_full     = $to['scheme'] . '://' . $to['authority'] . $to['path'];
		$new_relative = '//' . $to['authority'] . $to['path'];
		$variants     = array();

		foreach ( $hosts as $host ) {
			$authority = $host . $from['port'];

			$variants[ 'http://' . $authority . $from['path'] ]  = $new_full;
			$variants[ 'https://' . $authority . $from['path'] ] = $new_full;
			$variants[ '//' . $authority . $from['path'] ]       = $new_relative;
		}

		return $variants;
	}

	/**
	 * Adds a pair in plain, JSON-escaped and URL-encoded forms.
	 *
	 * @param array<string, string> $pairs   Map to add to.
	 * @param string                $search  Plain search string.
	 * @param string                $replace Plain replacement.
	 */
	private static function add_encoded( array &$pairs, string $search, string $replace ): void {
		self::add( $pairs, $search, $replace );
		self::add( $pairs, self::json_escape( $search ), self::json_escape( $replace ) );
		self::add( $pairs, rawurlencode( $search ), rawurlencode( $replace ) );
	}

	/**
	 * Adds one pair unless it changes nothing or the search is already mapped.
	 *
	 * @param array<string, string> $pairs   Map to add to.
	 * @param string                $search  Search string.
	 * @param string                $replace Replacement.
	 */
	private static function add( array &$pairs, string $search, string $replace ): void {
		if ( '' !== $search && $search !== $replace && ! isset( $pairs[ $search ] ) ) {
			$pairs[ $search ] = $replace;
		}
	}

	/**
	 * Splits a URL into scheme, host, ":port" and path without a trailing slash.
	 *
	 * @param string $url URL.
	 * @return array{scheme: string, host: string, port: string, authority: string, path: string}|null
	 */
	private static function parse( string $url ): ?array {
		$parts = parse_url( trim( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain parsing of full URLs; no WordPress needed.

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return array(
			'scheme'    => strtolower( $parts['scheme'] ?? 'https' ),
			'host'      => $host,
			'port'      => $port,
			'authority' => $host . $port,
			'path'      => rtrim( $parts['path'] ?? '', '/' ),
		);
	}

	/**
	 * Whether a host plausibly also answers with or without "www.".
	 *
	 * Not for localhost, IP addresses or single-label hosts.
	 *
	 * @param string $host Host name.
	 */
	private static function has_www_twin( string $host ): bool {
		return str_contains( $host, '.' )
			&& false === filter_var( $host, FILTER_VALIDATE_IP )
			&& ( str_starts_with( $host, 'www.' ) ? substr_count( $host, '.' ) >= 2 : true );
	}

	/**
	 * Escapes slashes the way json_encode() does by default.
	 *
	 * @param string $value Value.
	 */
	private static function json_escape( string $value ): string {
		return str_replace( '/', '\\/', $value );
	}

	/**
	 * Removes trailing slashes, keeping a lone "/".
	 *
	 * @param string $value Path or URL.
	 */
	private static function trim_slash( string $value ): string {
		$trimmed = rtrim( $value, '/' );

		return '' === $trimmed && '' !== $value ? '/' : $trimmed;
	}
}
