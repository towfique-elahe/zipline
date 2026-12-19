<?php
/**
 * Streaming, resumable SQL statement reading.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Database\RowEscaper;
use Zipline\Database\SqlReaderException;
use Zipline\Database\SqlStatementReader;

/**
 * SqlStatementReader.
 */
final class SqlStatementReaderTest extends TestCase {

	/**
	 * Temporary files created by a test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Removes temporary files.
	 */
	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Splits statements and drops comments.
	 */
	public function test_splits_statements_and_drops_comments(): void {
		$sql = "-- Zipline dump\n"
			. "# another comment\n"
			. "/* block\n comment; with semicolon */\n"
			. "CREATE TABLE `t` (`id` int);\n"
			. "INSERT INTO `t` VALUES (1); -- trailing\n"
			. "SELECT 1 /* inline */ + 2;\n";

		$this->assertSame(
			array( 'CREATE TABLE `t` (`id` int)', 'INSERT INTO `t` VALUES (1)', 'SELECT 1   + 2' ),
			$this->read_all( $sql )
		);
	}

	/**
	 * Semicolons and comment markers inside strings and identifiers are data.
	 */
	public function test_ignores_markers_inside_quotes(): void {
		$sql = "INSERT INTO `we;ird``name` VALUES ('a;b', \"c;d\", '-- x', '/* y */', '# z', 'it''s', 'esc\\';still');\n"
			. 'SELECT 2;';

		$this->assertSame(
			array(
				"INSERT INTO `we;ird``name` VALUES ('a;b', \"c;d\", '-- x', '/* y */', '# z', 'it''s', 'esc\\';still')",
				'SELECT 2',
			),
			$this->read_all( $sql )
		);
	}

	/**
	 * "--" is only a comment when followed by whitespace, as in MySQL.
	 */
	public function test_double_dash_needs_whitespace(): void {
		$this->assertSame( array( 'SELECT 1--1', 'SELECT 3' ), $this->read_all( "SELECT 1--1;\nSELECT 3 --\n;" ) );
	}

	/**
	 * Executable comments are part of the statement.
	 */
	public function test_keeps_executable_comments(): void {
		$this->assertSame(
			array( '/*!40101 SET NAMES utf8mb4 */', '/*!40014 SET FOREIGN_KEY_CHECKS=0 */' ),
			$this->read_all( "/*!40101 SET NAMES utf8mb4 */;\n/*!40014 SET FOREIGN_KEY_CHECKS=0 */;\n" )
		);
	}

	/**
	 * Empty statements are skipped and a final statement needs no semicolon.
	 */
	public function test_empty_statements_and_missing_final_semicolon(): void {
		$this->assertSame( array( 'SELECT 1', 'SELECT 2' ), $this->read_all( ";;\n SELECT 1 ;; ;\nSELECT 2\n-- end" ) );
		$this->assertSame( array(), $this->read_all( "-- nothing here\n\n" ) );
		$this->assertSame( array(), $this->read_all( '' ) );
	}

	/**
	 * A UTF-8 byte order mark at the start is skipped.
	 */
	public function test_skips_byte_order_mark(): void {
		$this->assertSame( array( 'SELECT 1' ), $this->read_all( "\xEF\xBB\xBFSELECT 1;" ) );
	}

	/**
	 * Every chunk size gives the same statements, so chunk boundaries never split a token wrongly.
	 */
	public function test_chunk_size_does_not_change_the_result(): void {
		$sql      = $this->tricky_dump();
		$expected = $this->read_all( $sql );

		$this->assertCount( 6, $expected );

		foreach ( array( 1, 2, 3, 4, 5, 7, 11, 64 ) as $chunk ) {
			$this->assertSame( $expected, $this->read_all( $sql, $chunk ), "Chunk size {$chunk}" );
		}
	}

	/**
	 * Statements written by RowEscaper come back byte for byte.
	 */
	public function test_round_trips_escaper_output(): void {
		$rows   = array(
			array( '1', 'semi;colon -- not /* a */ comment # really', null ),
			array( '2', 'backslash at end\\', "\0\n\r\x1a'\"" ),
			array( '3', '🚀 café', "\xff\x00binary" ),
		);
		$kinds  = array( RowEscaper::NUMBER, RowEscaper::TEXT, RowEscaper::BINARY );
		$insert = RowEscaper::insert( 'wp_t', array( 'id', 'a', 'b' ), $rows, $kinds );
		$sql    = $insert . $insert;

		foreach ( array( 1, 3, 1048576 ) as $chunk ) {
			$this->assertSame( array( rtrim( $insert, ";\n" ), rtrim( $insert, ";\n" ) ), $this->read_all( $sql, $chunk ) );
		}
	}

	/**
	 * Resuming from offset() continues with the next statement.
	 */
	public function test_resumes_from_offset(): void {
		$path   = $this->write( $this->tricky_dump() );
		$reader = new SqlStatementReader( $path, 0, 5 );
		$first  = array( $reader->next(), $reader->next(), $reader->next() );
		$offset = $reader->offset();

		$resumed = new SqlStatementReader( $path, $offset, 5 );
		$rest    = $this->drain( $resumed );

		$this->assertSame( $this->read_all( $this->tricky_dump() ), array_merge( $first, $rest ) );
		$this->assertSame( filesize( $path ), $resumed->offset() );
	}

	/**
	 * A string left open at the end of the file is an error, reported with the last good offset.
	 */
	public function test_unterminated_string_throws(): void {
		$path   = $this->write( "SELECT 1;\nINSERT INTO t VALUES ('oops);\n" );
		$reader = new SqlStatementReader( $path, 0, 4 );
		$reader->next();

		try {
			$reader->next();
			$this->fail( 'Expected an exception.' );
		} catch ( SqlReaderException $e ) {
			$this->assertSame( 9, $e->offset );
		}
	}

	/**
	 * A block comment left open is an error.
	 */
	public function test_unterminated_comment_throws(): void {
		$this->expectException( SqlReaderException::class );
		$this->read_all( "SELECT 1 /* never closed\n" );
	}

	/**
	 * A backslash as the last byte of the file leaves the string open.
	 */
	public function test_trailing_backslash_throws(): void {
		$this->expectException( SqlReaderException::class );
		$this->read_all( "SELECT 'abc\\" );
	}

	/**
	 * Statements above the size limit are refused instead of exhausting memory.
	 */
	public function test_statement_size_limit(): void {
		$path = $this->write( "SELECT '" . str_repeat( 'x', 5000 ) . "';" );

		$this->expectException( SqlReaderException::class );
		( new SqlStatementReader( $path, 0, 512, 1024 ) )->next();
	}

	/**
	 * A missing file is reported clearly.
	 */
	public function test_missing_file_throws(): void {
		$this->expectException( SqlReaderException::class );
		new SqlStatementReader( sys_get_temp_dir() . '/zipline-does-not-exist.sql' );
	}

	/**
	 * A dump exercising every token the reader handles.
	 */
	private function tricky_dump(): string {
		return "-- header\n"
			. "/*!40101 SET NAMES utf8mb4 */;\n"
			. "CREATE TABLE `a``b` (`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`));\n"
			. "INSERT INTO `a``b` VALUES (1,'x;y','it''s','back\\\\slash\\'',\"dq;\\\"\"),(2,'--  ','/**/',NULL);\n"
			. "# comment ; with semicolon\n"
			. "INSERT INTO `t` VALUES ('🚀', X'00ff');\n"
			. "/* block */ UPDATE `t` SET a = 1--1 WHERE b = '#';\n"
			. 'SELECT 1';
	}

	/**
	 * Every statement in a SQL string.
	 *
	 * @param string $sql   SQL text.
	 * @param int    $chunk Chunk size.
	 * @return list<string>
	 */
	private function read_all( string $sql, int $chunk = SqlStatementReader::DEFAULT_CHUNK_BYTES ): array {
		return $this->drain( new SqlStatementReader( $this->write( $sql ), 0, $chunk ) );
	}

	/**
	 * Reads the remaining statements from a reader.
	 *
	 * @param SqlStatementReader $reader Reader.
	 * @return list<string>
	 */
	private function drain( SqlStatementReader $reader ): array {
		$statements = array();

		for ( $statement = $reader->next(); null !== $statement; $statement = $reader->next() ) {
			$statements[] = $statement;
		}

		return $statements;
	}

	/**
	 * Writes SQL to a temporary file.
	 *
	 * @param string $sql SQL text.
	 */
	private function write( string $sql ): string {
		$path = (string) tempnam( sys_get_temp_dir(), 'zipline-sql-' );
		file_put_contents( $path, $sql );
		$this->files[] = $path;

		return $path;
	}
}
