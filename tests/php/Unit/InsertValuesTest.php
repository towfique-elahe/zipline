<?php
/**
 * The check that a dump's INSERT only adds literal rows.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\InsertValues;
use Zipline\Database\RowEscaper;

/**
 * InsertValues.
 */
final class InsertValuesTest extends TestCase {

	/**
	 * Whatever the exporter writes passes, however odd the data.
	 */
	public function test_exporter_output_passes(): void {
		$rows = array(
			array( '1', "it's \"quoted\" \\ back\\slash\n\r\0\x1a", null, '3.5', "\xff\x00binary" ),
			array( '-2', "') ; DROP TABLE wp_users; -- ", '', '1e10', '' ),
			array( '3', '/*!50000 SELECT 1 */', 'LOAD_FILE(\'/etc/passwd\')', '-0.25', 'x' ),
		);
		$sql  = RowEscaper::insert(
			'wp_test',
			array( 'id', 'text', 'maybe', 'num', 'bytes' ),
			$rows,
			array( RowEscaper::NUMBER, RowEscaper::TEXT, RowEscaper::TEXT, RowEscaper::NUMBER, RowEscaper::BINARY )
		);

		$this->assertTrue( InsertValues::only_literals( $sql, strlen( 'INSERT INTO `wp_test`' ) ) );
	}

	/**
	 * Other dump tools' forms pass too.
	 *
	 * @param string $tail What follows the table name.
	 */
	#[DataProvider( 'literal_tails' )]
	public function test_literal_forms( string $tail ): void {
		$this->assertTrue( InsertValues::only_literals( 'INSERT INTO t' . $tail, 13 ), $tail );
	}

	/**
	 * Literal forms.
	 *
	 * @return array<string, array{string}>
	 */
	public static function literal_tails(): array {
		return array(
			'no column list'        => array( " VALUES (1,'a'),(2,'b');" ),
			'VALUE'                 => array( ' value (1)' ),
			'empty row'             => array( ' () VALUES ()' ),
			'keywords'              => array( ' VALUES (NULL, true, FALSE, DEFAULT)' ),
			'hex and bits'          => array( " VALUES (0x4A, X'4a4B', x'', b'0101')" ),
			'introducer'            => array( " VALUES (_binary'\\0a', _utf8mb4 'b')" ),
			'numbers'               => array( ' VALUES (+1, -2.5, .5, 1., 6.02e23, 1E-3)' ),
			'doubled quotes'        => array( " VALUES ('it''s', \"say \"\"hi\"\"\")" ),
			'spaces and newlines'   => array( " (`a`, b)\n VALUES\n (1 , 2 ) ,\n\t(3,4) ;\n " ),
			'backticks in a column' => array( ' (`we``ird`) VALUES (1)' ),
		);
	}

	/**
	 * Anything that reaches beyond literal rows fails.
	 *
	 * @param string $tail What follows the table name.
	 */
	#[DataProvider( 'reaching_tails' )]
	public function test_reaching_forms( string $tail ): void {
		$this->assertFalse( InsertValues::only_literals( 'INSERT INTO t' . $tail, 13 ), $tail );
	}

	/**
	 * Forms that are not just literal rows.
	 *
	 * @return array<string, array{string}>
	 */
	public static function reaching_tails(): array {
		return array(
			'SELECT'               => array( ' SELECT * FROM wp_users' ),
			'column list SELECT'   => array( ' (a) SELECT a FROM b' ),
			'function'             => array( " VALUES (LOAD_FILE('/etc/passwd'))" ),
			'NOW()'                => array( ' VALUES (NOW())' ),
			'subquery'             => array( ' VALUES ((SELECT 1))' ),
			'expression'           => array( ' VALUES (1+1)' ),
			'identifier'           => array( ' VALUES (user_pass)' ),
			'executable comment'   => array( " VALUES ('a' /*!50000 , (SELECT 1) */)" ),
			'ON DUPLICATE KEY'     => array( ' VALUES (1) ON DUPLICATE KEY UPDATE a = (SELECT 1)' ),
			'second statement'     => array( ' VALUES (1); DELETE FROM wp_users' ),
			'SET form'             => array( ' SET a = 1' ),
			'unclosed string'      => array( " VALUES ('a)" ),
			'escape at the end'    => array( " VALUES ('a\\" ),
			'unclosed row'         => array( ' VALUES (1, 2' ),
			'no rows'              => array( ' VALUES' ),
			'trailing comma'       => array( ' VALUES (1),' ),
			'number then name'     => array( ' VALUES (1e5x)' ),
			'hex then name'        => array( ' VALUES (0x1g)' ),
			'VALUES as a prefix'   => array( ' VALUESX (1)' ),
			'introducer, no quote' => array( ' VALUES (_binary 1)' ),
		);
	}

	/**
	 * A statement of several megabytes is checked quickly.
	 */
	public function test_large_statement_is_fast(): void {
		$rows = array();
		for ( $i = 0; $i < 20000; $i++ ) {
			$rows[] = array( (string) $i, str_repeat( "post content with 'quotes' and \\ slashes ", 20 ), null );
		}
		$sql = RowEscaper::insert( 'wp_posts', array( 'ID', 'post_content', 'x' ), $rows, array( RowEscaper::NUMBER ) );

		$this->assertGreaterThan( 15_000_000, strlen( $sql ) );

		$start = microtime( true );
		$this->assertTrue( InsertValues::only_literals( $sql, strlen( 'INSERT INTO `wp_posts`' ) ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
	}
}
