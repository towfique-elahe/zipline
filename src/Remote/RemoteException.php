<?php
/**
 * A remote request that cannot be made or is refused.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a machine-readable code, the HTTP status to answer with, and extra
 * data for the other site (such as this site's clock, or when to retry), so
 * the REST layer can turn it into a WP_Error and the client can react to it.
 */
final class RemoteException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string               $error   Error code, such as zipline_remote_signature.
	 * @param string               $message Message for people.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra data for the response.
	 */
	public function __construct(
		public readonly string $error,
		string $message,
		public readonly int $status = 400,
		public readonly array $data = array()
	) {
		parent::__construct( $message );
	}
}
