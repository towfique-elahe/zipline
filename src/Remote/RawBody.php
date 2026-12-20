<?php
/**
 * Bytes to answer a remote request with, instead of JSON.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Put in a WP_REST_Response as its data, a RawBody is sent as is by
 * Auth::serve(), signed like any other answer. Archive chunks travel this
 * way: base64 in JSON would add a third to every download.
 */
final class RawBody {

	/**
	 * Creates the body.
	 *
	 * @param string $bytes Bytes to send.
	 * @param string $type  Content type.
	 */
	public function __construct(
		public readonly string $bytes,
		public readonly string $type = 'application/octet-stream'
	) {}
}
