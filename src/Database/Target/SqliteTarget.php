<?php
/**
 * Import target for WordPress on SQLite.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database\Target;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the MySQL-dialect dump through WordPress's MySQL-on-SQLite driver,
 * which translates each statement. Transactions matter here: SQLite syncs to
 * disk on every commit, so batching INSERTs is many times faster.
 */
final class SqliteTarget extends WpdbTarget {

	/**
	 * SQLite has no packet limit; this only guards PHP memory.
	 */
	private const MAX_STATEMENT_BYTES = 268435456;

	/**
	 * Largest statement accepted.
	 */
	public function max_statement_bytes(): int {
		return self::MAX_STATEMENT_BYTES;
	}
}
