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
	 * @param bool                 $authenticated Whether the refused request was correctly signed, so
	 *                                            the refusal may be signed too (see Verifier).
	 */
	public function __construct(
		public readonly string $error,
		string $message,
		public readonly int $status = 400,
		public readonly array $data = array(),
		public readonly bool $authenticated = false
	) {
		parent::__construct( $message );
	}

	/**
	 * Whether trying the same request again later may work: the other site
	 * could not be reached, had a server error, was busy, or asked to slow
	 * down. Refusals (a wrong key, a bad request, a full disk) are final.
	 */
	public function retryable(): bool {
		return 0 === $this->status
			|| ( $this->status >= 500 && 507 !== $this->status )
			|| in_array( $this->status, array( 408, 429 ), true )
			|| in_array( $this->error, array( 'zipline_job_busy', 'zipline_upload_busy' ), true );
	}
}
