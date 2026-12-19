<?php
/**
 * A database Zipline imports into.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database\Target;

use Zipline\Database\Engine;
use Zipline\Database\ImportException;

defined( 'ABSPATH' ) || exit;

/**
 * The operations the importer needs from a destination database.
 */
interface TargetInterface {

	/**
	 * The destination's engine and version, which decide how schemas are normalized.
	 */
	public function engine(): Engine;

	/**
	 * Prepares the connection for importing. Called at the start of every step,
	 * since each step may run in a new request with a new connection.
	 *
	 * @param string $table_prefix Prefix of the tables the import writes to.
	 * @throws ImportException When the session cannot be prepared.
	 */
	public function open( string $table_prefix ): void;

	/**
	 * Runs one statement.
	 *
	 * @param string $sql Statement without a trailing semicolon.
	 * @return int Rows affected.
	 * @throws ImportException When the statement fails.
	 */
	public function execute( string $sql ): int;

	/**
	 * Runs a query that returns one value.
	 *
	 * @param string $sql Query.
	 * @return string|null The first column of the first row.
	 * @throws ImportException When the query fails.
	 */
	public function value( string $sql ): ?string;

	/**
	 * Runs a query and returns all rows, keyed by column name.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 * @throws ImportException When the query fails.
	 */
	public function results( string $sql ): array;

	/**
	 * Starts a transaction.
	 *
	 * @throws ImportException When the transaction cannot start.
	 */
	public function begin(): void;

	/**
	 * Commits the open transaction.
	 *
	 * @throws ImportException When the commit fails.
	 */
	public function commit(): void;

	/**
	 * Rolls back the open transaction, if any. Never throws.
	 */
	public function rollback(): void;

	/**
	 * Largest statement the server accepts, in bytes.
	 */
	public function max_statement_bytes(): int;

	/**
	 * Names of the tables that start with a prefix.
	 *
	 * @param string $prefix Table name prefix.
	 * @return list<string>
	 * @throws ImportException When the tables cannot be listed.
	 */
	public function tables_with_prefix( string $prefix ): array;
}
