<?php
/**
 * Tests for FileSnapshot: keeping and restoring what an import changes.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Filesystem\FileSnapshot;

/**
 * Imports are simulated: before_write(), then writing like Reader::extract().
 */
final class FileSnapshotTest extends TestCase {

	/**
	 * Scratch folder holding the site and the snapshot.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * The site's wp-content.
	 *
	 * @var string
	 */
	private string $site;

	/**
	 * Creates a small site.
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/zipline-snapshot-' . bin2hex( random_bytes( 4 ) );
		$this->site = $this->root . '/wp-content';

		mkdir( $this->site . '/uploads/2024', 0755, true );
		mkdir( $this->site . '/themes/old', 0755, true );
		file_put_contents( $this->site . '/uploads/2024/photo.jpg', 'original photo' );
		file_put_contents( $this->site . '/themes/old/style.css', 'original style' );
		file_put_contents( $this->site . '/untouched.txt', 'not in the archive' );
		symlink( $this->site . '/untouched.txt', $this->site . '/link.txt' );
	}

	/**
	 * Removes the scratch folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
		}
		rmdir( $this->root );
	}

	/**
	 * Replaced files come back, added files and folders go, links stay links,
	 * and files the import never touched are left alone.
	 */
	public function test_restores_the_site_exactly(): void {
		$before   = $this->tree();
		$snapshot = $this->snapshot();
		$snapshot->open( 0 );

		$this->assertSame( array( FileSnapshot::REPLACED, 14 ), $this->import( $snapshot, 'uploads/2024/photo.jpg', 'imported photo' ) );
		$this->assertSame( array( FileSnapshot::ADDED, 0 ), $this->import( $snapshot, 'uploads/2025/12/new.jpg', 'new photo' ) );
		$this->assertSame( array( '', 0 ), $snapshot->before_write( $this->site . '/plugins/shop', 'wp-content/plugins/shop', true ) );
		mkdir( $this->site . '/plugins/shop', 0755, true );
		$this->import( $snapshot, 'plugins/shop/shop.php', '<?php // shop' );
		$this->assertSame( FileSnapshot::REPLACED, $this->import( $snapshot, 'link.txt', 'now a file' )[0] );

		$this->assertSame( 'imported photo', file_get_contents( $this->site . '/uploads/2024/photo.jpg' ) );
		$this->assertNotSame( $before, $this->tree() );

		$cursor = $snapshot->restore( FileSnapshot::start(), INF );

		$this->assertTrue( $cursor['done'] );
		$this->assertSame( 2, $cursor['restored'] );
		$this->assertSame( 2, $cursor['removed'] );
		$this->assertSame( $before, $this->tree() );
		$this->assertTrue( is_link( $this->site . '/link.txt' ), 'The link came back as a link.' );
		$this->assertDirectoryDoesNotExist( $this->site . '/uploads/2025' );
		$this->assertDirectoryDoesNotExist( $this->site . '/plugins' );
		$this->assertDirectoryExists( $this->site . '/uploads/2024', 'Folders that were there stay.' );
	}

	/**
	 * A slice that dies after writing files leaves them in place without
	 * saved progress. The retry must not mistake them for originals, nor
	 * overwrite the copies already kept.
	 */
	public function test_retry_after_a_crash_keeps_the_real_originals(): void {
		$before   = $this->tree();
		$snapshot = $this->snapshot();
		$snapshot->open( 0 );
		$this->import( $snapshot, 'uploads/2024/photo.jpg', 'imported photo, half wri' );
		$this->import( $snapshot, 'uploads/added.txt', 'added, half wri' );
		unset( $snapshot ); // The request dies; nothing of this slice was saved (committed journal size: 0).

		$retry = $this->snapshot();
		$retry->open( 0 );

		$this->assertSame( array( '', 0 ), $this->import( $retry, 'uploads/2024/photo.jpg', 'imported photo, whole' ) );
		$this->assertSame( array( '', 0 ), $this->import( $retry, 'uploads/added.txt', 'added, whole' ) );

		$retry->restore( FileSnapshot::start(), INF );

		$this->assertSame( $before, $this->tree() );
	}

	/**
	 * A move that the journal announced but never happened (the request died
	 * in between) is skipped on restore: the original never left.
	 */
	public function test_journal_written_before_the_move(): void {
		$snapshot = $this->snapshot();
		$snapshot->open( 0 );
		$snapshot->before_write( $this->site . '/themes/old/style.css', 'wp-content/themes/old/style.css', false );

		// Put the original back by hand, as if the move had not happened.
		rename( $this->root . '/backup/files/wp-content/themes/old/style.css', $this->site . '/themes/old/style.css' );
		file_put_contents( $this->root . '/backup/journal.jsonl', '{"t":"f","a":"' . $this->site . '/torn', FILE_APPEND );

		$cursor = $snapshot->restore( FileSnapshot::start(), INF );

		$this->assertSame( 0, $cursor['restored'] );
		$this->assertSame( 'original style', file_get_contents( $this->site . '/themes/old/style.css' ) );
	}

	/**
	 * Restoring in tiny slices gives the same result as one long run, and
	 * running it again changes nothing.
	 */
	public function test_restores_in_slices(): void {
		$before   = $this->tree();
		$snapshot = $this->snapshot();
		$snapshot->open( 0 );

		for ( $i = 0; $i < 12; $i++ ) {
			$this->import( $snapshot, "uploads/bulk/{$i}/f.txt", "new {$i}" );
		}
		$this->import( $snapshot, 'uploads/2024/photo.jpg', 'imported photo' );

		$cursor = FileSnapshot::start();
		$calls  = 0;
		do {
			$cursor = $snapshot->restore( $cursor, 0.0 );
			++$calls;
		} while ( ! $cursor['done'] );

		$this->assertGreaterThan( 12, $calls );
		$this->assertSame( $before, $this->tree() );

		$again = $snapshot->restore( FileSnapshot::start(), INF );
		$this->assertSame( 0, $again['restored'] );
		$this->assertSame( $before, $this->tree() );
	}

	/**
	 * The summary records what the snapshot holds; delete() removes it all.
	 */
	public function test_summary_and_delete(): void {
		$snapshot = $this->snapshot();

		$this->assertFalse( $snapshot->exists() );
		$this->assertNull( $snapshot->summary() );

		$snapshot->open( 0 );
		$this->import( $snapshot, 'uploads/2024/photo.jpg', 'imported photo' );
		$snapshot->write_summary( 1, 0, 14 );

		$this->assertTrue( $snapshot->exists() );
		$this->assertGreaterThan( 0, $snapshot->size() );
		$this->assertSame(
			array(
				'replaced' => 1,
				'added'    => 0,
				'bytes'    => 14,
			),
			$snapshot->summary()
		);

		$snapshot->delete();
		$this->assertDirectoryDoesNotExist( $this->root . '/backup' );
	}

	/**
	 * The snapshot under test.
	 */
	private function snapshot(): FileSnapshot {
		return new FileSnapshot( $this->root . '/backup' );
	}

	/**
	 * Imports one file the way ExtractFiles does.
	 *
	 * @param FileSnapshot $snapshot Snapshot.
	 * @param string       $path     Path inside wp-content.
	 * @param string       $contents New contents.
	 * @return array{0: string, 1: int}
	 */
	private function import( FileSnapshot $snapshot, string $path, string $contents ): array {
		$target = $this->site . '/' . $path;
		$result = $snapshot->before_write( $target, 'wp-content/' . $path, false );

		if ( ! is_dir( dirname( $target ) ) ) {
			mkdir( dirname( $target ), 0755, true );
		}
		file_put_contents( $target, $contents );

		return $result;
	}

	/**
	 * Every path in the site with its type and contents (link targets for links).
	 *
	 * @return array<string, string>
	 */
	private function tree(): array {
		clearstatcache();
		$tree  = array();
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->site, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );

		foreach ( $items as $item ) {
			if ( ! $item instanceof \SplFileInfo ) {
				continue;
			}

			$path          = substr( $item->getPathname(), strlen( $this->site ) );
			$tree[ $path ] = match ( true ) {
				$item->isLink() => 'link:' . readlink( $item->getPathname() ),
				$item->isDir()  => 'dir',
				default         => 'file:' . file_get_contents( $item->getPathname() ),
			};
		}

		ksort( $tree );

		return $tree;
	}
}
