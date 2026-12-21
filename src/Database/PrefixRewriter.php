<?php
/**
 * Renames the table prefix inside WordPress data, not just in table names.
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
 * WordPress stores a few keys that contain the table prefix: the option
 * <prefix>user_roles, and user meta such as <prefix>capabilities and
 * <prefix>user_level. Moving to a site with another prefix without renaming
 * them leaves every user without a role, and the site without its roles.
 *
 * Only these keys are renamed. Option names merely starting with the old
 * prefix are left alone: with the common prefix wp_, core options such as
 * wp_page_for_privacy_policy would otherwise be renamed by mistake. User meta
 * keys starting with the prefix are per-site by WordPress convention.
 *
 * Comparisons are byte-exact (CAST … AS BINARY), since MySQL's default
 * collations compare case-insensitively. Running the rewrite twice changes
 * nothing more.
 */
final class PrefixRewriter {

	/**
	 * Renames prefix-bearing keys in the given (temporary) tables.
	 *
	 * @param TargetInterface $target        Database holding the tables.
	 * @param string|null     $options_table Options table to update, or null to skip.
	 * @param string|null     $usermeta_table User meta table to update, or null to skip.
	 * @param string          $from          Prefix used in the data now.
	 * @param string          $to            Prefix the data must use.
	 * @return array{options: int, usermeta: int} Rows changed in each table.
	 * @throws ImportException When a prefix is invalid or an update fails.
	 */
	public static function rewrite( TargetInterface $target, ?string $options_table, ?string $usermeta_table, string $from, string $to ): array {
		$changed = array(
			'options'  => 0,
			'usermeta' => 0,
		);

		if ( $from === $to ) {
			return $changed;
		}

		foreach ( array( $from, $to ) as $prefix ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) ) {
				throw new ImportException(
					sprintf(
						/* translators: %s: database table prefix. */
						__( 'Invalid table prefix "%s".', 'zipline' ),
						$prefix
					)
				);
			}
		}

		if ( null !== $options_table ) {
			foreach ( self::option_statements( $target, $options_table, $from, $to ) as $sql ) {
				$changed['options'] = $target->execute( $sql );
			}
		}

		if ( null !== $usermeta_table ) {
			$changed['usermeta'] = $target->execute( self::usermeta_statement( $usermeta_table, $from, $to ) );
		}

		return $changed;
	}

	/**
	 * Rewrites the staged options and usermeta tables of an import.
	 *
	 * @param array           $cursor Finished import cursor (Importer).
	 * @param TargetInterface $target Destination database.
	 * @return array{options: int, usermeta: int}
	 * @throws ImportException When an update fails.
	 * @phpstan-param array{source_prefix: string, dest_prefix: string, tables: array<string, array{temp: string, final: string}>} $cursor
	 */
	public static function for_import( array $cursor, TargetInterface $target ): array {
		$from = $cursor['source_prefix'];

		if ( '' === $from ) {
			return array(
				'options'  => 0,
				'usermeta' => 0,
			);
		}

		return self::rewrite(
			$target,
			$cursor['tables'][ $from . 'options' ]['temp'] ?? null,
			$cursor['tables'][ $from . 'usermeta' ]['temp'] ?? null,
			$from,
			$cursor['dest_prefix']
		);
	}

	/**
	 * Statements renaming <from>user_roles to <to>user_roles.
	 *
	 * Any stale <to>user_roles row in the source data (left by an earlier
	 * migration, unused there) is removed first, so the unique key on
	 * option_name cannot block the rename.
	 *
	 * @param TargetInterface $target Database, to check the option exists.
	 * @param string          $table  Options table.
	 * @param string          $from   Old prefix.
	 * @param string          $to     New prefix.
	 * @return list<string>
	 * @throws ImportException When the check fails.
	 */
	private static function option_statements( TargetInterface $target, string $table, string $from, string $to ): array {
		$quoted = RowEscaper::identifier( $table );
		$old    = self::binary_equals( '`option_name`', $from . 'user_roles' );
		$new    = self::binary_equals( '`option_name`', $to . 'user_roles' );

		if ( '0' === $target->value( "SELECT COUNT(*) FROM {$quoted} WHERE {$old}" ) ) {
			return array();
		}

		return array(
			"DELETE FROM {$quoted} WHERE {$new}",
			"UPDATE {$quoted} SET `option_name` = " . RowEscaper::value( $to . 'user_roles' ) . " WHERE {$old}",
		);
	}

	/**
	 * Statement renaming user meta keys from <from>… to <to>….
	 *
	 * When the new prefix starts with the old one (wp_ to wp_site_), keys that
	 * already carry the new prefix are left alone, so a second run is harmless.
	 *
	 * @param string $table User meta table.
	 * @param string $from  Old prefix.
	 * @param string $to    New prefix.
	 */
	public static function usermeta_statement( string $table, string $from, string $to ): string {
		$where = self::starts_with( '`meta_key`', $from );

		if ( str_starts_with( $to, $from ) ) {
			$where .= ' AND NOT (' . self::starts_with( '`meta_key`', $to ) . ')';
		}

		return sprintf(
			'UPDATE %s SET `meta_key` = CONCAT(%s, SUBSTRING(`meta_key`, %d)) WHERE %s',
			RowEscaper::identifier( $table ),
			RowEscaper::value( $to ),
			strlen( $from ) + 1,
			$where
		);
	}

	/**
	 * Byte-exact "column starts with prefix" condition.
	 *
	 * @param string $column Quoted column.
	 * @param string $prefix Prefix.
	 */
	private static function starts_with( string $column, string $prefix ): string {
		return sprintf( 'CAST(LEFT(%s, %d) AS BINARY) = %s', $column, strlen( $prefix ), RowEscaper::value( $prefix ) );
	}

	/**
	 * Byte-exact equality condition.
	 *
	 * @param string $column Quoted column.
	 * @param string $value  Value.
	 */
	private static function binary_equals( string $column, string $value ): string {
		return sprintf( 'CAST(%s AS BINARY) = %s', $column, RowEscaper::value( $value ) );
	}
}
