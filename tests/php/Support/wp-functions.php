<?php
/**
 * Minimal stand-ins for the few WordPress functions that file-level classes
 * call, so their unit tests run without WordPress. Each behaves like core.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Core's wp_json_encode, without its UTF-8 repair.
	 *
	 * @param mixed $value Value.
	 * @param int   $flags Flags.
	 * @param int   $depth Depth.
	 * @return string|false
	 */
	function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	/**
	 * Core's wp_delete_file, without its filter.
	 *
	 * @param string $file File.
	 */
	function wp_delete_file( $file ): void {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Core's wp_parse_url, for PHP 8 where parse_url needs no help.
	 *
	 * @param string $url       URL.
	 * @param int    $component Component, or -1 for all.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * Core's wp_strip_all_tags, without removing script and style contents.
	 *
	 * @param string $text Text.
	 */
	function wp_strip_all_tags( $text ): string {
		return trim( strip_tags( (string) $text ) );
	}
}

/*
 * Options, kept in memory for the test run ($GLOBALS['zipline_test_options']).
 */
if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Core's get_option, from memory.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	function get_option( $name, $fallback = false ) {
		return $GLOBALS['zipline_test_options'][ $name ] ?? $fallback;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Core's update_option, in memory.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Value.
	 * @param mixed  $autoload Ignored.
	 */
	function update_option( $name, $value, $autoload = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		$GLOBALS['zipline_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * Core's delete_option, in memory.
	 *
	 * @param string $name Option name.
	 */
	function delete_option( $name ): bool {
		unset( $GLOBALS['zipline_test_options'][ $name ] );
		return true;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	/**
	 * This test site's address.
	 *
	 * @param string $path Path.
	 */
	function home_url( $path = '' ): string {
		return 'https://local.test' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * Core's untrailingslashit.
	 *
	 * @param string $value Text.
	 */
	function untrailingslashit( $value ): string {
		return rtrim( (string) $value, '/\\' );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * Core's trailingslashit.
	 *
	 * @param string $value Text.
	 */
	function trailingslashit( $value ): string {
		return untrailingslashit( $value ) . '/';
	}
}

/*
 * Translation functions: unit tests run untranslated, so each returns the
 * English text, as WordPress does when no translation is loaded.
 */

if ( ! function_exists( '__' ) ) {
	/**
	 * Core's __().
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 */
	function __( $text, $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		return $text;
	}
}

if ( ! function_exists( '_x' ) ) {
	/**
	 * Core's _x().
	 *
	 * @param string $text    Text.
	 * @param string $context Context.
	 * @param string $domain  Text domain.
	 */
	function _x( $text, $context, $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		return $text;
	}
}

if ( ! function_exists( '_n' ) ) {
	/**
	 * Core's _n(), with English plural rules.
	 *
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Number.
	 * @param string $domain Text domain.
	 */
	function _n( $single, $plural, $number, $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( '_nx' ) ) {
	/**
	 * Core's _nx(), with English plural rules.
	 *
	 * @param string $single  Singular.
	 * @param string $plural  Plural.
	 * @param int    $number  Number.
	 * @param string $context Context.
	 * @param string $domain  Text domain.
	 */
	function _nx( $single, $plural, $number, $context, $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * Core's esc_html__().
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 */
	function esc_html__( $text, $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as core.
		return htmlspecialchars( $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	/**
	 * Core's number_format_i18n(), with English separators.
	 *
	 * @param float $number   Number.
	 * @param int   $decimals Decimals.
	 */
	function number_format_i18n( $number, $decimals = 0 ): string {
		return number_format( (float) $number, max( 0, (int) $decimals ) );
	}
}
