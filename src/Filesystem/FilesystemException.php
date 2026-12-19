<?php
/**
 * Error raised while scanning or writing site files.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * A file or folder could not be read or written.
 */
final class FilesystemException extends \RuntimeException {}
