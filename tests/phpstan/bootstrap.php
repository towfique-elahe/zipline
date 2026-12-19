<?php
/**
 * Constants that zipline.php defines at runtime, declared for PHPStan.
 *
 * WordPress functions and core constants come from szepeviktor/phpstan-wordpress.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

define( 'ZIPLINE_VERSION', '0.0.0' );
define( 'ZIPLINE_FILE', dirname( __DIR__, 2 ) . '/zipline.php' );
define( 'ZIPLINE_PATH', dirname( __DIR__, 2 ) . '/' );
define( 'ZIPLINE_URL', 'https://example.com/wp-content/plugins/zipline/' );
define( 'ZIPLINE_BASENAME', 'zipline/zipline.php' );
define( 'ZIPLINE_MIN_PHP', '8.1' );
define( 'ZIPLINE_MIN_WP', '6.4' );
