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
