<?php
/**
 * Search-replace across tables, resumable and exactly once.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Database\ImportException;
use Zipline\Database\StateStore;
use Zipline\Replace\TableReplacer;
use Zipline\Tests\Support\PdoTarget;

/**
 * TableReplacer, run against PdoTarget (real SQL on SQLite).
 */
final class TableReplacerTest extends TestCase {

	private const STATE = 'zlt_test01__zl_state';

	/**
	 * Pairs whose replacement contains the search, so a double run would show.
	 *
	 * @var array<string, string>
	 */
	private const PAIRS = array( 'http://old.test' => 'http://old.test/site' );

	/**
	 * Database double.
	 *
	 * @var PdoTarget
	 */
	private PdoTarget $target;

	/**
	 * Creates posts, options (with serialized data), a keyless table and a numbers-only table.
	 */
	protected function setUp(): void {
		$this->target = new PdoTarget( new \PDO( 'sqlite::memory:' ) );
		$pdo          = $this->target->pdo;

		$pdo->exec( 'CREATE TABLE zlt_test01_posts (ID INTEGER PRIMARY KEY, post_content longtext, guid varchar(255), post_title text)' );
		$pdo->exec( 'CREATE TABLE zlt_test01_options (option_id INTEGER PRIMARY KEY, option_name varchar(191), option_value longtext)' );
		$pdo->exec( 'CREATE TABLE zlt_test01_term_relationships (object_id bigint, term_taxonomy_id bigint, note varchar(50), PRIMARY KEY (object_id, term_taxonomy_id))' );
		$pdo->exec( 'CREATE TABLE zlt_test01_nokey (url text)' );
		$pdo->exec( 'CREATE TABLE zlt_test01_numbers (id INTEGER PRIMARY KEY, n int)' );
		StateStore::create( $this->target, self::STATE );

		$insert = $pdo->prepare( 'INSERT INTO zlt_test01_posts VALUES (?, ?, ?, ?)' );
		for ( $i = 1; $i <= 450; $i++ ) {
			$insert->execute( array( $i, 0 === $i % 3 ? "<a href='http://old.test/p{$i}'>it's</a>" : 'no links', "http://old.test/?p={$i}", null ) );
		}

		$insert = $pdo->prepare( 'INSERT INTO zlt_test01_options VALUES (?, ?, ?)' );
		$insert->execute( array( 1, 'siteurl', 'http://old.test' ) );
		$insert->execute(
			array(
				2,
				'widget',
				serialize(
					array(
						'text' => 'Visit http://old.test/shop',
						'n'    => 2,
					)
				),
			)
		);
		$insert->execute( array( 3, 'broken', 'a:1:{s:3:"url";s:99:"http://old.test";}' ) );

		$insert = $pdo->prepare( 'INSERT INTO zlt_test01_term_relationships VALUES (?, ?, ?)' );
		foreach ( array( array( 1, 1 ), array( 1, 2 ), array( 2, 1 ) ) as [ $object, $term ] ) {
			$insert->execute( array( $object, $term, 'see http://old.test' ) );
		}

		$pdo->exec( "INSERT INTO zlt_test01_nokey VALUES ('http://old.test')" );
	}

	/**
	 * Every text column is updated once; GUIDs, keyless tables and broken serialized values are left alone.
	 */
	public function test_replaces_everything_once(): void {
		$cursor = $this->run_all( 60.0 );
		$pdo    = $this->target->pdo;

		$this->assertSame( "<a href='http://old.test/site/p3'>it's</a>", $pdo->query( 'SELECT post_content FROM zlt_test01_posts WHERE ID = 3' )->fetchColumn() );
		$this->assertSame( 'no links', $pdo->query( 'SELECT post_content FROM zlt_test01_posts WHERE ID = 4' )->fetchColumn() );
		$this->assertSame( 'http://old.test/?p=3', $pdo->query( 'SELECT guid FROM zlt_test01_posts WHERE ID = 3' )->fetchColumn() );
		$this->assertSame( 'http://old.test/site', $pdo->query( 'SELECT option_value FROM zlt_test01_options WHERE option_id = 1' )->fetchColumn() );
		$this->assertSame(
			array(
				'text' => 'Visit http://old.test/site/shop',
				'n'    => 2,
			),
			unserialize( (string) $pdo->query( 'SELECT option_value FROM zlt_test01_options WHERE option_id = 2' )->fetchColumn(), array( 'allowed_classes' => false ) )
		);
		$this->assertSame( 'a:1:{s:3:"url";s:99:"http://old.test";}', $pdo->query( 'SELECT option_value FROM zlt_test01_options WHERE option_id = 3' )->fetchColumn() );
		$this->assertSame( array( 'see http://old.test/site' ), array_unique( $pdo->query( 'SELECT note FROM zlt_test01_term_relationships' )->fetchAll( \PDO::FETCH_COLUMN ) ) );
		$this->assertSame( 'http://old.test', $pdo->query( 'SELECT url FROM zlt_test01_nokey' )->fetchColumn() );

		$this->assertSame( 150, $cursor['rows_changed']['zlt_test01_posts'] );
		$this->assertSame( 2, $cursor['rows_changed']['zlt_test01_options'] );
		$this->assertSame( 1, $cursor['skipped_serialized'] );
		$this->assertSame( array( 'zlt_test01_nokey has no primary key, so URLs in it were not updated.' ), $cursor['warnings'] );
	}

	/**
	 * Tiny steps, a lost cursor after a commit, and a failed batch still apply each replacement exactly once.
	 */
	public function test_exactly_once_under_interruptions(): void {
		$cursor = $this->start();
		$posts  = 0;

		while ( ! $cursor['done'] ) {
			$on_posts = $cursor['described'] && 'zlt_test01_posts' === $cursor['tables'][ $cursor['index'] ];
			$posts   += $on_posts ? 1 : 0;

			if ( $on_posts && 1 === $posts ) {
				// The first posts batch commits, but the caller never saves the returned cursor.
				TableReplacer::step( $cursor, $this->target, 0.0 );
				continue;
			}

			if ( $on_posts && 2 === $posts ) {
				// The next batch fails part-way and must roll back completely.
				$this->target->fail_once_on = 'UPDATE `zlt_test01_posts`';
				try {
					TableReplacer::step( $cursor, $this->target, 0.0 );
					$this->fail( 'Expected a failure.' );
				} catch ( ImportException $e ) {
					$this->assertSame( 'Simulated failure', $e->getMessage() );
				}
				continue;
			}

			$cursor = TableReplacer::step( $cursor, $this->target, 0.0 );
		}

		$this->assertGreaterThanOrEqual( 3, $posts );

		$contents = $this->target->pdo->query( 'SELECT post_content FROM zlt_test01_posts WHERE ID % 3 = 0' )->fetchAll( \PDO::FETCH_COLUMN );

		$this->assertCount( 150, $contents );
		foreach ( $contents as $content ) {
			$this->assertStringNotContainsString( '/site/site', (string) $content );
			$this->assertStringContainsString( 'http://old.test/site/p', (string) $content );
		}
		$this->assertContains( 'ROLLBACK', $this->target->log );
	}

	/**
	 * Nothing to replace means nothing to do.
	 */
	public function test_empty_pairs(): void {
		$cursor = TableReplacer::start( $this->target, self::STATE, 'zlt_test01_', array( 'zlt_test01_posts' ), array() );
		$cursor = TableReplacer::step( $cursor, $this->target, 0.0 );

		$this->assertTrue( $cursor['done'] );
		$this->assertSame( 1.0, TableReplacer::progress( $cursor ) );
	}

	/**
	 * Builds the run from an import cursor, skipping posts.guid by default.
	 */
	public function test_for_import(): void {
		$import = array(
			'temp_prefix'   => 'zlt_test01_',
			'source_prefix' => 'wp_',
			'tables'        => array(
				'wp_posts'   => array(
					'temp'  => 'zlt_test01_posts',
					'final' => 'wp_posts',
				),
				'wp_options' => array(
					'temp'  => 'zlt_test01_options',
					'final' => 'wp_options',
				),
			),
		);

		$cursor = TableReplacer::for_import( $import, $this->target, self::PAIRS );
		$this->assertSame( array( 'zlt_test01_posts' => array( 'guid' ) ), $cursor['skip_columns'] );
		$this->assertSame( self::STATE, $cursor['state_table'] );

		$cursor = TableReplacer::for_import( $import, $this->target, self::PAIRS, true );
		$this->assertSame( array(), $cursor['skip_columns'] );
	}

	/**
	 * Starts a run over all fixture tables.
	 *
	 * @return array<string, mixed>
	 */
	private function start(): array {
		return TableReplacer::start(
			$this->target,
			self::STATE,
			'zlt_test01_',
			array( 'zlt_test01_numbers', 'zlt_test01_posts', 'zlt_test01_options', 'zlt_test01_term_relationships', 'zlt_test01_nokey' ),
			self::PAIRS,
			array( 'zlt_test01_posts' => array( 'guid' ) )
		);
	}

	/**
	 * Primary key columns are not rewritten, even when they hold the old URL:
	 * a changed key could sort after the cursor and be replaced again, or
	 * clash with another row's key.
	 */
	public function test_keys_are_left_alone(): void {
		$pdo = $this->target->pdo;
		$pdo->exec( 'CREATE TABLE zlt_test01_links (url varchar(191) PRIMARY KEY, note text)' );
		$pdo->exec( "INSERT INTO zlt_test01_links VALUES ('http://old.test/a', 'see http://old.test/a'), ('http://old.test/b', 'b')" );

		$cursor = TableReplacer::start( $this->target, self::STATE, 'zlt_test01_', array( 'zlt_test01_links' ), self::PAIRS );
		while ( ! $cursor['done'] ) {
			$cursor = TableReplacer::step( $cursor, $this->target, microtime( true ) + 60 );
		}

		$this->assertSame(
			array(
				array( 'http://old.test/a', 'see http://old.test/site/a' ),
				array( 'http://old.test/b', 'b' ),
			),
			$pdo->query( 'SELECT url, note FROM zlt_test01_links ORDER BY url' )->fetchAll( \PDO::FETCH_NUM )
		);
	}

	/**
	 * Runs to completion.
	 *
	 * @param float $budget Seconds per step.
	 * @return array<string, mixed>
	 */
	private function run_all( float $budget ): array {
		$cursor = $this->start();

		while ( ! $cursor['done'] ) {
			$cursor = TableReplacer::step( $cursor, $this->target, microtime( true ) + $budget );
		}

		return $cursor;
	}
}
