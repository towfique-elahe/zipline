<?php
/**
 * Renaming prefix-bearing option and user meta keys.
 *
 * The SQL is MySQL-dialect (CONCAT, LEFT, CAST AS BINARY), which PDO SQLite
 * cannot run, so these tests pin the statements. Behaviour on a real database
 * is checked against the Studio site and, in task M1.9, MySQL and MariaDB.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Database\ImportException;
use Zipline\Database\PrefixRewriter;
use Zipline\Tests\Support\RecordingTarget;

/**
 * PrefixRewriter.
 */
final class PrefixRewriterTest extends TestCase {

	/**
	 * Renames user_roles (clearing a stale copy first) and usermeta keys.
	 */
	public function test_rewrites_options_and_usermeta(): void {
		$target  = self::target( '1', 7 );
		$changed = PrefixRewriter::rewrite( $target, 'zlt_t_options', 'zlt_t_usermeta', 'wp_', 'wpx_' );

		$this->assertSame(
			array(
				"SELECT COUNT(*) FROM `zlt_t_options` WHERE CAST(`option_name` AS BINARY) = 'wp_user_roles'",
				"DELETE FROM `zlt_t_options` WHERE CAST(`option_name` AS BINARY) = 'wpx_user_roles'",
				"UPDATE `zlt_t_options` SET `option_name` = 'wpx_user_roles' WHERE CAST(`option_name` AS BINARY) = 'wp_user_roles'",
				"UPDATE `zlt_t_usermeta` SET `meta_key` = CONCAT('wpx_', SUBSTRING(`meta_key`, 4)) WHERE CAST(LEFT(`meta_key`, 3) AS BINARY) = 'wp_'",
			),
			$target->log
		);
		$this->assertSame(
			array(
				'options'  => 7,
				'usermeta' => 7,
			),
			$changed
		);
	}

	/**
	 * Without a <from>user_roles option, the options table is left alone.
	 */
	public function test_skips_options_without_roles(): void {
		$target = self::target( '0', 3 );
		PrefixRewriter::rewrite( $target, 'zlt_t_options', null, 'wp_', 'site_' );

		$this->assertSame( array( "SELECT COUNT(*) FROM `zlt_t_options` WHERE CAST(`option_name` AS BINARY) = 'wp_user_roles'" ), $target->log );
	}

	/**
	 * When the new prefix extends the old one, keys already carrying it are excluded, keeping reruns harmless.
	 */
	public function test_overlapping_prefixes(): void {
		$this->assertSame(
			"UPDATE `um` SET `meta_key` = CONCAT('wp_new_', SUBSTRING(`meta_key`, 4)) WHERE CAST(LEFT(`meta_key`, 3) AS BINARY) = 'wp_' AND NOT (CAST(LEFT(`meta_key`, 7) AS BINARY) = 'wp_new_')",
			PrefixRewriter::usermeta_statement( 'um', 'wp_', 'wp_new_' )
		);
		$this->assertSame(
			"UPDATE `um` SET `meta_key` = CONCAT('wp_', SUBSTRING(`meta_key`, 8)) WHERE CAST(LEFT(`meta_key`, 7) AS BINARY) = 'wp_new_'",
			PrefixRewriter::usermeta_statement( 'um', 'wp_new_', 'wp_' )
		);
	}

	/**
	 * Identical prefixes need no work.
	 */
	public function test_same_prefix_is_a_no_op(): void {
		$target = self::target( '1', 1 );

		$this->assertSame(
			array(
				'options'  => 0,
				'usermeta' => 0,
			),
			PrefixRewriter::rewrite( $target, 'o', 'u', 'wp_', 'wp_' )
		);
		$this->assertSame( array(), $target->log );
	}

	/**
	 * Prefixes that are not plain identifiers are refused.
	 */
	public function test_rejects_unsafe_prefix(): void {
		$this->expectException( ImportException::class );
		PrefixRewriter::rewrite( self::target( '1', 1 ), 'o', 'u', 'wp_', "x'; DROP TABLE y; --" );
	}

	/**
	 * The import helper finds the staged options and usermeta tables.
	 */
	public function test_for_import_uses_staged_tables(): void {
		$target = self::target( '0', 2 );
		$cursor = array(
			'source_prefix' => 'wp_',
			'dest_prefix'   => 'abc_',
			'tables'        => array(
				'wp_usermeta' => array(
					'temp'  => 'zlt_aaaaaa_usermeta',
					'final' => 'abc_usermeta',
				),
				'wp_options'  => array(
					'temp'  => 'zlt_aaaaaa_options',
					'final' => 'abc_options',
				),
			),
		);

		PrefixRewriter::for_import( $cursor, $target );

		$this->assertStringContainsString( '`zlt_aaaaaa_options`', $target->log[0] );
		$this->assertStringStartsWith( "UPDATE `zlt_aaaaaa_usermeta` SET `meta_key` = CONCAT('abc_'", $target->log[1] );
	}

	/**
	 * A target that records statements and answers COUNT(*) with a fixed value.
	 *
	 * @param string $count    Value for SELECT COUNT(*).
	 * @param int    $affected Rows affected by every statement.
	 */
	private static function target( string $count, int $affected ): RecordingTarget {
		return new RecordingTarget( $count, $affected );
	}
}
