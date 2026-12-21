<?php
/**
 * The other sites this one can push to and pull from.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Connections, in the zipline_connections option (not autoloaded), keyed by
 * a short random id. Each holds the other site's connection key and what
 * its last handshake said about it.
 *
 * Exports leave this option out (Exporter::OWN_OPTION_PREFIX): the keys are
 * secrets, and an archive must not carry them.
 *
 * @phpstan-type Connection array{id: string, label: string, key: array{api: string, id: string, secret: string, expires: int|null, created: int}, added: int, checked: int, site: array<string, mixed>}
 */
final class Connections {

	public const OPTION = 'zipline_connections';

	/**
	 * Connection ids: 8 hex digits.
	 */
	public const ID_PATTERN = '/^[a-f0-9]{8}$/';

	/**
	 * Every connection, oldest first.
	 *
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Connection>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$all    = array();

		foreach ( is_array( $stored ) ? $stored : array() as $id => $connection ) {
			if ( is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id ) && is_array( $connection ) && null !== ConnectionKey::from_array( $connection['key'] ?? null ) ) {
				$all[ $id ] = array(
					'id'      => $id,
					'label'   => is_string( $connection['label'] ?? null ) ? $connection['label'] : '',
					'key'     => $connection['key'],
					'added'   => (int) ( $connection['added'] ?? 0 ),
					'checked' => (int) ( $connection['checked'] ?? 0 ),
					'site'    => is_array( $connection['site'] ?? null ) ? $connection['site'] : array(),
				);
			}
		}

		return $all;
	}

	/**
	 * One connection, or null.
	 *
	 * @param string $id Connection id.
	 * @return array<string, mixed>|null
	 * @phpstan-return Connection|null
	 */
	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * A connection's key, or null when there is no such connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function key( string $id ): ?ConnectionKey {
		$connection = self::get( $id );

		return null === $connection ? null : ConnectionKey::from_array( $connection['key'] );
	}

	/**
	 * Saves a connection after a successful handshake. A key for a site
	 * already connected (same address) replaces the old key there.
	 *
	 * @param ConnectionKey        $key       The other site's key.
	 * @param array<string, mixed> $handshake What the handshake returned.
	 * @param string               $label     Name to show; the other site's name when empty.
	 * @return array<string, mixed>
	 * @phpstan-return Connection
	 */
	public static function save( ConnectionKey $key, array $handshake, string $label = '' ): array {
		$all = self::all();
		$id  = null;

		foreach ( $all as $existing ) {
			if ( $existing['key']['api'] === $key->api ) {
				$id = $existing['id'];
			}
		}

		$id    = $id ?? bin2hex( random_bytes( 4 ) );
		$label = trim( $label );

		$all[ $id ] = array(
			'id'      => $id,
			'label'   => '' !== $label ? $label : ( $all[ $id ]['label'] ?? '' ),
			'key'     => $key->to_array(),
			'added'   => $all[ $id ]['added'] ?? time(),
			'checked' => time(),
			'site'    => self::site( $handshake ),
		);

		update_option( self::OPTION, $all, false );

		return $all[ $id ];
	}

	/**
	 * Records a fresh handshake with a connection.
	 *
	 * @param string               $id        Connection id.
	 * @param array<string, mixed> $handshake What the handshake returned.
	 */
	public static function touch( string $id, array $handshake ): void {
		$all = self::all();

		if ( isset( $all[ $id ] ) ) {
			$all[ $id ]['checked'] = time();
			$all[ $id ]['site']    = self::site( $handshake );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Forgets a connection.
	 *
	 * @param string $id Connection id.
	 * @return bool Whether it existed.
	 */
	public static function remove( string $id ): bool {
		$all = self::all();

		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}

		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );

		return true;
	}

	/**
	 * A connection as the admin screen shows it: never the secret.
	 *
	 * @param array<string, mixed> $connection Connection.
	 * @phpstan-param Connection $connection
	 * @return array<string, mixed>
	 */
	public static function present( array $connection ): array {
		$site = $connection['site'];

		return array(
			'id'      => $connection['id'],
			'label'   => '' !== $connection['label'] ? $connection['label'] : (string) ( $site['name'] ?? $site['home'] ?? $connection['key']['api'] ),
			'api'     => $connection['key']['api'],
			'keyId'   => $connection['key']['id'],
			'expires' => $connection['key']['expires'],
			'secure'  => str_starts_with( strtolower( $connection['key']['api'] ), 'https://' ),
			'added'   => $connection['added'],
			'checked' => $connection['checked'],
			'site'    => $site,
		);
	}

	/**
	 * What to keep from a handshake.
	 *
	 * @param array<string, mixed> $handshake Handshake.
	 * @return array<string, mixed>
	 */
	private static function site( array $handshake ): array {
		$site   = is_array( $handshake['site'] ?? null ) ? $handshake['site'] : array();
		$engine = is_array( $handshake['engine'] ?? null ) ? $handshake['engine'] : array();

		return array(
			'name'      => (string) ( $site['name'] ?? '' ),
			'home'      => (string) ( $site['home'] ?? '' ),
			'engine'    => (string) ( $engine['label'] ?? '' ),
			'zipline'   => (string) ( $handshake['zipline'] ?? '' ),
			'wordpress' => (string) ( $handshake['wordpress'] ?? '' ),
			'php'       => (string) ( $handshake['php'] ?? '' ),
		);
	}
}
