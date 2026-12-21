<?php
/**
 * Progress records kept in the destination database itself.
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
 * A small key-value table (zlt_xxxxxx__zl_state) holding the progress of each
 * database stage as JSON.
 *
 * Stages that change data write their progress here inside the same
 * transaction as the change. After a crash, even one between COMMIT and the
 * job saving its cursor, the committed record says exactly how far the work
 * got, so nothing is applied twice. That matters most for search-replace,
 * which is not idempotent when the new URL contains the old one.
 */
final class StateStore {

	public const IMPORT  = 1;
	public const REPLACE = 2;
	public const SWAP    = 3;

	/**
	 * Creates an empty state table, replacing any old one.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $table  State table name.
	 * @throws ImportException When the table cannot be created.
	 */
	public static function create( TargetInterface $target, string $table ): void {
		$quoted = RowEscaper::identifier( $table );

		$target->execute( "DROP TABLE IF EXISTS {$quoted}" );
		$target->execute( "CREATE TABLE {$quoted} (`id` int NOT NULL, `data` longtext NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB" );
	}

	/**
	 * Stores a stage's progress, inside the caller's transaction if one is open.
	 *
	 * @param TargetInterface      $target Database.
	 * @param string               $table  State table name.
	 * @param int                  $stage  One of the stage constants.
	 * @param array<string, mixed> $data   Progress to store.
	 * @throws ImportException When the record cannot be written.
	 */
	public static function write( TargetInterface $target, string $table, int $stage, array $data ): void {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress dependency here; flags are explicit.

		if ( false === $json ) {
			throw new ImportException( __( 'Cannot encode the progress record.', 'zipline' ) );
		}

		$quoted = RowEscaper::identifier( $table );

		$target->execute( "DELETE FROM {$quoted} WHERE `id` = {$stage}" );
		$target->execute( "INSERT INTO {$quoted} (`id`, `data`) VALUES ({$stage}, " . RowEscaper::value( $json ) . ')' );
	}

	/**
	 * Reads a stage's committed progress.
	 *
	 * @param TargetInterface $target Database.
	 * @param string          $table  State table name.
	 * @param int             $stage  One of the stage constants.
	 * @return array<string, mixed>|null Null when the stage has no record yet.
	 * @throws ImportException When the table is missing or the record is unreadable.
	 */
	public static function read( TargetInterface $target, string $table, int $stage ): ?array {
		$data = $target->value( 'SELECT `data` FROM ' . RowEscaper::identifier( $table ) . " WHERE `id` = {$stage}" );

		if ( null === $data ) {
			return null;
		}

		$decoded = json_decode( $data, true );

		if ( ! is_array( $decoded ) ) {
			throw new ImportException( __( 'A saved progress record is unreadable. Start again.', 'zipline' ) );
		}

		return $decoded;
	}
}
