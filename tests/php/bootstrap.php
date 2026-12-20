<?php
/**
 * PHPUnit bootstrap for unit tests, which run without loading WordPress.
 *
 * Integration tests that need WordPress run in wp-env and get their own suite later.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

// Plugin files exit early when ABSPATH is missing; unit tests load them directly.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/zipline-tests/' );
}

// Output-format constants that WordPress defines for $wpdb.
foreach ( array( 'OBJECT', 'ARRAY_A', 'ARRAY_N' ) as $zipline_constant ) {
	if ( ! defined( $zipline_constant ) ) {
		define( $zipline_constant, $zipline_constant );
	}
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/wp-functions.php';
