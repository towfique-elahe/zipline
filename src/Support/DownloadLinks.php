<?php
/**
 * Signed, short-lived download links for archives.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * A link that downloads one archive without logging in, until it expires.
 *
 * Useful where a browser session is not: a download manager, wget or curl on
 * the new server, or (later) a site pulling an archive from this one. The
 * signature is an HMAC-SHA256, with a secret kept in the zipline_link_secret
 * option, over the archive's name, size and modification time and the
 * expiry. A link therefore stops working when it expires, when the archive
 * is deleted or replaced by another file of the same name, and when the
 * secret is rotated (which revokes every link at once).
 *
 * A link only needs to be valid when the download starts; a download in
 * progress is not cut off at the expiry.
 */
final class DownloadLinks {

	/**
	 * Option holding the signing secret.
	 */
	public const OPTION = 'zipline_link_secret';

	/**
	 * Default lifetime, in seconds.
	 */
	public const DEFAULT_TTL = 3600;

	public const MIN_TTL = 60;

	public const MAX_TTL = 86400;

	/**
	 * Creates the signer.
	 *
	 * @param string $secret Signing secret.
	 * @throws \InvalidArgumentException When the secret is too short to be safe.
	 */
	public function __construct( private readonly string $secret ) {
		if ( strlen( $secret ) < 32 ) {
			throw new \InvalidArgumentException( __( 'The link secret is too short.', 'zipline' ) );
		}
	}

	/**
	 * The signer for this site, if it has signed links before. Checking a
	 * link uses this, so a stranger's request never creates the secret.
	 */
	public static function existing(): ?self {
		$secret = get_option( self::OPTION );

		return is_string( $secret ) && strlen( $secret ) >= 32 ? new self( $secret ) : null;
	}

	/**
	 * The signer for this site, creating its secret on first use.
	 */
	public static function site(): self {
		$secret = get_option( self::OPTION );

		if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {

			$secret = bin2hex( random_bytes( 32 ) );
			update_option( self::OPTION, $secret, false );
		}

		return new self( $secret );
	}

	/**
	 * Revokes every link this site has handed out.
	 */
	public static function rotate(): void {
		update_option( self::OPTION, bin2hex( random_bytes( 32 ) ), false );
	}

	/**
	 * Signs a link to an archive.
	 *
	 * @param array{name: string, size: int, modified: int} $archive Archive.
	 * @param int                                           $ttl     Lifetime in seconds (clamped to MIN_TTL..MAX_TTL).
	 * @param int|null                                      $now     Current time (default: time()).
	 * @return array{expires: int, signature: string}
	 */
	public function create( array $archive, int $ttl = self::DEFAULT_TTL, ?int $now = null ): array {
		$expires = ( $now ?? time() ) + max( self::MIN_TTL, min( self::MAX_TTL, $ttl ) );

		return array(
			'expires'   => $expires,
			'signature' => $this->sign( $archive, $expires ),
		);
	}

	/**
	 * Whether a link is genuine and still valid.
	 *
	 * @param array{name: string, size: int, modified: int} $archive   Archive the link names.
	 * @param int                                           $expires   Expiry from the link.
	 * @param string                                        $signature Signature from the link.
	 * @param int|null                                      $now       Current time (default: time()).
	 */
	public function verify( array $archive, int $expires, string $signature, ?int $now = null ): bool {
		$now = $now ?? time();

		// Expired, or further out than any link this site signs.
		if ( $expires < $now || $expires > $now + self::MAX_TTL ) {
			return false;
		}

		return 1 === preg_match( '/^[a-f0-9]{64}$/', $signature ) && hash_equals( $this->sign( $archive, $expires ), $signature );
	}

	/**
	 * The signature.
	 *
	 * @param array{name: string, size: int, modified: int} $archive Archive.
	 * @param int                                           $expires Expiry.
	 */
	private function sign( array $archive, int $expires ): string {
		return hash_hmac( 'sha256', implode( "\n", array( 'zipline-download-v1', $archive['name'], (string) $archive['size'], (string) $archive['modified'], (string) $expires ) ), $this->secret );
	}
}
