<?php
/**
 * The .zipline archive format: write, read, resume, verify.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Archive\ArchiveException;
use Zipline\Archive\Entry;
use Zipline\Archive\Format;
use Zipline\Archive\Manifest;
use Zipline\Archive\Reader;
use Zipline\Archive\Writer;

/**
 * Writer, Reader, Format and Manifest.
 */
final class ArchiveTest extends TestCase {

	/**
	 * Scratch folder for this test.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Source files by archive path.
	 *
	 * @var array<string, string>
	 */
	private array $files = array();

	/**
	 * Creates source files: text, binary, empty, unicode name, a big file and an image.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zipline-archive-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/src/wp-content/uploads/2026/12', 0755, true );

		$contents = array(
			'wp-content/themes/style.css'           => str_repeat( "body { color: #222; }\n", 400 ),
			'wp-content/uploads/2026/12/random.bin' => random_bytes( 3000 ),
			'wp-content/uploads/empty.txt'          => '',
			'wp-content/uploads/café 🚀.txt'         => 'unicode name',
			'wp-content/uploads/2026/12/big.log'    => str_repeat( 'log line ' . str_repeat( 'x', 40 ) . "\n", 2000 ),
			'wp-content/uploads/2026/12/photo.jpg'  => random_bytes( 2500 ),
		);

		foreach ( $contents as $path => $data ) {
			if ( ! is_dir( dirname( $this->dir . '/src/' . $path ) ) ) {
				mkdir( dirname( $this->dir . '/src/' . $path ), 0755, true );
			}
			file_put_contents( $this->dir . '/src/' . $path, $data );
			touch( $this->dir . '/src/' . $path, 1700000000 );
			$this->files[ $path ] = $data;
		}
	}

	/**
	 * Removes the scratch folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( (string) $item ) : unlink( (string) $item );
		}
		rmdir( $this->dir );
	}

	/**
	 * Every file, the empty folder and the manifest come back exactly.
	 */
	public function test_round_trip(): void {
		$archive = $this->build( 1000 );
		$reader  = new Reader( $archive );

		$this->assertTrue( $reader->is_complete() );
		$this->assertSame( 'Zipline test', $reader->manifest()->get( 'generator' ) );
		$this->assertSame( 'http://localhost:8886', $reader->manifest()->get( 'site.home' ) );
		$this->assertSame( Manifest::FORMAT_VERSION, $reader->manifest()->get( 'format' ) );

		$this->extract_all( $reader, $this->dir . '/out' );

		foreach ( $this->files as $path => $data ) {
			$this->assertSame( $data, file_get_contents( $this->dir . '/out/' . $path ), $path );
			$this->assertSame( 1700000000, filemtime( $this->dir . '/out/' . $path ), "mtime of {$path}" );
		}
		$this->assertDirectoryExists( $this->dir . '/out/wp-content/upgrade' );
		$this->assertSame( "-- dump\nSELECT 1;\n", file_get_contents( $this->dir . '/out/.zipline/database.sql' ) );
	}

	/**
	 * Big files are split into parts; compressible data is deflated, media and random bytes are stored as is.
	 */
	public function test_parts_and_compression(): void {
		$entries = iterator_to_array( ( new Reader( $this->build( 1000 ) ) )->entries(), false );
		$by_path = array();
		foreach ( $entries as $entry ) {
			$by_path[ $entry->path ][] = $entry;
		}

		$big = $by_path['wp-content/uploads/2026/12/big.log'];
		$this->assertCount( (int) ceil( strlen( $this->files['wp-content/uploads/2026/12/big.log'] ) / 1000 ), $big );
		$this->assertSame( array( 0, 1000, 2000 ), array_map( static fn( Entry $e ): int => $e->part_offset, array_slice( $big, 0, 3 ) ) );
		$this->assertTrue( end( $big )->is_last_part() );

		if ( Format::can_compress() ) {
			$this->assertTrue( $by_path['wp-content/themes/style.css'][0]->is_compressed() );
			$this->assertLessThan( 1000, $by_path['wp-content/themes/style.css'][0]->stored_size );
		}
		$this->assertFalse( $by_path['wp-content/uploads/2026/12/random.bin'][0]->is_compressed(), 'Random bytes do not shrink, so they are stored.' );
		$this->assertFalse( $by_path['wp-content/uploads/2026/12/photo.jpg'][0]->is_compressed(), 'JPEGs are never deflated.' );
		$this->assertSame( 0, $by_path['wp-content/uploads/empty.txt'][0]->part_length );
		$this->assertTrue( $by_path['wp-content/upgrade'][0]->is_directory() );
		$this->assertTrue( end( $entries )->is_internal() );
	}

	/**
	 * A writer that crashed mid-entry resumes at its committed offset and produces the same archive.
	 */
	public function test_resumed_writer_matches_uninterrupted(): void {
		$expected = $this->without_timestamps( (string) file_get_contents( $this->build( 700 ) ) );
		$archive  = $this->dir . '/resumed.zipline';
		$writer   = Writer::create( $archive, 700 );
		$queue    = $this->queue();
		$steps    = 0;

		while ( array() !== $queue ) {
			[ $source, $path, $from ] = array_shift( $queue );
			$result                   = null === $source ? null : $writer->add_file( $source, $path, $from );
			if ( null === $source ) {
				$writer->add_directory( $path, 1700000000 );
			} elseif ( ! $result['done'] ) {
				array_unshift( $queue, array( $source, $path, $result['next'] ) );
			}

			++$steps;
			if ( 0 === $steps % 3 ) {
				// Simulate a request dying mid-write, then a new request resuming.
				$offset = $writer->offset();
				$writer->close();
				file_put_contents( $archive, 'ZE' . random_bytes( 40 ), FILE_APPEND );
				$writer = Writer::resume( $archive, $offset, 700 );
			}
		}

		$writer->add_file( $this->dir . '/dump.sql', Format::DATABASE_PATH );
		$writer->finish( $this->manifest() );
		$writer->close();

		$this->assertGreaterThan( 10, $steps );
		$this->assertSame( $expected, $this->without_timestamps( (string) file_get_contents( $archive ) ) );
	}

	/**
	 * A reader can stop after any entry and continue from its end offset.
	 */
	public function test_resumed_reading(): void {
		$archive = $this->build( 1000 );
		$all     = array_map( static fn( Entry $e ): string => $e->path . '@' . $e->part_offset, iterator_to_array( ( new Reader( $archive ) )->entries(), false ) );

		$reader = new Reader( $archive );
		$first  = array();
		$resume = 0;
		foreach ( $reader->entries() as $i => $entry ) {
			$first[] = $entry->path . '@' . $entry->part_offset;
			$resume  = $entry->end_offset();
			if ( 4 === $i ) {
				break;
			}
		}

		$rest = array_map( static fn( Entry $e ): string => $e->path . '@' . $e->part_offset, iterator_to_array( ( new Reader( $archive ) )->entries( $resume ), false ) );

		$this->assertSame( $all, array_merge( $first, $rest ) );
	}

	/**
	 * Damaged data is caught by its checksum, never written silently.
	 */
	public function test_detects_damage(): void {
		$archive = $this->build( 100000 );
		$reader  = new Reader( $archive );
		$target  = null;
		foreach ( $reader->entries() as $entry ) {
			if ( 'wp-content/uploads/2026/12/random.bin' === $entry->path ) {
				$target = $entry;
			}
		}
		$this->assertInstanceOf( Entry::class, $target );

		$bytes                              = (string) file_get_contents( $archive );
		$bytes[ $target->data_offset + 10 ] = chr( ord( $bytes[ $target->data_offset + 10 ] ) ^ 0xff );
		file_put_contents( $archive, $bytes );

		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/does not match its checksum/' );
		( new Reader( $archive ) )->extract( $target, $this->dir . '/out/random.bin' );
	}

	/**
	 * Data that unpacks to more than its entry says (a decompression bomb) is
	 * refused before any of it is written: a small archive cannot fill the disk.
	 */
	public function test_stops_at_declared_size(): void {
		$archive = $this->dir . '/bomb.zipline';
		file_put_contents( $this->dir . '/zeros.txt', str_repeat( "\0", 8 * 1048576 ) );

		$writer = Writer::create( $archive, 64 * 1048576 );
		$writer->add_file( $this->dir . '/zeros.txt', 'wp-content/uploads/zeros.txt' );
		$writer->finish( $this->manifest() );
		$writer->close();

		$reader = new Reader( $archive );
		$entry  = null;
		foreach ( $reader->entries() as $item ) {
			$entry = 'wp-content/uploads/zeros.txt' === $item->path ? $item : $entry;
		}
		$this->assertInstanceOf( Entry::class, $entry );
		$this->assertTrue( $entry->is_compressed() );
		$this->assertLessThan( 100000, $entry->stored_size, 'Zeros compress a thousandfold.' );

		// The same data, claiming to unpack to 1,000 bytes.
		$bomb   = new Entry( $entry->path, $entry->flags, 0, 1000, $entry->stored_size, 1000, $entry->mtime, $entry->mode, $entry->crc32, $entry->data_offset );
		$target = $this->dir . '/out/zeros.txt';

		try {
			$reader->extract( $bomb, $target );
			$this->fail( 'Expected the entry to be refused.' );
		} catch ( ArchiveException $e ) {
			$this->assertStringContainsString( 'does not match its checksum', $e->getMessage() );
		}

		$this->assertSame( 0, (int) filesize( $target ), 'Nothing was written.' );
	}

	/**
	 * A size above PHP_INT_MAX (read back as negative) is refused rather than
	 * sending the reader back over entries it has read: no endless loop.
	 */
	public function test_refuses_impossible_sizes(): void {
		$archive = $this->build( 100000 );
		$bytes   = (string) file_get_contents( $archive );
		$stored  = Reader::first_offset() + strlen( Format::ENTRY_MARKER ) + 1 + 2 + 8 + 8;

		file_put_contents( $archive, substr_replace( $bytes, str_repeat( "\xff", 8 ), $stored, 8 ) );

		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/impossible sizes/' );
		iterator_to_array( ( new Reader( $archive ) )->entries(), false );
	}

	/**
	 * Execute bits travel with a file; other files keep this server's defaults.
	 */
	public function test_execute_bits_travel(): void {
		$tool = $this->dir . '/tool.sh';
		$text = $this->dir . '/notes.txt';
		file_put_contents( $tool, "#!/bin/sh\necho hi\n" );
		file_put_contents( $text, 'notes' );
		chmod( $tool, 0755 );
		chmod( $text, 0644 );

		$archive = $this->dir . '/modes.zipline';
		$writer  = Writer::create( $archive, 1048576 );
		$writer->add_file( $tool, 'wp-content/plugins/p/bin/tool.sh' );
		$writer->add_file( $text, 'wp-content/plugins/p/notes.txt' );
		$writer->finish( $this->manifest() );
		$writer->close();

		$this->extract_all( new Reader( $archive ), $this->dir . '/modes' );

		$this->assertSame( 0111, fileperms( $this->dir . '/modes/wp-content/plugins/p/bin/tool.sh' ) & 0111 );
		$this->assertSame( 0, fileperms( $this->dir . '/modes/wp-content/plugins/p/notes.txt' ) & 0111 );
	}

	/**
	 * An archive cut off before its footer is reported as incomplete.
	 */
	public function test_incomplete_archive(): void {
		$archive = $this->build( 1000 );
		$size    = (int) filesize( $archive );
		$handle  = fopen( $archive, 'r+b' );
		$this->assertIsResource( $handle );
		ftruncate( $handle, $size - 50 );
		fclose( $handle );

		$reader = new Reader( $archive );
		$this->assertFalse( $reader->is_complete() );

		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/incomplete/' );
		$reader->manifest();
	}

	/**
	 * Files that are not archives, or were mangled by text-mode transfer, are refused.
	 */
	public function test_not_an_archive(): void {
		file_put_contents( $this->dir . '/fake.zipline', "ZPLN\x01\n\x1a" . str_repeat( 'x', 100 ) );

		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/not a Zipline archive/' );
		new Reader( $this->dir . '/fake.zipline' );
	}

	/**
	 * Unsafe paths.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unsafe_paths(): array {
		return array(
			'empty'          => array( '' ),
			'absolute'       => array( '/etc/passwd' ),
			'parent'         => array( 'wp-content/../../wp-config.php' ),
			'dot segment'    => array( './wp-config.php' ),
			'backslash'      => array( 'wp-content\\x.php' ),
			'drive letter'   => array( 'C:/Windows/x' ),
			'nul byte'       => array( "a\0b" ),
			'empty segment'  => array( 'wp-content//x.php' ),
			'ends in parent' => array( 'wp-content/..' ),
		);
	}

	/**
	 * Paths that could escape the extraction folder are refused when writing.
	 *
	 * @param string $path Unsafe path.
	 */
	#[DataProvider( 'unsafe_paths' )]
	public function test_refuses_unsafe_paths( string $path ): void {
		$this->expectException( ArchiveException::class );
		Format::validate_path( $path );
	}

	/**
	 * A crafted archive with an unsafe path is refused when reading, too.
	 */
	public function test_refuses_unsafe_paths_when_reading(): void {
		$path   = '../evil.php';
		$entry  = new Entry( $path, 0, 0, 3, 3, 3, 0, 0644, (int) hexdec( hash( 'crc32b', 'bad' ) ) );
		$header = Format::pack_header( $entry );
		file_put_contents( $this->dir . '/evil.zipline', Format::MAGIC . $header . $path . 'bad' );

		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/Unsafe path/' );
		iterator_to_array( ( new Reader( $this->dir . '/evil.zipline' ) )->entries() );
	}

	/**
	 * Manifests from newer formats are refused with a clear message.
	 */
	public function test_newer_manifest_format(): void {
		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessageMatches( '/newer version of Zipline/' );
		Manifest::from_json( '{"format": 99}' );
	}

	/**
	 * Writes a complete archive of the fixture files.
	 *
	 * @param int $part_bytes Part size.
	 */
	private function build( int $part_bytes ): string {
		$archive = $this->dir . '/test-' . $part_bytes . '.zipline';
		$writer  = Writer::create( $archive, $part_bytes );

		foreach ( $this->queue() as [ $source, $path ] ) {
			if ( null === $source ) {
				$writer->add_directory( $path, 1700000000 );
				continue;
			}
			$from = 0;
			do {
				$result = $writer->add_file( $source, $path, $from );
				$from   = $result['next'];
			} while ( ! $result['done'] );
		}

		$writer->add_file( $this->dir . '/dump.sql', Format::DATABASE_PATH );
		$writer->finish( $this->manifest() );
		$writer->close();

		return $archive;
	}

	/**
	 * Work list: [source or null for a directory, archive path, start offset].
	 *
	 * @return list<array{0: string|null, 1: string, 2: int}>
	 */
	private function queue(): array {
		file_put_contents( $this->dir . '/dump.sql', "-- dump\nSELECT 1;\n" );
		touch( $this->dir . '/dump.sql', 1700000000 );

		$queue = array();
		foreach ( array_keys( $this->files ) as $path ) {
			$queue[] = array( $this->dir . '/src/' . $path, $path, 0 );
		}
		$queue[] = array( null, 'wp-content/upgrade/', 0 );

		return $queue;
	}

	/**
	 * The test manifest.
	 */
	private function manifest(): Manifest {
		return new Manifest(
			array(
				'generator' => 'Zipline test',
				'site'      => array( 'home' => 'http://localhost:8886' ),
			)
		);
	}

	/**
	 * Extracts every entry under a folder.
	 *
	 * @param Reader $reader Reader.
	 * @param string $base   Folder.
	 */
	private function extract_all( Reader $reader, string $base ): void {
		foreach ( $reader->entries() as $entry ) {
			$reader->extract( $entry, $base . '/' . $entry->path );
		}
	}

	/**
	 * Archive bytes with the manifest entry's mtime zeroed (it is written at finish time).
	 *
	 * @param string $bytes Archive bytes.
	 */
	private function without_timestamps( string $bytes ): string {
		$footer = Format::unpack_footer( substr( $bytes, -Format::FOOTER_SIZE ) );
		$this->assertNotNull( $footer );

		// mtime sits at header byte 37 (2 marker + 1 flags + 2 path + 4 x 8 sizes).
		return substr_replace( $bytes, str_repeat( "\0", 8 ), $footer + 37, 8 );
	}
}
