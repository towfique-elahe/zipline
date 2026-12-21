<?php
/**
 * Exports the site's tables as one portable, MySQL-dialect SQL file.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

use Zipline\Support\Limits;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

/**
 * Resumable database export.
 *
 * Everything goes through $wpdb, so the same code exports MySQL, MariaDB and
 * SQLite sites: on SQLite, WordPress's driver answers SHOW TABLES, SHOW
 * COLUMNS, SHOW KEYS and SHOW CREATE TABLE in MySQL form. The SQLite file
 * itself is never read.
 *
 * The file holds each table's CREATE TABLE exactly as the source reports it
 * (the importer normalizes it for the destination), then its rows as
 * multi-row INSERTs of about 1 MB each.
 *
 * Work happens in time-boxed steps. Rows are read in primary-key order with
 * keyset pagination (WHERE pk > last), so every step costs the same however
 * deep into a table it is. Tables without a primary key fall back to
 * LIMIT/OFFSET. Batch sizes adapt to row size to keep memory flat.
 *
 * The cursor records how many bytes of the file are complete. A step that
 * dies part-way is simply repeated: the next step truncates the file back to
 * that size first.
 *
 * @phpstan-type Column array{name: string, kind: string}
 * @phpstan-type Cursor array{
 *     path: string,
 *     tables: list<string>,
 *     options: array{structure_only: list<string>, where: array<string, string>},
 *     index: int,
 *     stage: string,
 *     columns: list<Column>,
 *     key: list<int>,
 *     last_key: list<string>|null,
 *     offset: int,
 *     batch: int,
 *     bytes: int,
 *     rows: array<string, int>,
 *     done: bool,
 *     warnings: list<string>
 * }
 */
final class Exporter {

	/**
	 * Rows in the first batch of each table, before its row size is known.
	 */
	private const FIRST_BATCH_ROWS = 100;

	private const MAX_BATCH_ROWS = 5000;

	/**
	 * Data read per batch; batch sizes adapt to stay near this.
	 */
	private const BATCH_BYTES = 4194304;

	/**
	 * Largest INSERT written (unless a single row is bigger). Well under the
	 * 4 MB max_allowed_packet default of MySQL 5.7.
	 */
	private const STATEMENT_BYTES = 1048576;

	/**
	 * Prefixes of Zipline's own temporary and backup tables, never exported.
	 */
	private const ZIPLINE_TABLE_PREFIXES = array( 'zlt_', 'zlb_' );

	/**
	 * Zipline's own options (zipline_*) are never exported. Some hold secrets:
	 * this site's connection key, the keys of sites it connects to, and the
	 * download-link secret. zipline_storage names the storage folder, whose
	 * random name is what keeps archives out of reach on servers that ignore
	 * .htaccess (nginx). An archive can be downloaded, shared and kept for
	 * years; none of these may travel in it. An import keeps the
	 * destination's own zipline_* options anyway (see TableSwapper).
	 */
	public const OWN_OPTION_PREFIX = 'zipline_';

	private const STAGE_SCHEMA = 'schema';
	private const STAGE_ROWS   = 'rows';

	/**
	 * Lists the tables to export, writes the file header and returns the first cursor.
	 *
	 * @param string $path    Absolute path of the SQL file to create (overwritten).
	 * @param Engine $engine  The source engine, recorded in the header.
	 * @param array  $options Extra tables to include beyond the site prefix (include), tables to
	 *                        skip (exclude), tables to export without rows (structure_only), and
	 *                        SQL conditions limiting which rows of a table are exported (where),
	 *                        and extra "-- Name: value" header lines (meta), such as the home URL.
	 * @phpstan-param array{include?: list<string>, exclude?: list<string>, structure_only?: list<string>, where?: array<string, string>, meta?: array<string, string>} $options
	 * @return array
	 * @throws ExportException When the tables cannot be listed or the file cannot be written.
	 * @phpstan-return Cursor
	 */
	public static function start( string $path, Engine $engine, array $options = array() ): array {
		global $wpdb;

		[ $tables, $warnings ] = self::discover_tables( $options['include'] ?? array(), $options['exclude'] ?? array() );

		$header = sprintf(
			"-- Zipline database export\n-- Source engine: %s %s%s\n-- Table prefix: %s\n-- Tables: %d\n-- Created: %s\n",
			$engine->name(),
			$engine->version,
			'' !== $engine->driver_version ? " (SQLite driver {$engine->driver_version})" : '',
			$wpdb->base_prefix,
			count( $tables ),
			gmdate( 'c' )
		);

		foreach ( $options['meta'] ?? array() as $name => $value ) {
			// Header lines are "-- Name: value"; keep both parts on one line.
			$name    = trim( (string) preg_replace( '/[^A-Za-z ]+/', '', $name ) );
			$header .= '' !== $name ? '-- ' . $name . ': ' . str_replace( array( "\r", "\n" ), ' ', $value ) . "\n" : '';
		}

		if ( false === file_put_contents( $path, $header ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Starts a dump that is then appended to in chunks.
			throw new ExportException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot write the export file %s.', 'zipline' ),
					$path
				)
			);
		}

		return array(
			'path'     => $path,
			'tables'   => $tables,
			'options'  => array(
				'structure_only' => $options['structure_only'] ?? array(),
				'where'          => self::without_own_options( $options['where'] ?? array(), $wpdb->base_prefix . 'options' ),
			),
			'index'    => 0,
			'stage'    => self::STAGE_SCHEMA,
			'columns'  => array(),
			'key'      => array(),
			'last_key' => null,
			'offset'   => 0,
			'batch'    => self::FIRST_BATCH_ROWS,
			'bytes'    => strlen( $header ),
			'rows'     => array(),
			'done'     => false,
			'warnings' => $warnings,
		);
	}

	/**
	 * Adds the condition that leaves Zipline's own options out of the options table.
	 *
	 * @param array<string, string> $where   Row conditions per table.
	 * @param string                $options Options table name.
	 * @return array<string, string>
	 */
	private static function without_own_options( array $where, string $options ): array {
		// SUBSTRING rather than LIKE: "_" is a LIKE wildcard, and the SQLite driver has no LIKE ... ESCAPE.
		$private = 'SUBSTRING(`option_name`, 1, ' . strlen( self::OWN_OPTION_PREFIX ) . ') <> ' . RowEscaper::value( self::OWN_OPTION_PREFIX );

		$where[ $options ] = isset( $where[ $options ] ) ? '(' . $where[ $options ] . ') AND ' . $private : $private;

		return $where;
	}

	/**
	 * Continues the export until it finishes or the deadline passes.
	 *
	 * Always makes some progress, even if the deadline has already passed.
	 *
	 * @param array $cursor   Cursor from start() or the previous step().
	 * @param float $deadline microtime(true) value at which to stop starting new batches.
	 * @param float $pace     Share of the usual batch size to read (see Job::pace()).
	 * @return array
	 * @throws ExportException When a query fails or the file cannot be written.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	public static function step( array $cursor, float $deadline, float $pace = 1.0 ): array {
		if ( $cursor['done'] ) {
			return $cursor;
		}

		$handle = fopen( $cursor['path'], 'c+b' );

		if ( false === $handle ) {
			throw new ExportException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot open the export file %s.', 'zipline' ),
					$cursor['path']
				)
			);
		}

		try {
			// Drop anything a previous, interrupted step wrote after the last completed batch.
			if ( ! ftruncate( $handle, $cursor['bytes'] ) || 0 !== fseek( $handle, $cursor['bytes'] ) ) {
				throw new ExportException( __( 'Cannot rewind the export file to the last completed batch.', 'zipline' ) );
			}

			do {
				$cursor          = self::advance( $handle, $cursor, $pace );
				$cursor['bytes'] = self::commit( $handle );
			} while ( ! $cursor['done'] && Limits::within( $deadline ) );
		} finally {
			fclose( $handle );
		}

		return $cursor;
	}

	/**
	 * Share of the work done, from 0 to 1, for progress bars.
	 *
	 * @param array $cursor Export cursor.
	 * @phpstan-param Cursor $cursor
	 */
	public static function progress( array $cursor ): float {
		$count = count( $cursor['tables'] );

		if ( $cursor['done'] || 0 === $count ) {
			return 1.0;
		}

		return min( 0.99, $cursor['index'] / $count );
	}

	/**
	 * Does one unit of work: a table's schema, one batch of rows, or the footer.
	 *
	 * @param resource $handle Export file, positioned at its end.
	 * @param array    $cursor Export cursor.
	 * @param float    $pace   Share of the usual batch size to read.
	 * @return array
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function advance( $handle, array $cursor, float $pace ): array {
		if ( $cursor['index'] >= count( $cursor['tables'] ) ) {
			self::write(
				$handle,
				sprintf( "\n-- Zipline export complete: %d tables, %d rows\n", count( $cursor['tables'] ), array_sum( $cursor['rows'] ) )
			);
			$cursor['done'] = true;

			return $cursor;
		}

		$table = $cursor['tables'][ $cursor['index'] ];

		if ( self::STAGE_SCHEMA === $cursor['stage'] ) {
			self::write( $handle, sprintf( "\n-- Table: %s\n%s;\n", $table, self::create_statement( $table ) ) );

			$cursor['rows'][ $table ] = 0;

			if ( in_array( $table, $cursor['options']['structure_only'], true ) ) {
				return self::next_table( $cursor );
			}

			[ $cursor['columns'], $cursor['key'] ] = self::describe( $table );

			$cursor['stage']    = self::STAGE_ROWS;
			$cursor['last_key'] = null;
			$cursor['offset']   = 0;
			$cursor['batch']    = self::FIRST_BATCH_ROWS;

			return $cursor;
		}

		return self::export_batch( $handle, $table, $cursor, $pace );
	}

	/**
	 * Exports one batch of rows of the current table.
	 *
	 * @param resource $handle Export file.
	 * @param string   $table  Table name.
	 * @param array    $cursor Export cursor.
	 * @param float    $pace   Share of the usual batch size to read.
	 * @return array
	 * @throws ExportException When reading the rows fails.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function export_batch( $handle, string $table, array $cursor, float $pace ): array {
		global $wpdb;

		$columns = $cursor['columns'];
		$key     = $cursor['key'];
		$limit   = max( 1, (int) floor( $cursor['batch'] * min( 1.0, $pace ) ) );

		if ( array() === $columns ) {
			return self::next_table( $cursor );
		}

		$names = array_map( static fn( array $column ): string => $column['name'], $columns );
		$kinds = array_map( static fn( array $column ): string => $column['kind'], $columns );
		$where = array();

		if ( isset( $cursor['options']['where'][ $table ] ) ) {
			$where[] = '(' . $cursor['options']['where'][ $table ] . ')';
		}

		if ( array() !== $key && null !== $cursor['last_key'] ) {
			$where[] = self::after_key( $columns, $key, $cursor['last_key'] );
		}

		$sql = sprintf(
			'SELECT %s FROM %s%s',
			implode( ', ', array_map( array( RowEscaper::class, 'identifier' ), $names ) ),
			RowEscaper::identifier( $table ),
			array() !== $where ? ' WHERE ' . implode( ' AND ', $where ) : ''
		);

		if ( array() !== $key ) {
			$sql .= ' ORDER BY ' . implode( ', ', array_map( static fn( int $i ): string => RowEscaper::identifier( $names[ $i ] ), $key ) );
			$sql .= ' LIMIT ' . $limit;
		} else {
			$sql .= ' LIMIT ' . $limit . ' OFFSET ' . $cursor['offset'];
		}

		$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built from escaped identifiers and RowEscaper literals.

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new ExportException(
				sprintf(
					/* translators: 1: database table name, 2: database error message. */
					__( 'Reading rows of %1$s failed: %2$s', 'zipline' ),
					$table,
					$wpdb->last_error
				)
			);
		}

		$wpdb->flush();

		if ( array() === $rows ) {
			return self::next_table( $cursor );
		}

		$bytes = self::write_inserts( $handle, $table, $names, $kinds, $rows );
		$count = count( $rows );
		$last  = $rows[ $count - 1 ];

		$cursor['rows'][ $table ] += $count;
		$cursor['offset']         += $count;
		$cursor['last_key']        = array_map( static fn( int $i ): string => (string) $last[ $i ], $key );
		$cursor['batch']           = max( 1, min( self::MAX_BATCH_ROWS, intdiv( self::BATCH_BYTES, max( 1, intdiv( $bytes, $count ) ) ) ) );

		return $count < $limit ? self::next_table( $cursor ) : $cursor;
	}

	/**
	 * Writes rows as INSERT statements of about STATEMENT_BYTES each.
	 *
	 * @param resource                      $handle Export file.
	 * @param string                        $table  Table name.
	 * @param array                         $names  Column names.
	 * @param array                         $kinds  Column kinds.
	 * @param array<int, array<int, mixed>> $rows   Rows.
	 * @return int Bytes written.
	 * @phpstan-param list<string> $names
	 * @phpstan-param list<string> $kinds
	 */
	private static function write_inserts( $handle, string $table, array $names, array $kinds, array $rows ): int {
		$prefix  = sprintf(
			"INSERT INTO %s (%s) VALUES\n",
			RowEscaper::identifier( $table ),
			implode( ',', array_map( array( RowEscaper::class, 'identifier' ), $names ) )
		);
		$written = 0;
		$values  = array();
		$size    = 0;

		foreach ( $rows as $row ) {
			$tuple = RowEscaper::row( $row, $kinds );

			if ( array() !== $values && $size + strlen( $tuple ) > self::STATEMENT_BYTES ) {
				$written += self::write( $handle, $prefix . implode( ",\n", $values ) . ";\n" );
				$values   = array();
				$size     = 0;
			}

			$values[] = $tuple;
			$size    += strlen( $tuple ) + 2;
		}

		return $written + self::write( $handle, $prefix . implode( ",\n", $values ) . ";\n" );
	}

	/**
	 * Keyset condition selecting rows after the given primary key values.
	 *
	 * For a key (a, b): (a > x) OR (a = x AND b > y). Spelled out rather than as
	 * a row comparison so MySQL, MariaDB and the SQLite driver all use the index.
	 *
	 * @param array $columns  Table columns.
	 * @param array $key      Positions of the primary key columns.
	 * @param array $last_key Key values of the last exported row.
	 * @phpstan-param list<Column> $columns
	 * @phpstan-param list<int> $key
	 * @phpstan-param list<string> $last_key
	 */
	private static function after_key( array $columns, array $key, array $last_key ): string {
		$branches = array();
		$equal    = array();

		foreach ( $key as $position => $column_index ) {
			$column     = $columns[ $column_index ];
			$name       = RowEscaper::identifier( $column['name'] );
			$value      = RowEscaper::value( $last_key[ $position ], $column['kind'] );
			$branches[] = '(' . implode( ' AND ', array_merge( $equal, array( "{$name} > {$value}" ) ) ) . ')';
			$equal[]    = "{$name} = {$value}";
		}

		return '(' . implode( ' OR ', $branches ) . ')';
	}

	/**
	 * Lists base tables with the site's prefix, plus extra includes, minus excludes.
	 *
	 * @param array $included Extra tables to export.
	 * @param array $excluded Tables to leave out.
	 * @return array Tables, and warnings.
	 * @throws ExportException When the tables cannot be listed.
	 * @phpstan-param list<string> $included
	 * @phpstan-param list<string> $excluded
	 * @phpstan-return array{0: list<string>, 1: list<string>}
	 */
	private static function discover_tables( array $included, array $excluded ): array {
		global $wpdb;

		$rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live table list.

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new ExportException(
				sprintf(
					/* translators: %s: database error message. */
					__( 'Listing the database tables failed: %s', 'zipline' ),
					$wpdb->last_error
				)
			);
		}

		$tables   = array();
		$warnings = array();

		foreach ( $rows as $row ) {
			$name = (string) $row[0];
			$type = strtoupper( (string) ( $row[1] ?? 'BASE TABLE' ) );

			$wanted = ( str_starts_with( $name, $wpdb->base_prefix ) || in_array( $name, $included, true ) )
				&& ! in_array( $name, $excluded, true );

			foreach ( self::ZIPLINE_TABLE_PREFIXES as $own ) {
				$wanted = $wanted && ! str_starts_with( $name, $own );
			}

			if ( ! $wanted ) {
				continue;
			}

			if ( 'BASE TABLE' !== $type ) {
				$warnings[] = sprintf(
					/* translators: 1: database table name, 2: its type as the database reports it, such as "view". */
					__( '%1$s is a %2$s, not a table; Zipline 1.0 does not export views.', 'zipline' ),
					$name,
					strtolower( $type )
				);
				continue;
			}

			$tables[] = $name;
		}

		sort( $tables, SORT_STRING );

		return array( $tables, $warnings );
	}

	/**
	 * The source's own CREATE TABLE statement.
	 *
	 * @param string $table Table name.
	 * @throws ExportException When the statement cannot be read.
	 */
	private static function create_statement( string $table ): string {
		global $wpdb;

		$row = $wpdb->get_row( 'SHOW CREATE TABLE ' . RowEscaper::identifier( $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Escaped identifier.

		if ( '' !== $wpdb->last_error || ! is_array( $row ) || ! isset( $row[1] ) ) {
			throw new ExportException(
				sprintf(
					/* translators: 1: database table name, 2: database error message. */
					__( 'Reading the structure of %1$s failed: %2$s', 'zipline' ),
					$table,
					$wpdb->last_error
				)
			);
		}

		return rtrim( (string) $row[1], "; \n" );
	}

	/**
	 * Columns to export (generated columns are skipped) and primary key positions.
	 *
	 * @param string $table Table name.
	 * @return array Columns, and primary key positions.
	 * @throws ExportException When the table cannot be described.
	 * @phpstan-return array{0: list<Column>, 1: list<int>}
	 */
	private static function describe( string $table ): array {
		global $wpdb;

		$fields = $wpdb->get_results( 'SHOW COLUMNS FROM ' . RowEscaper::identifier( $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Escaped identifier.
		$keys   = $wpdb->get_results( 'SHOW KEYS FROM ' . RowEscaper::identifier( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Escaped identifier.

		if ( '' !== $wpdb->last_error || ! is_array( $fields ) || ! is_array( $keys ) ) {
			throw new ExportException(
				sprintf(
					/* translators: 1: database table name, 2: database error message. */
					__( 'Describing %1$s failed: %2$s', 'zipline' ),
					$table,
					$wpdb->last_error
				)
			);
		}

		$columns   = array();
		$positions = array();

		foreach ( $fields as $field ) {
			if ( false !== stripos( (string) ( $field['Extra'] ?? '' ), 'GENERATED' ) ) {
				continue;
			}

			$positions[ (string) $field['Field'] ] = count( $columns );
			$columns[]                             = array(
				'name' => (string) $field['Field'],
				'kind' => RowEscaper::kind_for_type( (string) $field['Type'] ),
			);
		}

		usort( $keys, static fn( array $a, array $b ): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );

		$key = array();
		foreach ( $keys as $part ) {
			if ( ! isset( $positions[ (string) $part['Column_name'] ] ) ) {
				// A key on a generated column cannot drive pagination; fall back to OFFSET.
				return array( $columns, array() );
			}
			$key[] = $positions[ (string) $part['Column_name'] ];
		}

		return array( $columns, $key );
	}

	/**
	 * Moves the cursor to the next table.
	 *
	 * @param array $cursor Export cursor.
	 * @return array
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function next_table( array $cursor ): array {
		++$cursor['index'];
		$cursor['stage']    = self::STAGE_SCHEMA;
		$cursor['columns']  = array();
		$cursor['key']      = array();
		$cursor['last_key'] = null;
		$cursor['offset']   = 0;

		return $cursor;
	}

	/**
	 * Writes all bytes or fails.
	 *
	 * @param resource $handle File.
	 * @param string   $data   Bytes.
	 * @return int Bytes written.
	 * @throws ExportException When the disk is full or the write fails.
	 */
	private static function write( $handle, string $data ): int {
		$length = strlen( $data );

		if ( fwrite( $handle, $data ) !== $length ) {
			throw new ExportException( __( 'Writing the export file failed. The disk may be full.', 'zipline' ) );
		}

		return $length;
	}

	/**
	 * Flushes the file and returns its committed size.
	 *
	 * @param resource $handle File.
	 * @throws ExportException When the position cannot be read.
	 */
	private static function commit( $handle ): int {
		fflush( $handle );
		$position = ftell( $handle );

		if ( false === $position ) {
			throw new ExportException( __( 'Cannot read the export file position.', 'zipline' ) );
		}

		return $position;
	}
}
