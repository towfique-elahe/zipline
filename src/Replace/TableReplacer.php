<?php
/**
 * Runs search-replace over imported tables, row by row, resumably.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Replace;

use Zipline\Database\ImportException;
use Zipline\Database\Importer;
use Zipline\Database\RowEscaper;
use Zipline\Database\StateStore;
use Zipline\Database\Target\TargetInterface;
use Zipline\Support\Limits;

defined( 'ABSPATH' ) || exit;

/**
 * Applies SerializedReplacer to every text column of the given tables.
 *
 * Rows are read in primary-key order (keyset pagination, like the exporter)
 * and only rows that actually change are written back. Each batch is one
 * transaction that also stores this stage's progress in the StateStore, so a
 * crash never applies a replacement twice. That matters because replacing is
 * not idempotent when the new URL contains the old one
 * (http://example.com becoming http://example.com/site).
 *
 * Tables without a primary key cannot be updated row by row safely and are
 * skipped with a warning; WordPress and WooCommerce tables all have one.
 *
 * @phpstan-type Cursor array{
 *     state_table: string,
 *     table_prefix: string,
 *     tables: list<string>,
 *     pairs: array<string, string>,
 *     skip_columns: array<string, list<string>>,
 *     index: int,
 *     described: bool,
 *     columns: list<string>,
 *     key: list<string>,
 *     key_kinds: list<string>,
 *     last_key: list<string>|null,
 *     batch: int,
 *     rows_scanned: int,
 *     rows_changed: array<string, int>,
 *     skipped_serialized: int,
 *     warnings: list<string>,
 *     done: bool
 * }
 */
final class TableReplacer {

	private const TEXT_TYPES = array( 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json' );

	private const FIRST_BATCH_ROWS = 200;

	private const MAX_BATCH_ROWS = 2000;

	private const BATCH_BYTES = 4194304;

	/**
	 * Prepares a run and stores its starting point.
	 *
	 * @param TargetInterface $target       Database holding the tables.
	 * @param string          $state_table  StateStore table to keep progress in.
	 * @param string          $table_prefix Prefix shared by the tables (for the target session).
	 * @param array           $tables       Tables to process.
	 * @param array           $pairs        Search => replace (ReplacePairs::build()).
	 * @param array           $skip_columns Columns to leave alone, by table (such as posts.guid).
	 * @return array
	 * @throws ImportException When the progress record cannot be written.
	 * @phpstan-param list<string> $tables
	 * @phpstan-param array<string, string> $pairs
	 * @phpstan-param array<string, list<string>> $skip_columns
	 * @phpstan-return Cursor
	 */
	public static function start( TargetInterface $target, string $state_table, string $table_prefix, array $tables, array $pairs, array $skip_columns = array() ): array {
		$cursor = array(
			'state_table'        => $state_table,
			'table_prefix'       => $table_prefix,
			'tables'             => array() === $pairs ? array() : $tables,
			'pairs'              => $pairs,
			'skip_columns'       => $skip_columns,
			'index'              => 0,
			'described'          => false,
			'columns'            => array(),
			'key'                => array(),
			'key_kinds'          => array(),
			'last_key'           => null,
			'batch'              => self::FIRST_BATCH_ROWS,
			'rows_scanned'       => 0,
			'rows_changed'       => array(),
			'skipped_serialized' => 0,
			'warnings'           => array(),
			'done'               => false,
		);

		$target->open( $table_prefix );
		StateStore::write( $target, $state_table, StateStore::REPLACE, $cursor );

		return $cursor;
	}

	/**
	 * Builds a run over every table of a finished import.
	 *
	 * GUIDs are left alone unless asked: WordPress treats them as permanent
	 * identifiers (feed readers rely on them), not as links.
	 *
	 * @param array           $import        Finished Importer cursor.
	 * @param TargetInterface $target        Destination database.
	 * @param array           $pairs         Search => replace.
	 * @param bool            $replace_guids Whether to replace in posts.guid too.
	 * @return array
	 * @throws ImportException When the progress record cannot be written.
	 * @phpstan-param array{temp_prefix: string, source_prefix: string, tables: array<string, array{temp: string, final: string}>} $import
	 * @phpstan-param array<string, string> $pairs
	 * @phpstan-return Cursor
	 */
	public static function for_import( array $import, TargetInterface $target, array $pairs, bool $replace_guids = false ): array {
		$tables = array_values( array_map( static fn( array $names ): string => $names['temp'], $import['tables'] ) );
		$skip   = array();
		$posts  = $import['tables'][ $import['source_prefix'] . 'posts' ]['temp'] ?? null;

		if ( ! $replace_guids && null !== $posts ) {
			$skip[ $posts ] = array( 'guid' );
		}

		return self::start( $target, Importer::state_table( $import['temp_prefix'] ), $import['temp_prefix'], $tables, $pairs, $skip );
	}

	/**
	 * Continues until done or the deadline passes. Always processes at least one batch.
	 *
	 * @param array           $cursor   Cursor from start() or a previous step().
	 * @param TargetInterface $target   Database.
	 * @param float           $deadline microtime(true) value after which no new batch starts.
	 * @param float           $pace     Share of the usual batch size to read (see Job::pace()).
	 * @return array
	 * @throws ImportException When a query fails.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	public static function step( array $cursor, TargetInterface $target, float $deadline, float $pace = 1.0 ): array {
		$target->open( $cursor['table_prefix'] );

		$committed = StateStore::read( $target, $cursor['state_table'], StateStore::REPLACE );
		if ( null !== $committed ) {
			/**
			 * The last committed cursor.
			 *
			 * @phpstan-var Cursor $committed
			 */
			$cursor = $committed;
		}

		$replacer = new SerializedReplacer( $cursor['pairs'] );

		while ( ! $cursor['done'] ) {
			$cursor = self::advance( $cursor, $target, $replacer, $pace );

			if ( ! Limits::within( $deadline ) ) {
				break;
			}
		}

		return $cursor;
	}

	/**
	 * Share of tables finished, from 0 to 1.
	 *
	 * @param array $cursor Cursor.
	 * @phpstan-param Cursor $cursor
	 */
	public static function progress( array $cursor ): float {
		$count = count( $cursor['tables'] );

		return $cursor['done'] || 0 === $count ? 1.0 : min( 0.99, $cursor['index'] / $count );
	}

	/**
	 * Describes the next table or processes one batch of it.
	 *
	 * @param array              $cursor   Cursor.
	 * @param TargetInterface    $target   Database.
	 * @param SerializedReplacer $replacer Replacer.
	 * @param float              $pace     Share of the usual batch size to read.
	 * @return array
	 * @throws ImportException When a query fails.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function advance( array $cursor, TargetInterface $target, SerializedReplacer $replacer, float $pace ): array {
		if ( $cursor['index'] >= count( $cursor['tables'] ) ) {
			$cursor['done'] = true;
			StateStore::write( $target, $cursor['state_table'], StateStore::REPLACE, $cursor );

			return $cursor;
		}

		$table = $cursor['tables'][ $cursor['index'] ];

		if ( ! $cursor['described'] ) {
			$cursor = self::describe( $table, $cursor, $target );

			if ( array() === $cursor['columns'] || array() === $cursor['key'] ) {
				$cursor = self::next_table( $cursor );
			}

			StateStore::write( $target, $cursor['state_table'], StateStore::REPLACE, $cursor );

			return $cursor;
		}

		return self::batch( $table, $cursor, $target, $replacer, $pace );
	}

	/**
	 * Replaces in one batch of rows, in one transaction with the progress record.
	 *
	 * @param string             $table    Table name.
	 * @param array              $cursor   Cursor.
	 * @param TargetInterface    $target   Database.
	 * @param SerializedReplacer $replacer Replacer.
	 * @param float              $pace     Share of the usual batch size to read.
	 * @return array
	 * @throws ImportException When a query fails.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function batch( string $table, array $cursor, TargetInterface $target, SerializedReplacer $replacer, float $pace ): array {
		$key     = $cursor['key'];
		$columns = $cursor['columns'];
		$limit   = max( 1, (int) floor( $cursor['batch'] * min( 1.0, $pace ) ) );
		$select  = array_map( array( RowEscaper::class, 'identifier' ), array_merge( $key, $columns ) );
		$sql     = 'SELECT ' . implode( ', ', $select ) . ' FROM ' . RowEscaper::identifier( $table );

		if ( null !== $cursor['last_key'] ) {
			$sql .= ' WHERE ' . self::after_key( $key, $cursor['key_kinds'], $cursor['last_key'] );
		}

		$sql .= ' ORDER BY ' . implode( ', ', array_map( array( RowEscaper::class, 'identifier' ), $key ) ) . ' LIMIT ' . $limit;
		$rows = $target->results( $sql );

		if ( array() === $rows ) {
			$cursor = self::next_table( $cursor );
			StateStore::write( $target, $cursor['state_table'], StateStore::REPLACE, $cursor );

			return $cursor;
		}

		$before  = $replacer->skipped;
		$bytes   = 0;
		$changed = 0;

		$target->begin();

		try {
			foreach ( $rows as $row ) {
				$sets = array();

				foreach ( $columns as $column ) {
					$value = $row[ $column ] ?? null;

					if ( null === $value ) {
						continue;
					}

					$bytes  += strlen( $value );
					$updated = $replacer->replace( $value );

					if ( $updated !== $value ) {
						$sets[] = RowEscaper::identifier( $column ) . ' = ' . RowEscaper::value( $updated );
					}
				}

				if ( array() !== $sets ) {
					$target->execute( 'UPDATE ' . RowEscaper::identifier( $table ) . ' SET ' . implode( ', ', $sets ) . ' WHERE ' . self::key_equals( $key, $cursor['key_kinds'], $row ) );
					++$changed;
				}
			}

			$count = count( $rows );
			$last  = $rows[ $count - 1 ];

			$cursor['last_key']               = array_map( static fn( string $column ): string => (string) $last[ $column ], $key );
			$cursor['rows_scanned']          += $count;
			$cursor['rows_changed'][ $table ] = ( $cursor['rows_changed'][ $table ] ?? 0 ) + $changed;
			$cursor['skipped_serialized']    += $replacer->skipped - $before;
			$cursor['batch']                  = max( 1, min( self::MAX_BATCH_ROWS, intdiv( self::BATCH_BYTES, max( 1, intdiv( $bytes, $count ) ) ) ) );

			if ( $count < $limit ) {
				$cursor = self::next_table( $cursor );
			}

			StateStore::write( $target, $cursor['state_table'], StateStore::REPLACE, $cursor );
			$target->commit();
		} catch ( ImportException $e ) {
			$target->rollback();
			throw $e;
		}

		return $cursor;
	}

	/**
	 * Finds the text columns to process and the primary key.
	 *
	 * @param string          $table  Table name.
	 * @param array           $cursor Cursor.
	 * @param TargetInterface $target Database.
	 * @return array
	 * @throws ImportException When the table cannot be described.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function describe( string $table, array $cursor, TargetInterface $target ): array {
		$fields = $target->results( 'SHOW COLUMNS FROM ' . RowEscaper::identifier( $table ) );
		$keys   = $target->results( 'SHOW KEYS FROM ' . RowEscaper::identifier( $table ) . " WHERE Key_name = 'PRIMARY'" );
		$skip   = $cursor['skip_columns'][ $table ] ?? array();
		$types  = array();

		$cursor['columns'] = array();
		foreach ( $fields as $field ) {
			$name           = (string) $field['Field'];
			$type           = strtolower( (string) $field['Type'] );
			$types[ $name ] = $type;
			$base           = (string) strtok( $type, '( ' );

			if ( in_array( $base, self::TEXT_TYPES, true ) && ! in_array( $name, $skip, true ) && false === stripos( (string) ( $field['Extra'] ?? '' ), 'GENERATED' ) ) {
				$cursor['columns'][] = $name;
			}
		}

		usort( $keys, static fn( array $a, array $b ): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );

		$cursor['key']       = array_map( static fn( array $part ): string => (string) $part['Column_name'], $keys );
		$cursor['key_kinds'] = array_map( static fn( string $column ): string => RowEscaper::kind_for_type( $types[ $column ] ?? '' ), $cursor['key'] );
		// Key columns stay as they are: a rewritten key could sort after the
		// keyset cursor (and be replaced twice) or clash with another row's.
		$cursor['columns']   = array_values( array_diff( $cursor['columns'], $cursor['key'] ) );
		$cursor['described'] = true;
		$cursor['last_key']  = null;
		$cursor['batch']     = self::FIRST_BATCH_ROWS;

		if ( array() !== $cursor['columns'] && array() === $cursor['key'] ) {
			$cursor['warnings'][] = sprintf(
				/* translators: %s: database table name. */
				__( '%s has no primary key, so URLs in it were not updated.', 'zipline' ),
				$table
			);
		}

		return $cursor;
	}

	/**
	 * Keyset condition for rows after the given key, like the exporter's.
	 *
	 * @param string[] $key      Key columns.
	 * @param string[] $kinds    Key column kinds.
	 * @param string[] $last_key Last key values.
	 * @phpstan-param list<string> $key
	 * @phpstan-param list<string> $kinds
	 * @phpstan-param list<string> $last_key
	 */
	private static function after_key( array $key, array $kinds, array $last_key ): string {
		$branches = array();
		$equal    = array();

		foreach ( $key as $i => $column ) {
			$name       = RowEscaper::identifier( $column );
			$value      = RowEscaper::value( $last_key[ $i ], $kinds[ $i ] );
			$branches[] = '(' . implode( ' AND ', array_merge( $equal, array( "{$name} > {$value}" ) ) ) . ')';
			$equal[]    = "{$name} = {$value}";
		}

		return '(' . implode( ' OR ', $branches ) . ')';
	}

	/**
	 * WHERE clause matching one row by its key.
	 *
	 * @param string[]                   $key   Key columns.
	 * @param string[]                   $kinds Key column kinds.
	 * @param array<string, string|null> $row   Row.
	 * @phpstan-param list<string> $key
	 * @phpstan-param list<string> $kinds
	 */
	private static function key_equals( array $key, array $kinds, array $row ): string {
		$parts = array();

		foreach ( $key as $i => $column ) {
			$parts[] = RowEscaper::identifier( $column ) . ' = ' . RowEscaper::value( (string) $row[ $column ], $kinds[ $i ] );
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * Moves to the next table.
	 *
	 * @param array $cursor Cursor.
	 * @return array
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function next_table( array $cursor ): array {
		++$cursor['index'];
		$cursor['described'] = false;
		$cursor['columns']   = array();
		$cursor['key']       = array();
		$cursor['key_kinds'] = array();
		$cursor['last_key']  = null;

		return $cursor;
	}
}
