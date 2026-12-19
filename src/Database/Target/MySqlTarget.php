<?php
/**
 * Import target for MySQL and MariaDB.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database\Target;

use Zipline\Database\ImportException;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the dump natively on MySQL or MariaDB, in a session tuned for it.
 */
final class MySqlTarget extends WpdbTarget {

	/**
	 * SQL modes that would reject or change valid dump data.
	 *
	 * Strict and zero-date modes refuse rows like '0000-00-00 00:00:00', which
	 * SQLite sources and older WordPress tables contain. ANSI_QUOTES and
	 * NO_BACKSLASH_ESCAPES change how the dump's literals are read.
	 */
	private const INCOMPATIBLE_MODES = array(
		'STRICT_TRANS_TABLES',
		'STRICT_ALL_TABLES',
		'TRADITIONAL',
		'NO_ZERO_DATE',
		'NO_ZERO_IN_DATE',
		'ERROR_FOR_DIVISION_BY_ZERO',
		'ANSI',
		'ANSI_QUOTES',
		'NO_BACKSLASH_ESCAPES',
		'PAD_CHAR_TO_FULL_LENGTH',
	);

	/**
	 * Fallback when max_allowed_packet cannot be read: MySQL 5.7's default.
	 */
	private const DEFAULT_PACKET_BYTES = 4194304;

	/**
	 * Largest statement the server accepts, read in open().
	 *
	 * @var int
	 */
	private int $max_packet = self::DEFAULT_PACKET_BYTES;

	/**
	 * Sets sql_mode, turns off foreign key checks and uses utf8mb4.
	 *
	 * @param string $table_prefix Prefix of the tables the import writes to.
	 * @throws ImportException When the session cannot be prepared.
	 */
	public function open( string $table_prefix ): void {
		global $wpdb;

		parent::open( $table_prefix );

		$mode = self::compatible_sql_mode( (string) $this->value( 'SELECT @@SESSION.sql_mode' ) );

		$this->execute( "SET SESSION sql_mode = '" . $mode . "'" );
		$this->execute( 'SET SESSION foreign_key_checks = 0' );

		if ( $wpdb->has_cap( 'utf8mb4' ) ) {
			$this->execute( 'SET NAMES utf8mb4' );
		}

		$packet           = (int) $this->value( 'SELECT @@max_allowed_packet' );
		$this->max_packet = $packet > 0 ? $packet : self::DEFAULT_PACKET_BYTES;
	}

	/**
	 * Largest statement the server accepts (max_allowed_packet), less some headroom.
	 */
	public function max_statement_bytes(): int {
		return max( 1024, $this->max_packet - 1024 );
	}

	/**
	 * The session's sql_mode without the modes that break imports, plus
	 * NO_AUTO_VALUE_ON_ZERO so rows whose ID is 0 keep it.
	 *
	 * @param string $current Current comma-separated sql_mode.
	 */
	public static function compatible_sql_mode( string $current ): string {
		$modes = array_filter(
			array_map( 'trim', explode( ',', strtoupper( $current ) ) ),
			static fn( string $mode ): bool => '' !== $mode && ! in_array( $mode, self::INCOMPATIBLE_MODES, true ) && 1 === preg_match( '/^[A-Z_]+$/', $mode )
		);

		$modes[] = 'NO_AUTO_VALUE_ON_ZERO';

		return implode( ',', array_values( array_unique( $modes ) ) );
	}
}
