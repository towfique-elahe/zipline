<?php
/**
 * Zipline's settings.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, stored together in the zipline_settings option (not autoloaded):
 *
 * - slice_seconds: most seconds one request from the admin screen works on
 *   a job (5-20). Lower it when a proxy or host cuts requests off early.
 * - upload_chunk_mb: largest upload chunk in MB (1-64), or 0 to size
 *   chunks from the server's own limits.
 * - exclude: paths every export leaves out unless changed for that export
 *   (the export screen starts with them; WP-CLI uses them without
 *   --exclude-paths).
 * - keep_jobs_days: finished jobs and their logs are deleted after this
 *   many days (0 keeps them).
 * - keep_backups: how many import backups to keep, newest first; older ones
 *   are deleted after each import (0 keeps them all).
 *
 * @phpstan-type Values array{slice_seconds: int, upload_chunk_mb: int, exclude: list<string>, keep_jobs_days: int, keep_backups: int}
 */
final class Settings {

	public const OPTION = 'zipline_settings';

	/**
	 * Defaults.
	 *
	 * @var Values
	 */
	public const DEFAULTS = array(
		'slice_seconds'   => 20,
		'upload_chunk_mb' => 0,
		'exclude'         => array(),
		'keep_jobs_days'  => 30,
		'keep_backups'    => 0,
	);

	/**
	 * Allowed range of each number.
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	public const RANGES = array(
		'slice_seconds'   => array( 5, 20 ),
		'upload_chunk_mb' => array( 0, 64 ),
		'keep_jobs_days'  => array( 0, 3650 ),
		'keep_backups'    => array( 0, 100 ),
	);

	/**
	 * Most exclusion patterns.
	 */
	public const MAX_EXCLUDE = 200;

	/**
	 * The current settings.
	 *
	 * @return array
	 * @phpstan-return Values
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );

		return self::clean( is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $name Setting name.
	 * @return mixed
	 */
	public static function value( string $name ): mixed {
		return self::get()[ $name ] ?? null;
	}

	/**
	 * Changes some settings and saves them all.
	 *
	 * @param array<string, mixed> $changes New values; unknown names are ignored.
	 * @return array
	 * @phpstan-return Values
	 */
	public static function update( array $changes ): array {
		$values = self::clean( array_intersect_key( $changes, self::DEFAULTS ) + self::get() );

		update_option( self::OPTION, $values, false );

		return $values;
	}

	/**
	 * Settings with every value present, in range and of the right type.
	 *
	 * @param array<string, mixed> $values Values to check.
	 * @return array
	 * @phpstan-return Values
	 */
	public static function clean( array $values ): array {
		$clean = self::DEFAULTS;

		foreach ( self::RANGES as $name => [ $min, $max ] ) {
			if ( isset( $values[ $name ] ) && is_numeric( $values[ $name ] ) ) {
				$clean[ $name ] = max( $min, min( $max, (int) $values[ $name ] ) );
			}
		}

		if ( isset( $values['exclude'] ) && is_array( $values['exclude'] ) ) {
			$patterns = array();

			foreach ( $values['exclude'] as $pattern ) {
				$pattern = is_string( $pattern ) ? trim( $pattern ) : '';

				if ( '' !== $pattern && strlen( $pattern ) <= 500 && ! in_array( $pattern, $patterns, true ) ) {
					$patterns[] = $pattern;
				}
			}

			$clean['exclude'] = array_slice( $patterns, 0, self::MAX_EXCLUDE );
		}

		return $clean;
	}
}
