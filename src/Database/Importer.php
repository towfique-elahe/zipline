<?php
/**
 * Loads a Zipline SQL dump into temporary tables on the destination.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

use Zipline\Database\Target\TargetInterface;
use Zipline\Support\Limits;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

/**
 * Resumable, crash-safe import into a temporary table prefix.
 *
 * Every table is created as zlt_<random>_<name>, so the live site keeps
 * working until TableSwapper (task M1.7) swaps the finished tables in. Table
 * structures are normalized for the destination engine first.
 *
 * Only two kinds of statement are executed: CREATE TABLE, and INSERT INTO a
 * table created earlier in the same dump. Anything else (SET, LOCK, DROP,
 * GRANT…) is counted and skipped, so an uploaded archive can never touch
 * tables outside the temporary prefix.
 *
 * INSERTs run in transactions, committed at the deadline, at the end of the
 * dump, or before the next CREATE TABLE (DDL would commit implicitly on
 * MySQL). Progress (the full cursor) is stored in a StateStore table inside the
 * same transaction, so after a crash, even one between COMMIT and the caller
 * saving the cursor, the next step resumes from exactly what was committed,
 * without duplicating rows.
 *
 * @phpstan-type TableMap array<string, array{temp: string, final: string}>
 * @phpstan-type Cursor array{
 *     path: string,
 *     size: int,
 *     offset: int,
 *     temp_prefix: string,
 *     source_prefix: string,
 *     dest_prefix: string,
 *     tables: TableMap,
 *     rows: array<string, int>,
 *     statements: int,
 *     skipped: int,
 *     warnings: list<string>,
 *     done: bool
 * }
 */
final class Importer {

	/**
	 * Temporary prefixes look like zlt_ab12cd_.
	 */
	public const TEMP_PREFIX_PATTERN = '/^zlt_[a-z0-9]{6}_$/';

	private const MAX_IDENTIFIER_LENGTH = 64;

	private const MAX_SKIP_WARNINGS = 5;

	/**
	 * Reads the dump header and prepares the state table.
	 *
	 * @param string          $path    Absolute path of the SQL dump.
	 * @param TargetInterface $target  Destination database.
	 * @param array           $options dest_prefix: the destination's table prefix (required);
	 *                                 source_prefix: the dump's prefix (default: from its header);
	 *                                 temp_prefix: zlt_xxxxxx_ (default: random).
	 * @return array
	 * @throws ImportException When the dump or options are unusable, or the state table cannot be created.
	 * @phpstan-param array{dest_prefix: string, source_prefix?: string, temp_prefix?: string} $options
	 * @phpstan-return Cursor
	 */
	public static function start( string $path, TargetInterface $target, array $options ): array {
		$size = is_readable( $path ) ? filesize( $path ) : false;

		if ( false === $size ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: file path of the SQL dump. */
					__( 'Cannot read the SQL dump %s.', 'zipline' ),
					$path
				)
			);
		}

		$header      = self::read_header( $path );
		$temp_prefix = $options['temp_prefix'] ?? self::new_temp_prefix();

		if ( 1 !== preg_match( self::TEMP_PREFIX_PATTERN, $temp_prefix ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table prefix. */
					__( 'Invalid temporary prefix %s.', 'zipline' ),
					$temp_prefix
				)
			);
		}

		$cursor = array(
			'path'          => $path,
			'size'          => $size,
			'offset'        => 0,
			'temp_prefix'   => $temp_prefix,
			'source_prefix' => $options['source_prefix'] ?? ( $header['Table prefix'] ?? '' ),
			'dest_prefix'   => $options['dest_prefix'],
			'tables'        => array(),
			'rows'          => array(),
			'statements'    => 0,
			'skipped'       => 0,
			'warnings'      => array(),
			'done'          => false,
		);

		$target->open( $temp_prefix );
		StateStore::create( $target, self::state_table( $temp_prefix ) );
		StateStore::write( $target, self::state_table( $temp_prefix ), StateStore::IMPORT, $cursor );

		return $cursor;
	}

	/**
	 * Continues the import until it finishes or the deadline passes.
	 *
	 * On failure the transaction is rolled back and an ImportException is
	 * thrown; calling step() again with the same cursor retries safely.
	 *
	 * @param array           $cursor   Cursor from start() or a previous step().
	 * @param TargetInterface $target   Destination database.
	 * @param float           $deadline microtime(true) value after which no new statement starts.
	 * @return array
	 * @throws ImportException When a statement fails or the dump is malformed.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	public static function step( array $cursor, TargetInterface $target, float $deadline ): array {
		if ( $cursor['done'] ) {
			return $cursor;
		}

		$target->open( $cursor['temp_prefix'] );
		$cursor = self::recover( $cursor, $target );

		if ( $cursor['done'] ) {
			return $cursor;
		}

		$in_transaction = false;

		try {
			$reader = new SqlStatementReader( $cursor['path'], $cursor['offset'] );

			while ( true ) {
				$sql = $reader->next();

				if ( null === $sql ) {
					$cursor['offset'] = $reader->offset();
					$cursor['done']   = true;
					break;
				}

				if ( 1 === preg_match( '/^CREATE\s+TABLE\b/i', $sql ) ) {
					if ( $in_transaction ) {
						// Commit the batch (with its progress) first: DDL would commit it implicitly on MySQL.
						self::save( $cursor, $target );
						$target->commit();
						$in_transaction = false;
					}

					$cursor           = self::create_table( $sql, $cursor, $target );
					$cursor['offset'] = $reader->offset();
					self::save( $cursor, $target );
				} elseif ( 1 === preg_match( '/^INSERT\s+INTO\b/i', $sql ) ) {
					if ( ! $in_transaction ) {
						$target->begin();
						$in_transaction = true;
					}

					$cursor           = self::insert( $sql, $cursor, $target );
					$cursor['offset'] = $reader->offset();
				} else {
					$cursor           = self::skip( $sql, $cursor );
					$cursor['offset'] = $reader->offset();
				}

				if ( ! Limits::within( $deadline ) ) {
					break;
				}
			}

			self::save( $cursor, $target );

			if ( $in_transaction ) {
				$target->commit();
			}
		} catch ( ImportException $e ) {
			if ( $in_transaction ) {
				$target->rollback();
			}

			throw $e;
		} catch ( \Throwable $e ) {
			if ( $in_transaction ) {
				$target->rollback();
			}

			throw new ImportException( $e->getMessage(), 0, $e );
		}

		return $cursor;
	}

	/**
	 * Drops every table this import created, including its state table.
	 *
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination database.
	 * @throws ImportException When a table cannot be dropped.
	 * @phpstan-param Cursor $cursor
	 */
	public static function discard( array $cursor, TargetInterface $target ): void {
		self::discard_prefix( $cursor['temp_prefix'], $target );
	}

	/**
	 * Drops every table with a temporary prefix: what discard() does when
	 * the cursor was lost, such as after a crash before it was first saved.
	 *
	 * @param string          $temp_prefix Temporary prefix such as zlt_ab12cd_.
	 * @param TargetInterface $target      Destination database.
	 * @return int Tables dropped.
	 * @throws ImportException When the prefix is not a temporary prefix, or a table cannot be dropped.
	 */
	public static function discard_prefix( string $temp_prefix, TargetInterface $target ): int {
		if ( 1 !== preg_match( self::TEMP_PREFIX_PATTERN, $temp_prefix ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table prefix. */
					__( 'Invalid temporary prefix %s.', 'zipline' ),
					$temp_prefix
				)
			);
		}

		$target->open( $temp_prefix );
		$dropped = 0;

		foreach ( $target->tables_with_prefix( $temp_prefix ) as $table ) {
			$target->execute( 'DROP TABLE IF EXISTS ' . RowEscaper::identifier( $table ) );
			++$dropped;
		}

		return $dropped;
	}

	/**
	 * Share of the dump imported, from 0 to 1.
	 *
	 * @param array $cursor Import cursor.
	 * @phpstan-param Cursor $cursor
	 */
	public static function progress( array $cursor ): float {
		if ( $cursor['done'] || $cursor['size'] <= 0 ) {
			return 1.0;
		}

		return min( 0.99, $cursor['offset'] / $cursor['size'] );
	}

	/**
	 * Name of the table holding an import's progress.
	 *
	 * @param string $temp_prefix Temporary prefix.
	 */
	public static function state_table( string $temp_prefix ): string {
		return $temp_prefix . '_zl_state';
	}

	/**
	 * Reads the "-- Name: value" lines at the top of a Zipline dump.
	 *
	 * @param string $path Absolute path of the dump.
	 * @return array<string, string>
	 */
	public static function read_header( string $path ): array {
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return array();
		}

		$header = array();

		for ( $line = fgets( $handle, 4096 ); false !== $line; $line = fgets( $handle, 4096 ) ) {
			if ( ! str_starts_with( $line, '-- ' ) ) {
				break;
			}

			if ( 1 === preg_match( '/^-- ([A-Za-z ]+): (.*)$/', rtrim( $line, "\r\n" ), $matches ) ) {
				$header[ $matches[1] ] = $matches[2];
			}
		}

		fclose( $handle );

		return $header;
	}

	/**
	 * Creates the temporary table for a CREATE TABLE statement.
	 *
	 * @param string          $sql    CREATE TABLE statement.
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination database.
	 * @return array
	 * @throws ImportException When the table cannot be created.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function create_table( string $sql, array $cursor, TargetInterface $target ): array {
		try {
			$normalized = SchemaNormalizer::normalize( $sql, $target->engine() );
		} catch ( \InvalidArgumentException $e ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the reason, an error message. */
					__( 'The dump contains a table definition Zipline cannot read: %s', 'zipline' ),
					$e->getMessage()
				),
				0,
				$e
			);
		}

		$names = self::map_table( $normalized->name, $cursor );
		$temp  = RowEscaper::identifier( $names['temp'] );
		$head  = 'CREATE TABLE ' . RowEscaper::identifier( $normalized->name );

		$target->execute( "DROP TABLE IF EXISTS {$temp}" );
		$target->execute( 'CREATE TABLE ' . $temp . substr( $normalized->sql, strlen( $head ) ) );

		$cursor['tables'][ $normalized->name ] = $names;
		$cursor['rows'][ $normalized->name ]   = 0;
		$cursor['warnings']                    = array_values( array_unique( array_merge( $cursor['warnings'], $normalized->warnings ) ) );
		++$cursor['statements'];

		return $cursor;
	}

	/**
	 * Runs an INSERT against the temporary copy of its table.
	 *
	 * @param string          $sql    INSERT statement.
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination database.
	 * @return array
	 * @throws ImportException When the table is unknown, the statement too large, or the insert fails.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function insert( string $sql, array $cursor, TargetInterface $target ): array {
		if ( 1 !== preg_match( '/^INSERT\s+INTO\s+(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)/i', substr( $sql, 0, 512 ), $matches ) ) {
			throw new ImportException( __( 'The dump contains an INSERT Zipline cannot read.', 'zipline' ) );
		}

		$table = str_starts_with( $matches[1], '`' ) ? str_replace( '``', '`', substr( $matches[1], 1, -1 ) ) : $matches[1];

		if ( ! isset( $cursor['tables'][ $table ] ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table name. */
					__( 'The dump inserts into %s before defining it.', 'zipline' ),
					$table
				)
			);
		}

		if ( ! InsertValues::only_literals( $sql, strlen( $matches[0] ) ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database table name. */
					__( 'The dump has an INSERT into %s that does more than add rows of values. Zipline only runs plain INSERT … VALUES statements, so it stopped.', 'zipline' ),
					$table
				)
			);
		}

		$statement = 'INSERT INTO ' . RowEscaper::identifier( $cursor['tables'][ $table ]['temp'] ) . substr( $sql, strlen( $matches[0] ) );
		$limit     = $target->max_statement_bytes();

		if ( strlen( $statement ) > $limit ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: database table name, 2: size of the statement in megabytes, 3: largest size the server accepts, in megabytes. */
					__( 'A row group for %1$s is %2$.1f MB, more than this database server accepts in one statement (max_allowed_packet, %3$.1f MB). Ask your host to raise max_allowed_packet above %2$.0f MB.', 'zipline' ),
					$table,
					strlen( $statement ) / 1048576,
					$limit / 1048576
				)
			);
		}

		$cursor['rows'][ $table ] += $target->execute( $statement );
		++$cursor['statements'];

		return $cursor;
	}

	/**
	 * Skips a statement Zipline does not run, noting the first few.
	 *
	 * @param string $sql    Statement.
	 * @param array  $cursor Import cursor.
	 * @return array
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function skip( string $sql, array $cursor ): array {
		++$cursor['skipped'];

		if ( $cursor['skipped'] <= self::MAX_SKIP_WARNINGS ) {
			$cursor['warnings'][] = sprintf(
				/* translators: %s: the start of the SQL statement. */
				__( 'Skipped a statement Zipline does not run: %s', 'zipline' ),
				substr( (string) preg_replace( '/\s+/', ' ', $sql ), 0, 60 )
			);
		}

		return $cursor;
	}

	/**
	 * Temporary and final names for a source table.
	 *
	 * With source prefix wp_, the table wp_posts is staged as zlt_ab12cd_posts
	 * and finally named <dest_prefix>posts. A table without the source prefix
	 * keeps its name and is staged as zlt_ab12cd__name.
	 *
	 * @param string $source Source table name.
	 * @param array  $cursor Import cursor.
	 * @return array{temp: string, final: string}
	 * @throws ImportException When a final name would be too long.
	 * @phpstan-param Cursor $cursor
	 */
	private static function map_table( string $source, array $cursor ): array {
		$prefix = $cursor['source_prefix'];

		if ( '' !== $prefix && str_starts_with( $source, $prefix ) && strlen( $source ) > strlen( $prefix ) ) {
			$suffix = substr( $source, strlen( $prefix ) );
			$final  = $cursor['dest_prefix'] . $suffix;
			$temp   = $cursor['temp_prefix'] . $suffix;
		} else {
			$final = $source;
			$temp  = $cursor['temp_prefix'] . '_' . $source;

			// A table outside the source prefix keeps its name. It must not take
			// the place of one of this site's tables (which would get round
			// keeping Zipline's options), or of Zipline's staged or backup tables.
			foreach ( array( $cursor['dest_prefix'], 'zlt_', 'zlb_' ) as $reserved ) {
				if ( '' !== $reserved && str_starts_with( strtolower( $source ), strtolower( $reserved ) ) ) {
					throw new ImportException(
						sprintf(
							/* translators: 1: database table name, 2: the archive's table prefix, such as wp_, 3: a table name prefix, such as wp_ or zlb_. */
							__( 'The archive has a table %1$s outside its table prefix %2$s, and its name starts with %3$s, which belongs to this site’s own tables or to Zipline’s. Zipline stopped: the archive does not match its own manifest.', 'zipline' ),
							$source,
							$prefix,
							$reserved
						)
					);
				}
			}
		}

		if ( strlen( $temp ) > self::MAX_IDENTIFIER_LENGTH || self::state_table( $cursor['temp_prefix'] ) === $temp ) {
			$temp = $cursor['temp_prefix'] . 'h' . substr( md5( $source ), 0, 16 );
		}

		if ( strlen( $final ) > self::MAX_IDENTIFIER_LENGTH ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: database table prefix, such as wp_, 2: database table name. */
					__( 'With the table prefix %1$s, the table %2$s would get a name longer than databases allow (64 characters). Use a shorter table prefix on the destination.', 'zipline' ),
					$cursor['dest_prefix'],
					$source
				)
			);
		}

		return array(
			'temp'  => $temp,
			'final' => $final,
		);
	}

	/**
	 * Picks up the committed state, which is ahead of the cursor if a previous
	 * step committed but its cursor was never saved.
	 *
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination database.
	 * @return array
	 * @throws ImportException When the state table is gone or unreadable.
	 * @phpstan-param Cursor $cursor
	 * @phpstan-return Cursor
	 */
	private static function recover( array $cursor, TargetInterface $target ): array {
		try {
			$state = StateStore::read( $target, self::state_table( $cursor['temp_prefix'] ), StateStore::IMPORT );
		} catch ( ImportException $e ) {
			$state = null;
		}

		if ( null === $state ) {
			throw new ImportException( __( 'The import’s temporary tables are gone. Start the import again.', 'zipline' ) );
		}

		if ( ! isset( $state['offset'] ) || ! is_int( $state['offset'] ) ) {
			throw new ImportException( __( 'The import’s saved progress is unreadable. Start the import again.', 'zipline' ) );
		}

		if ( $state['offset'] < $cursor['offset'] ) {
			return $cursor;
		}

		/**
		 * The committed cursor, as save() stored it.
		 *
		 * @phpstan-var Cursor $state
		 */
		return $state;
	}

	/**
	 * Stores the cursor in the state table, inside the current transaction if one is open.
	 *
	 * @param array           $cursor Import cursor.
	 * @param TargetInterface $target Destination database.
	 * @throws ImportException When the state cannot be written.
	 * @phpstan-param Cursor $cursor
	 */
	private static function save( array $cursor, TargetInterface $target ): void {
		StateStore::write( $target, self::state_table( $cursor['temp_prefix'] ), StateStore::IMPORT, $cursor );
	}

	/**
	 * A fresh temporary prefix such as zlt_ab12cd_.
	 */
	private static function new_temp_prefix(): string {
		return 'zlt_' . substr( bin2hex( random_bytes( 3 ) ), 0, 6 ) . '_';
	}
}
