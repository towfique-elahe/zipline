<?php
/**
 * File scanning with environment-aware exclusions.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Filesystem\Environment;
use Zipline\Filesystem\Exclusions;
use Zipline\Filesystem\Scanner;

/**
 * Environment, Exclusions and Scanner, on a fake Studio site in a temp folder.
 */
final class ScannerTest extends TestCase {

	/**
	 * Fake site root.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Builds a Studio-like site with things that must and must not travel.
	 */
	protected function setUp(): void {
		$this->root = Environment::normalize( (string) realpath( sys_get_temp_dir() ) ) . '/zipline-scan-' . bin2hex( random_bytes( 4 ) );
		$content    = $this->root . '/wp-content';

		$files = array(
			'wp-config.php'                              => '<?php // secrets',
			'wp-content/index.php'                       => '<?php',
			'wp-content/db.php'                          => "<?php\n/**\n * Plugin Name: SQLite integration (Drop-in)\n */\ndefine( 'SQLITE_DB_DROPIN_VERSION', '1.8.0' );",
			'wp-content/object-cache.php'                => '<?php // Redis',
			'wp-content/debug.log'                       => 'notices',
			'wp-content/backup.zipline'                  => 'old archive',
			'wp-content/database/.ht.sqlite'             => 'sqlite bytes',
			'wp-content/mu-plugins/sqlite-database-integration/load.php' => '<?php',
			'wp-content/mu-plugins/99-studio-loader.php' => '<?php',
			'wp-content/mu-plugins/site-tweaks.php'      => '<?php // the site owner\'s own mu-plugin',
			'wp-content/plugins/akismet/akismet.php'     => '<?php',
			'wp-content/plugins/akismet/.git/HEAD'       => 'ref',
			'wp-content/plugins/zipline/zipline.php'     => '<?php',
			'wp-content/themes/shop/style.css'           => 'body{}',
			'wp-content/themes/shop/node_modules/pkg/index.js' => 'x',
			'wp-content/themes/shop/.DS_Store'           => 'x',
			'wp-content/uploads/2026/12/photo.jpg'       => str_repeat( 'j', 1234 ),
			'wp-content/uploads/café 🚀.jpg'              => 'unicode',
			'wp-content/uploads/only-junk/.DS_Store'     => 'x',
			'wp-content/cache/page.html'                 => 'cached',
			'wp-content/upgrade/tmp.zip'                 => 'x',
			'wp-content/zipline-abcdef123456/jobs/job.json' => '{}',
		);

		foreach ( $files as $path => $data ) {
			$full = $this->root . '/' . $path;
			if ( ! is_dir( dirname( $full ) ) ) {
				mkdir( dirname( $full ), 0755, true );
			}
			file_put_contents( $full, $data );
		}

		mkdir( $content . '/uploads/empty-folder', 0755, true );
		mkdir( $this->root . '/elsewhere', 0755, true );
		file_put_contents( $this->root . '/elsewhere/loop.txt', 'x' );
		symlink( $this->root . '/elsewhere', $content . '/themes/linked' );
	}

	/**
	 * Removes the fake site.
	 */
	protected function tearDown(): void {
		unlink( $this->root . '/wp-content/themes/linked' );
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( (string) $item ) : unlink( (string) $item );
		}
		rmdir( $this->root );
	}

	/**
	 * Studio plumbing, secrets, Zipline itself, caches and clutter stay behind; the site's own files go.
	 */
	public function test_scans_only_what_should_travel(): void {
		$cursor = $this->scan( 60.0 );

		$this->assertSame(
			array(
				'd wp-content/uploads/empty-folder',
				'd wp-content/uploads/only-junk',
				'f wp-content/index.php',
				'f wp-content/mu-plugins/site-tweaks.php',
				'f wp-content/plugins/akismet/akismet.php',
				'f wp-content/themes/shop/style.css',
				'f wp-content/uploads/2026/12/photo.jpg',
				'f wp-content/uploads/café 🚀.jpg',
			),
			$this->listed( $cursor['list'] )
		);
		$this->assertSame( 6, $cursor['files'] );
		$this->assertSame( 2, $cursor['folders'] );
		$this->assertSame( 5 + strlen( "<?php // the site owner's own mu-plugin" ) + 5 + 6 + 1234 + 7, $cursor['bytes'] );
		$this->assertSame( array( 'Skipped wp-content/themes/linked: it is a symbolic link to a folder.' ), $cursor['warnings'] );
	}

	/**
	 * One folder per step, with half-written lines after crashes, gives the same list as one long step.
	 */
	public function test_resumable(): void {
		$expected = (string) file_get_contents( $this->scan( 60.0 )['list'] );
		$cursor   = $this->start();
		$steps    = 0;

		while ( ! $cursor['done'] ) {
			$cursor = Scanner::step( $cursor, 0.0 );
			++$steps;
			file_put_contents( $cursor['list'], '{"t":"f","p":"half', FILE_APPEND );
		}

		$this->assertGreaterThan( 10, $steps );
		$this->assertSame( $expected, substr( (string) file_get_contents( $cursor['list'] ), 0, $cursor['committed'] ) );
	}

	/**
	 * A db.php that is not the SQLite drop-in (HyperDB, Query Monitor) belongs to the site and travels.
	 */
	public function test_other_db_dropins_travel(): void {
		file_put_contents( $this->root . '/wp-content/db.php', '<?php // HyperDB' );

		$this->assertContains( 'f wp-content/db.php', $this->listed( $this->scan( 60.0 )['list'] ) );
	}

	/**
	 * A name an archive cannot hold (a backslash, or bytes that are not
	 * UTF-8) is skipped with a warning that says why, and the rest goes on.
	 */
	public function test_names_an_archive_cannot_hold(): void {
		$odd = array( $this->root . '/wp-content/uploads/a\\b.jpg' );
		file_put_contents( $odd[0], 'x' );

		// Some file systems (APFS) refuse names that are not UTF-8.
		if ( false !== @file_put_contents( $this->root . "/wp-content/uploads/caf\xe9.jpg", 'x' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probing the file system.
			$odd[] = $this->root . "/wp-content/uploads/caf\xe9.jpg";
		}

		$cursor = $this->scan( 60.0 );

		$this->assertContains( 'f wp-content/uploads/2026/12/photo.jpg', $this->listed( $cursor['list'] ) );
		$this->assertContains( 'Skipped wp-content/uploads/a\\b.jpg: its name has a backslash or characters that are not UTF-8, which an archive cannot hold. Rename it to take it along.', $cursor['warnings'] );
		$this->assertCount( count( $odd ) + 1, $cursor['warnings'], 'One warning each, plus the linked theme.' );
		$this->assertNotFalse( json_encode( $cursor['warnings'] ), 'The warnings can be saved.' );

		array_map( 'unlink', $odd );
	}

	/**
	 * Pattern semantics.
	 */
	public function test_exclusion_patterns(): void {
		$rules = new Exclusions( array( 'wp-content/cache/', 'wp-content/debug.log', '**/node_modules/', '*.zipline', '.DS_Store' ), array( 'wp-content/plugins/zipline' ) );

		$this->assertTrue( $rules->excludes( 'wp-content/cache', true ) );
		$this->assertTrue( $rules->excludes( 'wp-content/cache/a/b.html' ) );
		$this->assertFalse( $rules->excludes( 'wp-content/cached-images/a.jpg' ), 'Folder patterns match whole names.' );
		$this->assertTrue( $rules->excludes( 'wp-content/debug.log' ) );
		$this->assertFalse( $rules->excludes( 'wp-content/plugins/x/debug.log' ), 'Paths with a slash are anchored.' );
		$this->assertTrue( $rules->excludes( 'wp-content/themes/t/node_modules', true ) );
		$this->assertTrue( $rules->excludes( 'wp-content/themes/t/node_modules/a/b.js' ) );
		$this->assertFalse( $rules->excludes( 'wp-content/themes/node_modules.txt' ) );
		$this->assertTrue( $rules->excludes( 'wp-content/uploads/old.zipline' ) );
		$this->assertTrue( $rules->excludes( 'wp-content/uploads/.DS_Store' ) );
		$this->assertTrue( $rules->excludes( 'wp-content/plugins/zipline', true ) );
		$this->assertTrue( $rules->excludes( 'wp-content/plugins/zipline/zipline.php' ) );
		$this->assertFalse( $rules->excludes( 'wp-content/plugins/zipline-addon/x.php' ) );
		$this->assertEquals( $rules, Exclusions::from_array( $rules->to_array() ) );
	}

	/**
	 * Absolute environment paths map onto archive paths under the right root.
	 */
	public function test_archive_paths(): void {
		$roots = array(
			array(
				'path' => '/srv/site/content',
				'as'   => 'wp-content',
			),
			array(
				'path' => '/data/media',
				'as'   => 'wp-content/uploads',
			),
		);

		$this->assertSame(
			array( 'wp-content/db.php', 'wp-content/uploads/private' ),
			Scanner::archive_paths( array( '/srv/site/wp-config.php', '/srv/site/content/db.php', '/data/media/private', '/data/mediafiles/x' ), $roots )
		);
	}

	/**
	 * Starts a scan of the fake site with the default exclusions and its environment.
	 *
	 * @return array<string, mixed>
	 */
	private function start(): array {
		$roots     = array(
			array(
				'path' => $this->root . '/wp-content',
				'as'   => 'wp-content',
			),
		);
		$protected = Environment::protected_paths(
			array(
				'abspath'      => $this->root,
				'content_dir'  => $this->root . '/wp-content',
				'plugin_dir'   => $this->root . '/wp-content/plugins/zipline',
				'storage_dir'  => $this->root . '/wp-content/zipline-abcdef123456',
				'database_dir' => $this->root . '/wp-content/database',
			)
		);

		return Scanner::start(
			(string) tempnam( sys_get_temp_dir(), 'zipline-list-' ),
			$roots,
			new Exclusions( Exclusions::DEFAULTS, Scanner::archive_paths( $protected, $roots ) )
		);
	}

	/**
	 * Runs a scan to completion.
	 *
	 * @param float $budget Seconds per step.
	 * @return array<string, mixed>
	 */
	private function scan( float $budget ): array {
		$cursor = $this->start();

		while ( ! $cursor['done'] ) {
			$cursor = Scanner::step( $cursor, microtime( true ) + $budget );
		}

		return $cursor;
	}

	/**
	 * "type path" for each line of a list file, sorted.
	 *
	 * @param string $list_file List file.
	 * @return list<string>
	 */
	private function listed( string $list_file ): array {
		$lines = array();
		foreach ( (array) file( $list_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$entry   = json_decode( (string) $line, true );
			$lines[] = $entry['t'] . ' ' . $entry['p'];
		}
		unlink( $list_file );
		sort( $lines );

		return $lines;
	}
}
