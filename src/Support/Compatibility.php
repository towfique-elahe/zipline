<?php
/**
 * Whether this server is ready to move a site, and what may go wrong.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Archive\Format;
use Zipline\Database\Engine;
use Zipline\Database\EngineDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Checks shown before anything starts: on the Overview screen, to the other
 * site in a handshake, and in the log of every export and import.
 *
 * - Errors stop every job here: a multisite network (Zipline 1.0 moves
 *   single sites), no storage folder, almost no disk space.
 * - Warnings explain what will be slower or not work: no zlib (archives are
 *   not compressed), little memory, a short time limit PHP may not extend,
 *   blocked outgoing requests or no HTTPS support (push and pull), less disk
 *   space than the site, and database versions Zipline is not tested on.
 *
 * evaluate() decides from plain facts, so it can be tested without a
 * server; facts() gathers them here.
 *
 * @phpstan-type Facts array{multisite: bool, storage: bool, free: int|null, size: int, zlib: bool, memory: int, max_execution_time: int, can_extend_time: bool, http_blocked: bool, https: bool, engine: Engine}
 * @phpstan-type Check array{id: string, level: string, message: string}
 */
final class Compatibility {

	public const ERROR   = 'error';
	public const WARNING = 'warning';

	/**
	 * Below this much free disk space, nothing can be moved.
	 */
	public const MIN_FREE_BYTES = 104857600;

	/**
	 * Memory below which big sites get slow and risky.
	 */
	private const LOW_MEMORY = 134217728;

	/**
	 * A time limit this short, which PHP cannot extend, cuts heavy steps off.
	 */
	private const SHORT_TIME = 15;

	/**
	 * Oldest database versions Zipline is tested with.
	 */
	private const TESTED = array(
		Engine::MYSQL   => '5.7',
		Engine::MARIADB => '10.3',
	);

	/**
	 * Oldest SQLite integration (WordPress Studio, Playground) tested with.
	 */
	private const TESTED_SQLITE_DRIVER = '2.1.0';

	/**
	 * This server's checks.
	 *
	 * @param bool $measure Compare free disk space with the site's size (which
	 *                      may take a moment to measure the first time).
	 * @return list<array{id: string, level: string, message: string}>
	 */
	public static function checks( bool $measure = true ): array {
		return self::evaluate( self::facts( $measure ) );
	}

	/**
	 * Whether this site can run jobs at all; the reason when it cannot.
	 */
	public static function blocker(): ?string {
		if ( is_multisite() ) {
			return self::evaluate( array( 'multisite' => true ) + self::facts( false ) )[0]['message'];
		}

		return null;
	}

	/**
	 * Logs this server's warnings at the start of a job. Disk space and the
	 * errors are left out: the steps check those themselves, against the
	 * real size of what they move.
	 *
	 * @param Logger $log Job log.
	 */
	public static function log_warnings( Logger $log ): void {
		foreach ( self::checks( false ) as $check ) {
			if ( self::WARNING === $check['level'] && 'disk' !== $check['id'] ) {
				$log->warning(
					sprintf(
						/* translators: %s: a warning about this server. */
						__( 'This server: %s', 'zipline' ),
						$check['message']
					)
				);
			}
		}
	}

	/**
	 * The checks' warnings and errors as sentences, for a log.
	 *
	 * @param list<array{id: string, level: string, message: string}> $checks Checks.
	 * @return list<string>
	 */
	public static function messages( array $checks ): array {
		return array_map( static fn( array $check ): string => $check['message'], $checks );
	}

	/**
	 * Decides the checks from facts about a server.
	 *
	 * @param array $facts Facts (see facts()).
	 * @phpstan-param Facts $facts
	 * @return list<array{id: string, level: string, message: string}> Errors first.
	 */
	public static function evaluate( array $facts ): array {
		$checks = array();
		$add    = static function ( string $id, string $level, string $message ) use ( &$checks ): void {
			$checks[] = array(
				'id'      => $id,
				'level'   => $level,
				'message' => $message,
			);
		};

		if ( $facts['multisite'] ) {
			$add( 'multisite', self::ERROR, __( 'This is a multisite network. Zipline 1.0 moves single sites only, so it cannot export, import, push or pull here.', 'zipline' ) );
		}

		if ( ! $facts['storage'] ) {
			$add( 'storage', self::ERROR, __( 'Zipline cannot create its storage folder. Make wp-content (or wp-content/uploads) writable by the web server.', 'zipline' ) );
		}

		if ( null !== $facts['free'] && $facts['free'] < self::MIN_FREE_BYTES ) {
			$add(
				'disk',
				self::ERROR,
				sprintf(
					/* translators: %s: free disk space, such as 52.4 MB. */
					__( 'Only %s of disk space is free. Free up space before moving a site.', 'zipline' ),
					Bytes::format( $facts['free'] )
				)
			);
		} elseif ( null !== $facts['free'] && $facts['free'] < $facts['size'] ) {
			$add(
				'disk',
				self::WARNING,
				sprintf(
					/* translators: 1: free disk space, such as 1.2 GB, 2: size of this site, such as 3.4 GB. */
					__( 'Only %1$s of disk space is free, less than this site’s %2$s. An export, or an import of a site this size, may not fit.', 'zipline' ),
					Bytes::format( $facts['free'] ),
					Bytes::format( $facts['size'] )
				)
			);
		}

		if ( ! $facts['zlib'] ) {
			$add( 'zlib', self::WARNING, __( 'PHP’s zlib extension is missing, so archives are stored uncompressed and come out larger. Ask your host to enable it.', 'zipline' ) );
		}

		if ( $facts['memory'] > 0 && $facts['memory'] < self::LOW_MEMORY ) {
			$add(
				'memory',
				self::WARNING,
				sprintf(
					/* translators: %s: memory limit, such as 64.0 MB. */
					__( 'PHP may use only %s of memory. Zipline works in small pieces, but large sites are faster and safer with 128 MB or more (memory_limit or WP_MAX_MEMORY_LIMIT).', 'zipline' ),
					Bytes::format( $facts['memory'] )
				)
			);
		}

		if ( $facts['max_execution_time'] > 0 && $facts['max_execution_time'] < self::SHORT_TIME && ! $facts['can_extend_time'] ) {
			$add(
				'time',
				self::WARNING,
				sprintf(
					/* translators: %d: number of seconds. */
					_n(
						'PHP stops requests after %d second and Zipline cannot extend that. It works in shorter pieces, but a very large table or file may not fit; WP-CLI (wp zipline) has no time limit.',
						'PHP stops requests after %d seconds and Zipline cannot extend that. It works in shorter pieces, but a very large table or file may not fit; WP-CLI (wp zipline) has no time limit.',
						$facts['max_execution_time'],
						'zipline'
					),
					$facts['max_execution_time']
				)
			);
		}

		if ( $facts['http_blocked'] ) {
			$add( 'http', self::WARNING, __( 'WP_HTTP_BLOCK_EXTERNAL blocks outgoing requests, so push and pull cannot reach other sites (unless they are listed in WP_ACCESSIBLE_HOSTS). Export and import still work.', 'zipline' ) );
		}

		if ( ! $facts['https'] ) {
			$add( 'https', self::WARNING, __( 'PHP has neither cURL nor OpenSSL, so it cannot open https connections: push and pull to https sites will not work. Export and import still work.', 'zipline' ) );
		}

		$engine = $facts['engine'];
		$tested = self::TESTED[ $engine->type ] ?? null;
		$number = (string) preg_replace( '/^(\d+(?:\.\d+)*).*$/', '$1', $engine->version );

		if ( null !== $tested && '' !== $number && version_compare( $number, $tested, '<' ) ) {
			$add(
				'database',
				self::WARNING,
				sprintf(
					/* translators: 1: database product, MySQL or MariaDB, 2: its version on this site, 3: oldest version Zipline is tested with. */
					__( 'This site runs %1$s %2$s. Zipline is tested with %1$s %3$s and newer; moves will likely work, but check the site carefully afterwards.', 'zipline' ),
					$engine->name(),
					$number,
					$tested
				)
			);
		}

		if ( $engine->is_sqlite() && '' !== $engine->driver_version && version_compare( $engine->driver_version, self::TESTED_SQLITE_DRIVER, '<' ) ) {
			$add(
				'database',
				self::WARNING,
				sprintf(
					/* translators: 1: version of the SQLite integration on this site, 2: oldest version Zipline is tested with. */
					__( 'This site uses SQLite integration %1$s. Zipline is tested with %2$s and newer; update WordPress Studio (or the SQLite Database Integration plugin) first.', 'zipline' ),
					$engine->driver_version,
					self::TESTED_SQLITE_DRIVER
				)
			);
		}

		usort( $checks, static fn( array $a, array $b ): int => ( self::ERROR === $b['level'] ) <=> ( self::ERROR === $a['level'] ) );

		return $checks;
	}

	/**
	 * Facts about this server.
	 *
	 * @param bool $measure Include the site's size (0 otherwise).
	 * @phpstan-return Facts
	 */
	public static function facts( bool $measure = true ): array {
		$engine   = EngineDetector::detect();
		$free     = function_exists( 'disk_free_space' ) ? @disk_free_space( Storage::path() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		// What a job really gets: every job asks WordPress to raise the limit
		// for Zipline (to WP_MAX_MEMORY_LIMIT), which a host may refuse.
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'zipline' );
		}

		$memory = Limits::to_bytes( (string) ini_get( 'memory_limit' ) ); // 0: no limit.

		return array(
			'multisite'          => is_multisite(),
			'storage'            => Storage::ensure(),
			'free'               => false === $free ? null : (int) $free,
			'size'               => $measure ? SiteSize::get( $engine )['total'] : 0,
			'zlib'               => Format::can_compress(),
			'memory'             => $memory,
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
			'can_extend_time'    => function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', $disabled, true ),
			'http_blocked'       => defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL,
			'https'              => function_exists( 'curl_init' ) || extension_loaded( 'openssl' ),
			'engine'             => $engine,
		);
	}
}
