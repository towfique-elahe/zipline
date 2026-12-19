<?php
/**
 * Error raised while writing or reading a .zipline archive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Archive;

defined( 'ABSPATH' ) || exit;

/**
 * The archive is damaged, incomplete, unsafe, or cannot be written.
 */
final class ArchiveException extends \RuntimeException {}
