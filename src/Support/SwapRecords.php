<?php
/**
 * What rollback needs after an import, kept in the storage folder.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One JSON file per import (jobs/swap-<backup prefix>.json). Files survive
 * the database swap, unlike options, so the record is there when the user
 * wants to roll back.
 *
 * A record also names the import job, whose folder in backups/ holds the
 * files the import replaced (see Backups::snapshot()).
 *
 * @phpstan-type Record array{created: int, source: string, job: string|null, swap: array<string, mixed>}
 */
final class SwapRecords {

	/**
	 * Saves a swap record.
	 *
	 * @param array<string, mixed> $swap   Record returned by TableSwapper::swap().
	 * @param string               $source Imported site's URL.
	 * @param string|null          $job    ID of the import job, which kept the replaced files.
	 */
	public static function save( array $swap, string $source, ?string $job = null ): void {
		$record = array(
			'created' => time(),
			'source'  => $source,
			'job'     => $job,
			'swap'    => $swap,
		);

		file_put_contents( self::file( (string) $swap['backup_prefix'] ), (string) wp_json_encode( $record ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder.
	}

	/**
	 * All records, newest first, by backup prefix.
	 *
	 * @return array<string, array{created: int, source: string, job: string|null, swap: array<string, mixed>}>
	 */
	public static function all(): array {
		$records = array();

		foreach ( (array) glob( Storage::path( 'jobs/swap-zlb_*.json' ) ) as $file ) {
			$data = json_decode( (string) file_get_contents( (string) $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

			if ( is_array( $data ) && isset( $data['swap']['backup_prefix'], $data['created'] ) ) {
				$records[ (string) $data['swap']['backup_prefix'] ] = array(
					'created' => (int) $data['created'],
					'source'  => (string) ( $data['source'] ?? '' ),
					'job'     => is_string( $data['job'] ?? null ) ? $data['job'] : null,
					'swap'    => (array) $data['swap'],
				);
			}
		}

		uasort( $records, static fn( array $a, array $b ): int => $b['created'] <=> $a['created'] );

		return $records;
	}

	/**
	 * Deletes a record.
	 *
	 * @param string $backup_prefix Backup prefix.
	 */
	public static function delete( string $backup_prefix ): void {
		$file = self::file( $backup_prefix );

		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Path of a record.
	 *
	 * @param string $backup_prefix Backup prefix.
	 */
	private static function file( string $backup_prefix ): string {
		return Storage::path( 'jobs/swap-' . preg_replace( '/[^a-z0-9_]/', '', $backup_prefix ) . '.json' );
	}
}
