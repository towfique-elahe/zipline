<?php
/**
 * Error raised while reading a SQL dump.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A SQL dump could not be read; carries the last good resume offset.
 */
final class SqlReaderException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string $message Human-readable reason.
	 * @param int    $offset  Byte offset after the last statement read successfully.
	 */
	public function __construct( string $message, public readonly int $offset ) {
		parent::__construct( $message );
	}
}
