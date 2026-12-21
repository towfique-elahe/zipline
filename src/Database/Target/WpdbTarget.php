<?php
/**
 * Shared $wpdb plumbing for MySQL and SQLite targets.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database\Target;

use Zipline\Database\Engine;
use Zipline\Database\ImportException;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Runs import statements through $wpdb.
 */
abstract class WpdbTarget implements TargetInterface {

	/**
	 * Prefix of the tables being imported, for the charset filter.
	 *
	 * @var string
	 */
	private string $table_prefix = '';

	/**
	 * Whether the charset filter is registered.
	 *
	 * @var bool
	 */
	private bool $filter_added = false;

	/**
	 * Creates the target.
	 *
	 * @param Engine $engine The destination's engine.
	 */
	public function __construct( protected readonly Engine $engine ) {}

	/**
	 * The destination's engine and version.
	 */
	public function engine(): Engine {
		return $this->engine;
	}

	/**
	 * Lets import statements reach the database byte for byte.
	 *
	 * For any non-ASCII query, $wpdb normally looks up the table's charset and
	 * re-validates the whole statement, rejecting it if a byte does not fit.
	 * On megabyte-sized INSERTs that is slow, and it would refuse legacy rows the
	 * source database happily stored. Reporting "binary" for the import's own
	 * tables makes $wpdb pass those statements through unchanged.
	 *
	 * @param string $table_prefix Prefix of the tables the import writes to.
	 */
	public function open( string $table_prefix ): void {
		$this->table_prefix = $table_prefix;

		if ( ! $this->filter_added && function_exists( 'add_filter' ) ) {
			add_filter( 'pre_get_table_charset', array( $this, 'filter_table_charset' ), 10, 2 );
			$this->filter_added = true;
		}
	}

	/**
	 * Reports "binary" for the import's tables; see open().
	 *
	 * @param mixed  $charset Charset chosen so far, or null.
	 * @param string $table   Table name.
	 * @return mixed
	 */
	public function filter_table_charset( mixed $charset, string $table ): mixed {
		return '' !== $this->table_prefix && str_starts_with( $table, $this->table_prefix ) ? 'binary' : $charset;
	}

	/**
	 * Runs one statement.
	 *
	 * @param string $sql Statement.
	 * @return int Rows affected.
	 * @throws ImportException When the statement fails.
	 */
	public function execute( string $sql ): int {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Statements come from a parsed, whitelisted dump.
		$error    = $wpdb->last_error;

		$wpdb->flush();
		$wpdb->suppress_errors( $suppress );

		if ( false === $result || '' !== $error ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: the start of the SQL statement, 2: database error message. */
					__( 'The database rejected a statement (%1$s): %2$s', 'zipline' ),
					self::summary( $sql ),
					self::clean_error( $error )
				)
			);
		}

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Runs a query that returns one value.
	 *
	 * @param string $sql Query.
	 * @throws ImportException When the query fails.
	 */
	public function value( string $sql ): ?string {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$value    = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built by Zipline from escaped parts.
		$error    = $wpdb->last_error;

		$wpdb->suppress_errors( $suppress );

		if ( '' !== $error ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: the start of the SQL query, 2: database error message. */
					__( 'A query failed (%1$s): %2$s', 'zipline' ),
					self::summary( $sql ),
					self::clean_error( $error )
				)
			);
		}

		return null === $value ? null : (string) $value;
	}

	/**
	 * Runs a query and returns all rows, keyed by column name, values as strings.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 * @throws ImportException When the query fails.
	 */
	public function results( string $sql ): array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built by Zipline from escaped parts.
		$error    = $wpdb->last_error;

		$wpdb->flush();
		$wpdb->suppress_errors( $suppress );

		if ( '' !== $error || ! is_array( $rows ) ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: the start of the SQL query, 2: database error message. */
					__( 'A query failed (%1$s): %2$s', 'zipline' ),
					self::summary( $sql ),
					self::clean_error( $error )
				)
			);
		}

		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array_map( static fn( $value ): ?string => null === $value ? null : (string) $value, (array) $row );
		}

		return $list;
	}

	/**
	 * Starts a transaction.
	 */
	public function begin(): void {
		$this->execute( 'START TRANSACTION' );
	}

	/**
	 * Commits the open transaction.
	 */
	public function commit(): void {
		$this->execute( 'COMMIT' );
	}

	/**
	 * Rolls back the open transaction, ignoring errors.
	 */
	public function rollback(): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control.
		$wpdb->flush();
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Names of the tables that start with a prefix.
	 *
	 * @param string $prefix Table name prefix.
	 * @return list<string>
	 * @throws ImportException When the tables cannot be listed.
	 */
	public function tables_with_prefix( string $prefix ): array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$tables   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live table list.
		$error    = $wpdb->last_error;

		$wpdb->suppress_errors( $suppress );

		if ( '' !== $error ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: database error message. */
					__( 'Listing tables failed: %s', 'zipline' ),
					self::clean_error( $error )
				)
			);
		}

		return array_values( array_map( 'strval', $tables ) );
	}

	/**
	 * A short, plain-text database error.
	 *
	 * MySQL errors are already short. The SQLite driver's are HTML pages with
	 * the query log and a backtrace; this keeps the actual reason, such as
	 * "SQLSTATE[23000]: … UNIQUE constraint failed: wp_posts.ID".
	 *
	 * @param string $error Raw $wpdb->last_error.
	 */
	public static function clean_error( string $error ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $error ), ENT_QUOTES ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Plain text for logs; must also run in unit tests without WordPress.

		if ( '' === $text ) {
			return __( 'unknown error', 'zipline' );
		}

		$backtrace = strpos( $text, ' Backtrace:' );
		if ( false !== $backtrace ) {
			$text = substr( $text, 0, $backtrace );
		}

		$sqlstate = strpos( $text, 'SQLSTATE[' );
		if ( false !== $sqlstate ) {
			$text = substr( $text, $sqlstate );
		} else {
			$log = strrpos( $text, ' were: ' );
			if ( false !== $log ) {
				$text = substr( $text, $log + 7 );
			}
		}

		return strlen( $text ) > 300 ? substr( $text, 0, 300 ) . '…' : $text;
	}

	/**
	 * The start of a statement, for error messages.
	 *
	 * @param string $sql Statement.
	 */
	protected static function summary( string $sql ): string {
		$flat = (string) preg_replace( '/\s+/', ' ', substr( $sql, 0, 120 ) );

		return strlen( $sql ) > 120 ? rtrim( $flat ) . '…' : $flat;
	}
}
