<?php
/**
 * An upload request that cannot be accepted.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the HTTP status to answer with, and for an offset mismatch the
 * offset the server actually has, so the browser can carry on from there.
 */
final class UploadException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string   $message    Message, for people.
	 * @param string   $error_code Error code, such as "zipline_upload_offset".
	 * @param int      $status     HTTP status.
	 * @param int|null $offset     Bytes the server has, when that is the problem.
	 */
	public function __construct(
		string $message,
		public readonly string $error_code,
		public readonly int $status = 400,
		public readonly ?int $offset = null
	) {
		parent::__construct( $message );
	}
}
