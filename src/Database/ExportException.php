<?php
/**
 * Error raised while exporting the database.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The database could not be read or the dump file could not be written.
 */
final class ExportException extends \RuntimeException {}
