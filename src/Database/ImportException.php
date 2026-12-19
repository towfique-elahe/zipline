<?php
/**
 * Error raised while importing SQL into the destination database.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A statement failed or the dump cannot be imported.
 */
final class ImportException extends \RuntimeException {}
