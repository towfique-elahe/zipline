<?php
/**
 * The backups imports leave behind: database tables and replaced files.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

use Zipline\Database\Target\TargetInterface;
use Zipline\Database\TableSwapper;
use Zipline\Filesystem\FileSnapshot;
use Zipline\Jobs\Job;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * An import keeps the site it replaced: the old tables under a zlb_xxxxxx_
 * prefix (TableSwapper), the files it overwrote in backups/<import job>/
 * (FileSnapshot), and a record tying both together (SwapRecords).
 *
 * Only the newest backup can be rolled back to: an older one's files were
 * changed again by the imports after it. Rolling back uses the backup up, so
 * the one before it becomes the newest.
 *
 * @phpstan-type Item array{backup: string, created: int|null, source: string|null, tables: int, job: string|null, files: array{replaced: int, added: int, bytes: int}|null, latest: bool, restorable: bool}
 */
final class Backups {

	/**
	 * Where an import job keeps the files it replaced.
	 *
	 * @param string $job_id Import job ID.
	 * @throws \InvalidArgumentException When the ID is not a job ID.
	 */
	public static function snapshot( string $job_id ): FileSnapshot {
		if ( 1 !== preg_match( Job::ID_PATTERN, $job_id ) ) {
			throw new \InvalidArgumentException( __( 'Invalid job ID.', 'zipline' ) );
		}

		return new FileSnapshot( Storage::path( 'backups/' . $job_id ) );
	}

	/**
	 * Every backup, newest first: those with a record, then stray backup
	 * tables without one (they can be deleted, not restored).
	 *
	 * @param TargetInterface $target Database.
	 * @return list<array>
	 * @phpstan-return list<Item>
	 */
	public static function all( TargetInterface $target ): array {
		$records = SwapRecords::all();
		$latest  = array_key_first( $records );
		$counts  = array();

		foreach ( $target->tables_with_prefix( 'zlb_' ) as $table ) {
			$prefix            = substr( $table, 0, 11 );
			$counts[ $prefix ] = ( $counts[ $prefix ] ?? 0 ) + 1;
		}

		$items = array();

		foreach ( $records as $prefix => $record ) {
			$files   = null === $record['job'] ? null : self::snapshot( $record['job'] );
			$tables  = $counts[ $prefix ] ?? 0;
			$items[] = array(
				'backup'     => $prefix,
				'created'    => $record['created'],
				'source'     => $record['source'],
				'tables'     => $tables,
				'job'        => $record['job'],
				'files'      => null !== $files && $files->exists() ? $files->summary() : null,
				'latest'     => $prefix === $latest,
				'restorable' => $prefix === $latest && $tables > 0,
			);
			unset( $counts[ $prefix ] );
		}

		foreach ( $counts as $prefix => $tables ) {
			$items[] = array(
				'backup'     => $prefix,
				'created'    => null,
				'source'     => null,
				'tables'     => $tables,
				'job'        => null,
				'files'      => null,
				'latest'     => false,
				'restorable' => false,
			);
		}

		return $items;
	}

	/**
	 * The newest backup with a record, if any.
	 */
	public static function latest(): ?string {
		$prefix = array_key_first( SwapRecords::all() );

		return null === $prefix ? null : (string) $prefix;
	}

	/**
	 * Why a backup cannot be rolled back to, or null when it can.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $prefix Backup prefix.
	 */
	public static function rollback_problem( TargetInterface $target, string $prefix ): ?string {
		$records = SwapRecords::all();

		if ( ! isset( $records[ $prefix ] ) ) {
			return sprintf(
				/* translators: %s: backup name (a table prefix). */
				__( 'There is no backup %s to roll back to.', 'zipline' ),
				$prefix
			);
		}

		if ( array_key_first( $records ) !== $prefix ) {
			return sprintf(
				/* translators: %s: backup name (a table prefix). */
				__( 'Only the newest backup can be rolled back to; %s is older. Roll back the later import first.', 'zipline' ),
				$prefix
			);
		}

		if ( array() === $target->tables_with_prefix( $prefix ) ) {
			return sprintf(
				/* translators: %s: backup name (a table prefix). */
				__( 'The database tables of backup %s are gone, so it cannot be restored.', 'zipline' ),
				$prefix
			);
		}

		return null;
	}

	/**
	 * Deletes all but the newest $keep backups that have a record.
	 *
	 * @param TargetInterface $target Database.
	 * @param int             $keep   Backups to keep; 0 keeps them all.
	 * @return list<string> Backups deleted.
	 * @throws \Zipline\Database\ImportException When a table cannot be dropped.
	 */
	public static function prune( TargetInterface $target, int $keep ): array {
		if ( $keep <= 0 ) {
			return array();
		}

		$deleted = array();

		foreach ( array_slice( array_keys( SwapRecords::all() ), $keep ) as $prefix ) {
			self::delete( $target, (string) $prefix );
			$deleted[] = (string) $prefix;
		}

		return $deleted;
	}

	/**
	 * Deletes a backup: its tables, its files and its record.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $prefix Backup prefix.
	 * @return int Tables dropped.
	 * @throws \Zipline\Database\ImportException When the prefix is invalid or a table cannot be dropped.
	 */
	public static function delete( TargetInterface $target, string $prefix ): int {
		$dropped = TableSwapper::drop_backups( $target, $prefix );
		$record  = SwapRecords::all()[ $prefix ] ?? null;

		if ( null !== $record && null !== $record['job'] ) {
			self::snapshot( $record['job'] )->delete();
		}

		SwapRecords::delete( $prefix );

		return $dropped;
	}
}
