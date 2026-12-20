<?php
/**
 * Chunked archive uploads.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Support\Archives;
use Zipline\Support\UploadException;
use Zipline\Support\Uploads;

/**
 * Uploads and Archives::unique_name / all.
 */
final class UploadsTest extends TestCase {

	/**
	 * Storage folder.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Store.
	 *
	 * @var Uploads
	 */
	private Uploads $uploads;

	/**
	 * Creates an empty storage folder.
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/zipline-uploads-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->root . '/uploads', 0755, true );
		mkdir( $this->root . '/archives', 0755, true );
		$this->uploads = new Uploads( $this->root );
	}

	/**
	 * Removes the storage folder.
	 */
	protected function tearDown(): void {
		foreach ( array( 'uploads', 'archives' ) as $folder ) {
			array_map( 'unlink', (array) glob( $this->root . '/' . $folder . '/*' ) );
			rmdir( $this->root . '/' . $folder );
		}
		rmdir( $this->root );
	}

	/**
	 * Chunks in order become an archive with the same bytes.
	 */
	public function test_chunks_become_an_archive(): void {
		$bytes  = random_bytes( 10000 );
		$upload = $this->uploads->create( 'My Site (2).zipline', strlen( $bytes ) );

		$this->assertSame( 0, $upload['offset'] );

		$offset = 0;
		foreach ( str_split( $bytes, 3000 ) as $chunk ) {
			$status = $this->uploads->append( $upload['id'], $offset, $chunk );
			$offset = $status['offset'];
		}

		$this->assertSame( 10000, $status['offset'] );
		$this->assertSame( 'My-Site-2.zipline', $status['archive'] ?? null );
		$this->assertSame( $bytes, file_get_contents( $this->root . '/uploads/My-Site-2.zipline' ) );
		$this->assertSame( array( 'My-Site-2.zipline' ), array_map( 'basename', (array) glob( $this->root . '/uploads/*' ) ), 'No .part or .json left behind.' );
		$this->assertSame( $this->root . '/uploads/My-Site-2.zipline', Archives::find( 'My-Site-2.zipline', $this->root ) );

		$this->expectException( UploadException::class );
		$this->uploads->status( $upload['id'] );
	}

	/**
	 * A repeated or skipped chunk is refused with the server's offset, and the upload carries on.
	 */
	public function test_refuses_chunks_at_the_wrong_offset(): void {
		$upload = $this->uploads->create( 'site.zipline', 6 );
		$this->uploads->append( $upload['id'], 0, 'abc' );

		foreach ( array( 0, 4 ) as $wrong ) {
			try {
				$this->uploads->append( $upload['id'], $wrong, 'def' );
				$this->fail( 'Offset ' . $wrong . ' was accepted.' );
			} catch ( UploadException $e ) {
				$this->assertSame( 'zipline_upload_offset', $e->error_code );
				$this->assertSame( 409, $e->status );
				$this->assertSame( 3, $e->offset );
			}
		}

		try {
			$this->uploads->append( $upload['id'], 3, 'defg' );
			$this->fail( 'A chunk past the end was accepted.' );
		} catch ( UploadException $e ) {
			$this->assertSame( 'zipline_upload_chunk', $e->error_code );
		}

		$this->assertSame( 3, $this->uploads->status( $upload['id'] )['offset'] );
		$this->assertSame( 'site.zipline', $this->uploads->append( $upload['id'], 3, 'def' )['archive'] ?? null );
	}

	/**
	 * Wrong types, sizes and IDs are refused up front.
	 */
	public function test_refuses_bad_uploads(): void {
		$cases = array(
			'zipline_upload_type'      => fn() => $this->uploads->create( 'site.zip', 10 ),
			'zipline_upload_size'      => fn() => $this->uploads->create( 'site.zipline', 0 ),
			'zipline_upload_disk'      => fn() => $this->uploads->create( 'site.zipline', 10, 5 ),
			'zipline_upload_not_found' => fn() => $this->uploads->append( '../../wp-config', 0, 'x' ),
		);

		foreach ( $cases as $code => $call ) {
			try {
				$call();
				$this->fail( $code . ' was not raised.' );
			} catch ( UploadException $e ) {
				$this->assertSame( $code, $e->error_code );
			}
		}
	}

	/**
	 * Names never collide with existing archives, and stay safe.
	 */
	public function test_unique_names(): void {
		touch( $this->root . '/archives/site.zipline' );
		touch( $this->root . '/uploads/site-2.zipline' );

		$this->assertSame( 'site-3.zipline', Archives::unique_name( 'site.zipline', $this->root ) );
		$this->assertSame( 'passwd.zipline', Archives::unique_name( '../../etc/passwd.ZIPLINE', $this->root ) );
		$this->assertSame( 'a.b.zipline', Archives::unique_name( 'a..b.zipline', $this->root ) );
		$this->assertSame( 'upload.zipline', Archives::unique_name( '.zipline', $this->root ) );
		$this->assertSame( 'site-3.zipline', Archives::unique_name( 'C:\\backup\\site.zipline', $this->root ), 'Windows paths keep only the file name.' );
		$this->assertTrue( Archives::is_valid_name( Archives::unique_name( '   ~~ é ~~ .zipline', $this->root ) ) );
	}

	/**
	 * Abandoned uploads are removed after two days; recent ones stay.
	 */
	public function test_prunes_stale_uploads(): void {
		$old   = $this->uploads->create( 'old.zipline', 10 );
		$fresh = $this->uploads->create( 'fresh.zipline', 10 );
		$past  = time() - Uploads::STALE_SECONDS - 60;
		touch( $this->root . '/uploads/' . $old['id'] . '.json', $past );
		touch( $this->root . '/uploads/' . $old['id'] . '.part', $past );

		$this->uploads->prune();

		$this->assertSame( 0, $this->uploads->status( $fresh['id'] )['offset'] );
		$this->expectException( UploadException::class );
		$this->uploads->status( $old['id'] );
	}

	/**
	 * Archives are listed newest first, each name once.
	 */
	public function test_lists_archives(): void {
		file_put_contents( $this->root . '/archives/a.zipline', 'aa' );
		file_put_contents( $this->root . '/uploads/b.zipline', 'b' );
		file_put_contents( $this->root . '/uploads/a.zipline', 'shadowed' );
		file_put_contents( $this->root . '/uploads/note.txt', 'x' );
		touch( $this->root . '/archives/a.zipline', time() - 100 );

		$list = Archives::all( $this->root );

		$this->assertSame( array( 'b.zipline', 'a.zipline' ), array_column( $list, 'name' ) );
		$this->assertSame( array( 'uploads', 'archives' ), array_column( $list, 'folder' ) );
		$this->assertSame( 2, $list[1]['size'] );
	}
}
