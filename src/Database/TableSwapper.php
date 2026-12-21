<?php
/**
 * Swaps imported tables in for the live ones, keeping a backup to roll back to.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

use Zipline\Database\Target\TargetInterface;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Makes the imported zlt_ tables live in one atomic step.
 *
 * Every live table about to be replaced is kept as zlb_<random>_<name>, so the
 * site can be rolled back exactly. Live tables the import does not contain are
 * left alone.
 *
 * - MySQL and MariaDB: a single RENAME TABLE statement, which is atomic and
 *   instant whatever the table sizes.
 * - SQLite: WordPress's SQLite driver cannot rename tables, so each table is
 *   recreated under its new name and its rows copied, all inside one
 *   transaction. SQLite runs DDL transactionally, so the swap is still
 *   all-or-nothing.
 *
 * Before swapping, two things are carried over from the live site so the
 * running migration survives the swap: every zipline_* option (Zipline's
 * storage location, connection keys), and Zipline's own entry in
 * active_plugins.
 *
 * @phpstan-type Entry array{temp: string, final: string, backup: string|null}
 * @phpstan-type Swap array{
 *     temp_prefix: string,
 *     backup_prefix: string,
 *     tables: list<Entry>,
 *     preserved_options: int,
 *     swapped: bool,
 *     rolled_back: bool
 * }
 */
final class TableSwapper {

	/**
	 * Backup prefixes look like zlb_ab12cd_.
	 */
	public const BACKUP_PREFIX_PATTERN = '/^zlb_[a-z0-9]{6}_$/';

	private const MAX_IDENTIFIER_LENGTH = 64;

	/**
	 * Swaps a finished import in. Safe to call again after a crash: it picks up the recorded outcome.
	 *
	 * @param array           $import        Finished Importer cursor.
	 * @param TargetInterface $target        Destination database.
	 * @param string          $plugin_file   Zipline's plugin basename, kept in active_plugins (such as zipline/zipline.php); '' to skip.
	 * @param string|null     $backup_prefix Backup prefix (default: random zlb_xxxxxx_).
	 * @return array
	 * @throws ImportException When a staged table is missing or the swap fails.
	 * @phpstan-param array{temp_prefix: string, source_prefix: string, dest_prefix: string, tables: array<string, array{temp: string, final: string}>} $import
	 * @phpstan-return Swap
	 */
	public static function swap( array $import, TargetInterface $target, string $plugin_file = '', ?string $backup_prefix = null ): array {
		$state_table = Importer::state_table( $import['temp_prefix'] );

		$target->open( $import['temp_prefix'] );

		$recorded = StateStore::read( $target, $state_table, StateStore::SWAP );
		if ( null !== $recorded ) {
			/**
			 * The swap recorded by an earlier call.
			 *
			 * @phpstan-var Swap $recorded
			 */
			return self::settle( $recorded, $target, $state_table );
		}

		$backup_prefix = $backup_prefix ?? 'zlb_' . substr( bin2hex( random_bytes( 3 ) ), 0, 6 ) . '_';

		if ( 1 !== preg_match( self::BACKUP_PREFIX_PATTERN, $backup_prefix ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table prefix of a backup. */
					__( 'Invalid backup prefix %s.', 'zipline' ),
					$backup_prefix
				)
			);
		}

		$swap = self::plan( $import, $target, $backup_prefix );

		$swap['preserved_options'] = self::preserve_options( $import, $target, $plugin_file );

		StateStore::write( $target, $state_table, StateStore::SWAP, $swap );

		if ( $target->engine()->is_sqlite() ) {
			$swap['swapped'] = true;
			self::copy_swap( $swap, $target, $state_table, false );
		} else {
			self::rename( $target, self::rename_pairs( $swap['tables'], false ) );
			$swap['swapped'] = true;
			StateStore::write( $target, $state_table, StateStore::SWAP, $swap );
		}

		return $swap;
	}

	/**
	 * Puts the backed-up tables back and removes the imported ones.
	 *
	 * Zipline's own options (zipline_*) stay as they are now, as they do on
	 * import: the backup still holds the connection key, connections and
	 * link secret from before the import, and bringing those back would
	 * revive a key the admin has since revoked or replaced.
	 *
	 * @param array           $swap          Record returned by swap().
	 * @param TargetInterface $target        Destination database.
	 * @param string          $options_table The live options table (such as wp_options), whose
	 *                                       zipline_* rows are kept; '' to restore the backup as is.
	 * @return array
	 * @throws ImportException When the rollback fails.
	 * @phpstan-param Swap $swap
	 * @phpstan-return Swap
	 */
	public static function rollback( array $swap, TargetInterface $target, string $options_table = '' ): array {
		if ( ! $swap['swapped'] || $swap['rolled_back'] ) {
			return $swap;
		}

		$target->open( $swap['temp_prefix'] );

		foreach ( $swap['tables'] as $entry ) {
			if ( '' !== $options_table && $options_table === $entry['final'] && null !== $entry['backup'] ) {
				self::carry_options( $target, $options_table, $entry['backup'] );
			}
		}

		$swap['rolled_back'] = true;

		// Atomic on its own (one RENAME, or one transaction), so no progress record is needed.
		if ( $target->engine()->is_sqlite() ) {
			self::copy_swap( $swap, $target, null, true );
		} else {
			self::rename( $target, self::rename_pairs( $swap['tables'], true ) );
		}

		// The imported tables are now back under their temporary names; remove them and any leftovers.
		foreach ( $swap['tables'] as $entry ) {
			$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( $entry['temp'] ) );
		}
		$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( Importer::state_table( $swap['temp_prefix'] ) ) );

		return $swap;
	}

	/**
	 * Drops the backup tables of a swap, once the user no longer needs to roll back.
	 *
	 * @param TargetInterface $target        Database.
	 * @param string          $backup_prefix Backup prefix (zlb_xxxxxx_).
	 * @return int Tables dropped.
	 * @throws ImportException When the prefix is invalid or a drop fails.
	 */
	public static function drop_backups( TargetInterface $target, string $backup_prefix ): int {
		if ( 1 !== preg_match( self::BACKUP_PREFIX_PATTERN, $backup_prefix ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table prefix of a backup. */
					__( 'Invalid backup prefix %s.', 'zipline' ),
					$backup_prefix
				)
			);
		}

		$target->open( $backup_prefix );
		$tables = $target->tables_with_prefix( $backup_prefix );

		foreach ( $tables as $table ) {
			$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( $table ) );
		}

		return count( $tables );
	}

	/**
	 * Works out, for every imported table, its live name and whether a live table must be backed up.
	 *
	 * @param array           $import        Import cursor.
	 * @param TargetInterface $target        Database.
	 * @param string          $backup_prefix Backup prefix.
	 * @return array
	 * @throws ImportException When a staged table is missing.
	 * @phpstan-param array{temp_prefix: string, tables: array<string, array{temp: string, final: string}>} $import
	 * @phpstan-return Swap
	 */
	private static function plan( array $import, TargetInterface $target, string $backup_prefix ): array {
		$existing = array_flip( $target->tables_with_prefix( '' ) );
		$tables   = array();

		foreach ( $import['tables'] as $names ) {
			if ( ! isset( $existing[ $names['temp'] ] ) ) {
				throw new ImportException(
					sprintf(
						/* translators: %s: database table name. */
						__( 'The imported table %s is missing, so nothing was swapped. Run the import again.', 'zipline' ),
						$names['temp']
					)
				);
			}

			$backup = null;
			if ( isset( $existing[ $names['final'] ] ) ) {
				$backup = $backup_prefix . $names['final'];
				if ( strlen( $backup ) > self::MAX_IDENTIFIER_LENGTH ) {
					$backup = $backup_prefix . 'h' . substr( md5( $names['final'] ), 0, 16 );
				}
			}

			$tables[] = array(
				'temp'   => $names['temp'],
				'final'  => $names['final'],
				'backup' => $backup,
			);
		}

		return array(
			'temp_prefix'       => $import['temp_prefix'],
			'backup_prefix'     => $backup_prefix,
			'tables'            => $tables,
			'preserved_options' => 0,
			'swapped'           => false,
			'rolled_back'       => false,
		);
	}

	/**
	 * Copies zipline_* options from the live options table into the imported one,
	 * and makes sure Zipline stays in active_plugins.
	 *
	 * @param array           $import      Import cursor.
	 * @param TargetInterface $target      Database.
	 * @param string          $plugin_file Zipline's plugin basename, or ''.
	 * @return int Options carried over.
	 * @throws ImportException When a query fails.
	 * @phpstan-param array{source_prefix: string, dest_prefix: string, tables: array<string, array{temp: string, final: string}>} $import
	 */
	private static function preserve_options( array $import, TargetInterface $target, string $plugin_file ): int {
		// By the name it will go live under, not the source's name for it: the
		// manifest's prefix could disagree with the dump's tables.
		$live   = $import['dest_prefix'] . 'options';
		$staged = null;

		foreach ( $import['tables'] as $names ) {
			if ( $live === $names['final'] ) {
				$staged = $names['temp'];
				break;
			}
		}

		if ( null === $staged ) {
			return 0;
		}

		$count = self::carry_options( $target, $live, $staged );

		if ( '' !== $plugin_file ) {
			self::keep_plugin_active( $target, RowEscaper::identifier( $staged ), $plugin_file );
		}

		return $count;
	}

	/**
	 * Replaces the zipline_* options in one options table with those of another.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $from   Table to copy from (the live options).
	 * @param string          $into   Table to copy into.
	 * @return int Options copied.
	 * @throws ImportException When a query fails.
	 */
	private static function carry_options( TargetInterface $target, string $from, string $into ): int {
		if ( ! in_array( $from, $target->tables_with_prefix( $from ), true ) ) {
			return 0;
		}

		// SUBSTRING rather than LIKE: the SQLite driver has no LIKE ... ESCAPE, and "_" is a wildcard.
		$ours = "SUBSTRING(`option_name`, 1, 8) = 'zipline_'";
		$into = RowEscaper::identifier( $into );

		$target->execute( "DELETE FROM {$into} WHERE {$ours}" );

		return $target->execute(
			"INSERT INTO {$into} (`option_name`, `option_value`, `autoload`) SELECT `option_name`, `option_value`, `autoload` FROM "
			. RowEscaper::identifier( $from ) . " WHERE {$ours}"
		);
	}

	/**
	 * Adds Zipline to the imported active_plugins option if it is missing.
	 *
	 * The active_plugins option is a plain list of strings, so it is safe to
	 * read with unserialize() limited to no classes.
	 *
	 * @param TargetInterface $target      Database.
	 * @param string          $staged      Quoted staged options table.
	 * @param string          $plugin_file Plugin basename.
	 * @throws ImportException When a query fails.
	 */
	private static function keep_plugin_active( TargetInterface $target, string $staged, string $plugin_file ): void {
		$value   = $target->value( "SELECT `option_value` FROM {$staged} WHERE `option_name` = 'active_plugins'" );
		$plugins = null === $value ? array() : unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Plain string list; classes disallowed.

		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		if ( in_array( $plugin_file, $plugins, true ) ) {
			return;
		}

		$plugins[] = $plugin_file;
		$encoded   = RowEscaper::value( serialize( array_values( $plugins ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_plugins serialized.

		if ( null === $value ) {
			$target->execute( "INSERT INTO {$staged} (`option_name`, `option_value`, `autoload`) VALUES ('active_plugins', {$encoded}, 'yes')" );
		} else {
			$target->execute( "UPDATE {$staged} SET `option_value` = {$encoded} WHERE `option_name` = 'active_plugins'" );
		}
	}

	/**
	 * RENAME TABLE pairs for swapping in, or for rolling back.
	 *
	 * @param array $tables   Swap entries.
	 * @param bool  $rollback Whether to undo the swap.
	 * @return array<string, string> Old name => new name, in execution order.
	 * @phpstan-param list<Entry> $tables
	 */
	private static function rename_pairs( array $tables, bool $rollback ): array {
		$pairs = array();

		foreach ( $tables as $entry ) {
			if ( $rollback ) {
				$pairs[ $entry['final'] ] = $entry['temp'];
				if ( null !== $entry['backup'] ) {
					$pairs[ $entry['backup'] ] = $entry['final'];
				}
			} else {
				if ( null !== $entry['backup'] ) {
					$pairs[ $entry['final'] ] = $entry['backup'];
				}
				$pairs[ $entry['temp'] ] = $entry['final'];
			}
		}

		return $pairs;
	}

	/**
	 * Runs all renames as one atomic RENAME TABLE (MySQL, MariaDB).
	 *
	 * Old name => new name pairs where a name is both freed and reused, such
	 * as live => backup then temp => live, are applied left to right by MySQL.
	 *
	 * @param TargetInterface       $target Database.
	 * @param array<string, string> $pairs  Old name => new name. Keys must be unique, so a
	 *                                      name freed and reused is listed under its old role.
	 * @throws ImportException When the rename fails.
	 */
	private static function rename( TargetInterface $target, array $pairs ): void {
		if ( array() === $pairs ) {
			return;
		}

		$parts = array();
		foreach ( $pairs as $from => $to ) {
			$parts[] = RowEscaper::identifier( (string) $from ) . ' TO ' . RowEscaper::identifier( $to );
		}

		$target->execute( 'RENAME TABLE ' . implode( ', ', $parts ) );
	}

	/**
	 * Swaps (or rolls back) by recreating and copying tables in one transaction (SQLite).
	 *
	 * @param array           $swap        Swap record, already marked with the outcome to store.
	 * @param TargetInterface $target      Database.
	 * @param string|null     $state_table StateStore table to record the outcome in, or null.
	 * @param bool            $rollback    Whether to undo the swap.
	 * @throws ImportException When a statement fails; the transaction is rolled back.
	 * @phpstan-param Swap $swap
	 */
	private static function copy_swap( array $swap, TargetInterface $target, ?string $state_table, bool $rollback ): void {
		$target->begin();

		try {
			foreach ( $swap['tables'] as $entry ) {
				if ( $rollback ) {
					self::move( $target, $entry['final'], $entry['temp'] );
					if ( null !== $entry['backup'] ) {
						self::move( $target, $entry['backup'], $entry['final'] );
					}
				} else {
					if ( null !== $entry['backup'] ) {
						self::move( $target, $entry['final'], $entry['backup'] );
					}
					self::move( $target, $entry['temp'], $entry['final'] );
				}
			}

			if ( null !== $state_table ) {
				StateStore::write( $target, $state_table, StateStore::SWAP, $swap );
			}
			$target->commit();
		} catch ( ImportException $e ) {
			$target->rollback();
			throw $e;
		}
	}

	/**
	 * Renames a table by recreating it under the new name and copying its rows.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $from   Current name.
	 * @param string          $to     New name.
	 * @throws ImportException When the table cannot be read or written.
	 */
	private static function move( TargetInterface $target, string $from, string $to ): void {
		$rows   = $target->results( 'SHOW CREATE TABLE ' . RowEscaper::identifier( $from ) );
		$create = (string) ( $rows[0]['Create Table'] ?? '' );
		$head   = '/^\s*CREATE\s+TABLE\s+(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)/i';

		if ( 1 !== preg_match( $head, $create ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table name. */
					__( 'Cannot read the structure of %s.', 'zipline' ),
					$from
				)
			);
		}

		$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( $to ) );
		$target->execute( (string) preg_replace( $head, 'CREATE TABLE ' . RowEscaper::identifier( $to ), $create, 1 ) );
		$target->execute( 'INSERT INTO ' . RowEscaper::identifier( $to ) . ' SELECT * FROM ' . RowEscaper::identifier( $from ) );
		$target->execute( 'DROP TABLE ' . RowEscaper::identifier( $from ) );
	}

	/**
	 * Completes a recorded swap whose outcome was not stored before a crash.
	 *
	 * On MySQL the RENAME is atomic; if the staged tables are gone and the
	 * live ones exist, it went through.
	 *
	 * @param array           $swap        Recorded swap.
	 * @param TargetInterface $target      Database.
	 * @param string          $state_table StateStore table.
	 * @return array
	 * @throws ImportException When the database cannot be inspected.
	 * @phpstan-param Swap $swap
	 * @phpstan-return Swap
	 */
	private static function settle( array $swap, TargetInterface $target, string $state_table ): array {
		if ( $swap['swapped'] || array() === $swap['tables'] ) {
			return $swap;
		}

		$existing = array_flip( $target->tables_with_prefix( '' ) );
		$first    = $swap['tables'][0];

		if ( ! isset( $existing[ $first['temp'] ] ) && isset( $existing[ $first['final'] ] ) ) {
			$swap['swapped'] = true;
			StateStore::write( $target, $state_table, StateStore::SWAP, $swap );
			return $swap;
		}

		// The swap never happened: run it now.
		if ( $target->engine()->is_sqlite() ) {
			$swap['swapped'] = true;
			self::copy_swap( $swap, $target, $state_table, false );
		} else {
			self::rename( $target, self::rename_pairs( $swap['tables'], false ) );
			$swap['swapped'] = true;
			StateStore::write( $target, $state_table, StateStore::SWAP, $swap );
		}

		return $swap;
	}
}
