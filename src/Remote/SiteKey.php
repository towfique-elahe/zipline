<?php
/**
 * This site's own connection key.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

use Zipline\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The key other sites must sign with to push to or pull from this one.
 *
 * One key at a time, in the zipline_remote_key option (not autoloaded).
 * Creating a key replaces the old one, which stops working at once;
 * revoking deletes it, after which this site refuses every remote request.
 *
 * The secret is stored as is, because checking a signature needs it (unlike
 * a password, it cannot be stored hashed). It is shown to the administrator
 * only in the answer that creates it, and exports leave the option out
 * (Exporter::OWN_OPTION_PREFIX), so an archive never carries it. An import
 * keeps the destination's own key (TableSwapper keeps every zipline_*
 * option), so the connection still works after a push.
 */
final class SiteKey {

	public const OPTION = 'zipline_remote_key';

	/**
	 * Lifetimes offered, in seconds; 0 means the key does not expire.
	 */
	public const LIFETIMES = array( 0, 3600, 86400, 604800, 2592000 );

	/**
	 * This site's key, or null when it has none. An expired key is still
	 * returned, so the admin screen can say that it expired.
	 */
	public static function get(): ?ConnectionKey {
		return ConnectionKey::from_array( get_option( self::OPTION ) );
	}

	/**
	 * Creates a new key, replacing any old one.
	 *
	 * @param int      $lifetime Seconds until it expires; 0 for never.
	 * @param int|null $now      Current time (default: time()).
	 */
	public static function create( int $lifetime = 0, ?int $now = null ): ConnectionKey {
		$now = $now ?? time();
		$key = ConnectionKey::generate( self::api(), $lifetime > 0 ? $now + $lifetime : null, $now );

		Storage::ensure();
		update_option( self::OPTION, $key->to_array(), false );

		return $key;
	}

	/**
	 * This site's Zipline API address, as keys carry it: the index.php
	 * ?rest_route= form, never /wp-json/. That form works whatever the
	 * permalink settings, which matters because an import replaces them with
	 * the source site's: a push to a site with pretty permalinks from a
	 * Studio site with plain ones would otherwise lose its address halfway.
	 * (index.php rather than /, as core does: nginx will not redirect a POST.)
	 */
	public static function api(): string {
		return trailingslashit( home_url() ) . 'index.php?rest_route=/zipline/v1';
	}

	/**
	 * Deletes the key: other sites can no longer connect.
	 */
	public static function revoke(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The key without its secret, for the admin screen.
	 *
	 * @param ConnectionKey|null $key Key.
	 * @param int|null           $now Current time (default: time()).
	 * @return array{exists: bool, id: string|null, api: string|null, created: int|null, expires: int|null, expired: bool}
	 */
	public static function describe( ?ConnectionKey $key, ?int $now = null ): array {
		return array(
			'exists'  => null !== $key,
			'id'      => $key?->id,
			'api'     => $key?->api,
			'created' => null === $key || 0 === $key->created ? null : $key->created,
			'expires' => $key?->expires,
			'expired' => null !== $key && $key->expired( $now ),
		);
	}
}
