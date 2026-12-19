<?php
/**
 * SQL literal escaping for portable dumps.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\RowEscaper;
use Zipline\Tests\Support\SqlLiteral;

/**
 * RowEscaper.
 */
final class RowEscaperTest extends TestCase {

	/**
	 * Values, kinds and the exact SQL they must produce.
	 *
	 * @return array<string, array{mixed, string, string}>
	 */
	public static function literals(): array {
		return array(
			'null'                       => array( null, RowEscaper::TEXT, 'NULL' ),
			'null binary'                => array( null, RowEscaper::BINARY, 'NULL' ),
			'int'                        => array( 42, RowEscaper::TEXT, '42' ),
			'negative int'               => array( -7, RowEscaper::NUMBER, '-7' ),
			'float'                      => array( 0.1, RowEscaper::NUMBER, '0.1' ),
			'bool'                       => array( true, RowEscaper::NUMBER, '1' ),
			'numeric string, number col' => array( '123', RowEscaper::NUMBER, '123' ),
			'decimal string'             => array( '-12.50', RowEscaper::NUMBER, '-12.50' ),
			'exponent string'            => array( '1.5e10', RowEscaper::NUMBER, '1.5e10' ),
			'leading zero stays quoted'  => array( '007', RowEscaper::NUMBER, "'007'" ),
			'junk in number col quoted'  => array( '12; DROP', RowEscaper::NUMBER, "'12; DROP'" ),
			'numeric string, text col'   => array( '123', RowEscaper::TEXT, "'123'" ),
			'empty string'               => array( '', RowEscaper::TEXT, "''" ),
			'single quote'               => array( "it's", RowEscaper::TEXT, "'it\\'s'" ),
			'double quote'               => array( 'say "hi"', RowEscaper::TEXT, "'say \\\"hi\\\"'" ),
			'backslash'                  => array( 'C:\\path', RowEscaper::TEXT, "'C:\\\\path'" ),
			'control characters'         => array( "a\0b\nc\rd\x1ae", RowEscaper::TEXT, "'a\\0b\\nc\\rd\\Ze'" ),
			'tab is left alone'          => array( "a\tb", RowEscaper::TEXT, "'a\tb'" ),
			'utf8mb4'                    => array( 'café 🚀 日本', RowEscaper::TEXT, "'café 🚀 日本'" ),
			'binary as hex'              => array( "\x00\xff'\\", RowEscaper::BINARY, "X'00ff275c'" ),
			'empty binary'               => array( '', RowEscaper::BINARY, "X''" ),
		);
	}

	/**
	 * Each value becomes exactly the expected literal.
	 *
	 * @param mixed  $value    Input value.
	 * @param string $kind     Column kind.
	 * @param string $expected Expected SQL.
	 */
	#[DataProvider( 'literals' )]
	public function test_value( mixed $value, string $kind, string $expected ): void {
		$this->assertSame( $expected, RowEscaper::value( $value, $kind ) );
	}

	/**
	 * Strings MySQL would mangle without correct escaping survive a decode unchanged.
	 */
	public function test_text_round_trips(): void {
		$tricky = array(
			"O'Brien",
			'\\',
			'ends with backslash\\',
			"\\'",
			"''",
			"line1\nline2\r\n",
			"nul\0byte",
			"ctrl-z\x1a",
			'a:2:{s:3:"url";s:22:"https://example.com/\\";}',
			'{"url":"https:\\/\\/example.com"}',
			'--; /* not a comment */ # nor this',
			str_repeat( 'x', 70000 ),
			'emoji 🧭 and 🇧🇩',
		);

		foreach ( $tricky as $value ) {
			$this->assertSame( $value, SqlLiteral::decode( RowEscaper::value( $value ) ) );
		}
	}

	/**
	 * Unsupported values are refused instead of written wrongly.
	 */
	public function test_rejects_non_finite_floats(): void {
		$this->expectException( \InvalidArgumentException::class );
		RowEscaper::value( INF );
	}

	/**
	 * Arrays and objects are not SQL values.
	 */
	public function test_rejects_arrays(): void {
		$this->expectException( \InvalidArgumentException::class );
		RowEscaper::value( array( 1 ) );
	}

	/**
	 * Identifiers are backticked, with backticks doubled.
	 */
	public function test_identifier(): void {
		$this->assertSame( '`wp_posts`', RowEscaper::identifier( 'wp_posts' ) );
		$this->assertSame( '`we``ird`', RowEscaper::identifier( 'we`ird' ) );
	}

	/**
	 * INSERT statements list columns and one row per line.
	 */
	public function test_insert(): void {
		$sql = RowEscaper::insert(
			'wp_options',
			array( 'option_id', 'option_name', 'option_value' ),
			array(
				array( '1', 'siteurl', 'http://localhost:8886' ),
				array( '2', 'blob', null ),
			),
			array( RowEscaper::NUMBER, RowEscaper::TEXT, RowEscaper::TEXT )
		);

		$this->assertSame(
			"INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) VALUES\n(1,'siteurl','http://localhost:8886'),\n(2,'blob',NULL);\n",
			$sql
		);
	}

	/**
	 * An INSERT without rows is a bug in the caller.
	 */
	public function test_insert_needs_rows(): void {
		$this->expectException( \InvalidArgumentException::class );
		RowEscaper::insert( 't', array( 'a' ), array() );
	}

	/**
	 * Column types map to the right value kind.
	 */
	public function test_kind_for_type(): void {
		$this->assertSame( RowEscaper::NUMBER, RowEscaper::kind_for_type( 'bigint(20) unsigned' ) );
		$this->assertSame( RowEscaper::NUMBER, RowEscaper::kind_for_type( 'DECIMAL(10,2)' ) );
		$this->assertSame( RowEscaper::NUMBER, RowEscaper::kind_for_type( 'double' ) );
		$this->assertSame( RowEscaper::BINARY, RowEscaper::kind_for_type( 'varbinary(255)' ) );
		$this->assertSame( RowEscaper::BINARY, RowEscaper::kind_for_type( 'longblob' ) );
		$this->assertSame( RowEscaper::TEXT, RowEscaper::kind_for_type( 'longtext' ) );
		$this->assertSame( RowEscaper::TEXT, RowEscaper::kind_for_type( 'datetime' ) );
		$this->assertSame( RowEscaper::TEXT, RowEscaper::kind_for_type( "enum('yes','no')" ) );
	}
}
