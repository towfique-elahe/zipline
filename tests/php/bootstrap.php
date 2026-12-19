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

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
