<?php
/**
 * Test double that records statements instead of running them.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Support;

use Zipline\Database\Engine;
use Zipline\Database\Target\TargetInterface;

/**
 * Records every statement and query; answers queries with one fixed value.
 */
final class RecordingTarget implements TargetInterface {

	/**
	 * Statements and queries received, in order.
	 *
	 * @var list<string>
	 */
	public array $log = array();

	/**
	 * Creates the double.
	 *
	 * @param string|null $answer   Value returned by every value() query.
	 * @param int         $affected Rows affected reported by every execute().
	 * @param Engine|null $engine   Engine to report; MySQL 8.0.36 by default.
	 */
	public function __construct( private ?string $answer = null, private int $affected = 0, private ?Engine $engine = null ) {}

	/**
	 * Engine to report.
	 */
	public function engine(): Engine {
		return $this->engine ?? new Engine( Engine::MYSQL, '8.0.36' );
	}

	/**
	 * Nothing to prepare.
	 *
	 * @param string $table_prefix Prefix.
	 */
	public function open( string $table_prefix ): void {
		unset( $table_prefix );
	}

	/**
	 * Records a statement.
	 *
	 * @param string $sql Statement.
	 */
	public function execute( string $sql ): int {
		$this->log[] = $sql;
		return $this->affected;
	}

	/**
	 * Records a query.
	 *
	 * @param string $sql Query.
	 */
	public function value( string $sql ): ?string {
		$this->log[] = $sql;
		return $this->answer;
	}

	/**
	 * Records a query; returns no rows.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 */
	public function results( string $sql ): array {
		$this->log[] = $sql;
		return array();
	}

	/**
	 * Records the start of a transaction.
	 */
	public function begin(): void {
		$this->log[] = 'START TRANSACTION';
	}

	/**
	 * Records a commit.
	 */
	public function commit(): void {
		$this->log[] = 'COMMIT';
	}

	/**
	 * Records a rollback.
	 */
	public function rollback(): void {
		$this->log[] = 'ROLLBACK';
	}

	/**
	 * No limit.
	 */
	public function max_statement_bytes(): int {
		return PHP_INT_MAX;
	}

	/**
	 * No tables.
	 *
	 * @param string $prefix Prefix.
	 * @return list<string>
	 */
	public function tables_with_prefix( string $prefix ): array {
		unset( $prefix );
		return array();
	}
}
