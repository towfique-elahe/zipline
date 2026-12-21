<?php
/**
 * Atomic swap of imported tables, with backup and rollback.
 *
 * Runs every scenario twice: once down the MySQL path (one RENAME TABLE) and
 * once down the SQLite path (recreate-and-copy in a transaction).
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Database\Engine;
use Zipline\Database\ImportException;
use Zipline\Database\StateStore;
use Zipline\Database\TableSwapper;
use Zipline\Tests\Support\PdoTarget;

/**
 * TableSwapper.
 */
final class TableSwapperTest extends TestCase {

	private const STATE  = 'zlt_test01__zl_state';
	private const BACKUP = 'zlb_test99_';
	private const PLUGIN = 'zipline/zipline.php';

	/**
	 * Database double.
	 *
	 * @var PdoTarget
	 */
	private PdoTarget $target;

	/**
	 * Engines to run each scenario on.
	 *
	 * @return array<string, array{string}>
	 */
	public static function engines(): array {
		return array(
			'MySQL path'  => array( Engine::MYSQL ),
			'SQLite path' => array( Engine::SQLITE ),
		);
	}

	/**
	 * The imported tables become live, the replaced ones are backed up, and others are untouched.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_swap( string $engine ): void {
		$this->build( $engine );
		$swap = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );

		$this->assertTrue( $swap['swapped'] );
		$this->assertSame( 'imported post', $this->value( 'SELECT title FROM wp_posts' ) );
		$this->assertSame( 'live post', $this->value( 'SELECT title FROM zlb_test99_wp_posts' ) );
		$this->assertSame( 'new rows', $this->value( 'SELECT note FROM wp_newtable' ) );
		$this->assertSame( 'untouched', $this->value( 'SELECT note FROM wp_extra' ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( 'zlt_test01_p' ) );

		// Zipline's own options come from the live site, and Zipline stays active.
		$this->assertSame( 'zipline-livefolder', $this->option( 'zipline_storage' ) );
		$this->assertNull( $this->option( 'zipline_source_only' ) );
		$this->assertSame( 'https://new.test', $this->option( 'siteurl' ) );
		$this->assertSame( array( 'woocommerce/woocommerce.php', self::PLUGIN ), unserialize( (string) $this->option( 'active_plugins' ) ) );
		$this->assertSame( 1, $swap['preserved_options'] );

		$this->assertSame(
			array(
				array(
					'temp'   => 'zlt_test01_options',
					'final'  => 'wp_options',
					'backup' => 'zlb_test99_wp_options',
				),
				array(
					'temp'   => 'zlt_test01_posts',
					'final'  => 'wp_posts',
					'backup' => 'zlb_test99_wp_posts',
				),
				array(
					'temp'   => 'zlt_test01_newtable',
					'final'  => 'wp_newtable',
					'backup' => null,
				),
			),
			$swap['tables']
		);
	}

	/**
	 * Calling swap() again returns the recorded result and changes nothing.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_swap_is_idempotent( string $engine ): void {
		$this->build( $engine );
		$first  = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );
		$second = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, 'zlb_other1_' );

		$this->assertSame( $first, $second );
		$this->assertSame( 'imported post', $this->value( 'SELECT title FROM wp_posts' ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( 'zlb_other1_' ) );
	}

	/**
	 * Rolling back restores the live site exactly and removes the imported tables.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_rollback( string $engine ): void {
		$this->build( $engine );
		$swap = TableSwapper::rollback( TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP ), $this->target );

		$this->assertTrue( $swap['rolled_back'] );
		$this->assertSame( 'live post', $this->value( 'SELECT title FROM wp_posts' ) );
		$this->assertSame( 'http://live.test', $this->option( 'siteurl' ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( 'wp_newtable' ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( self::BACKUP ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( 'zlt_test01_' ) );
		$this->assertSame( $swap, TableSwapper::rollback( $swap, $this->target ), 'A second rollback does nothing.' );
	}

	/**
	 * Rolling back keeps Zipline's options as they are now: a connection key
	 * revoked or replaced after the import must not come back with the backup.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_rollback_keeps_current_zipline_options( string $engine ): void {
		$this->build( $engine );
		$this->target->pdo->exec( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('zipline_remote_key', 'old-key', 'no')" );

		$swap = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );
		$this->assertSame( 'old-key', $this->option( 'zipline_remote_key' ) );

		// After the import, the admin revokes the key and moves storage.
		$this->target->pdo->exec( "DELETE FROM wp_options WHERE option_name = 'zipline_remote_key'" );
		$this->target->pdo->exec( "UPDATE wp_options SET option_value = 'zipline-newfolder' WHERE option_name = 'zipline_storage'" );

		TableSwapper::rollback( $swap, $this->target, 'wp_options' );

		$this->assertSame( 'http://live.test', $this->option( 'siteurl' ), 'The rest of the options are the backup’s.' );
		$this->assertNull( $this->option( 'zipline_remote_key' ), 'The revoked key stays revoked.' );
		$this->assertSame( 'zipline-newfolder', $this->option( 'zipline_storage' ) );
	}

	/**
	 * The zipline_* options are kept by the name the options table goes live
	 * under, even when the manifest's prefix does not match the dump's tables.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_options_found_by_live_name( string $engine ): void {
		$this->build( $engine );
		$import                  = $this->import();
		$import['source_prefix'] = 'other_';

		TableSwapper::swap( $import, $this->target, self::PLUGIN, self::BACKUP );

		$this->assertSame( 'zipline-livefolder', $this->option( 'zipline_storage' ) );
		$this->assertNull( $this->option( 'zipline_source_only' ) );
	}

	/**
	 * A failed swap leaves the live site exactly as it was; retrying completes it.
	 *
	 * @param string $engine Engine type.
	 */
	#[DataProvider( 'engines' )]
	public function test_failed_swap_changes_nothing( string $engine ): void {
		$this->build( $engine );
		$this->target->fail_once_on = Engine::SQLITE === $engine ? 'INSERT INTO `wp_newtable` SELECT' : 'RENAME TABLE';

		try {
			TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );
			$this->fail( 'Expected a failure.' );
		} catch ( ImportException $e ) {
			$this->assertSame( 'Simulated failure', $e->getMessage() );
		}

		$this->assertSame( 'live post', $this->value( 'SELECT title FROM wp_posts' ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( self::BACKUP ) );
		$this->assertSame( 'imported post', $this->value( 'SELECT title FROM zlt_test01_posts' ) );

		$swap = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );

		$this->assertTrue( $swap['swapped'] );
		$this->assertSame( 'imported post', $this->value( 'SELECT title FROM wp_posts' ) );
	}

	/**
	 * If a crash hit after RENAME but before the outcome was stored, the next call notices instead of renaming twice.
	 */
	public function test_settles_unrecorded_rename(): void {
		$this->build( Engine::MYSQL );
		$swap = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );

		$swap['swapped'] = false;
		StateStore::write( $this->target, self::STATE, StateStore::SWAP, $swap );

		$settled = TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );

		$this->assertTrue( $settled['swapped'] );
		$this->assertSame( 'imported post', $this->value( 'SELECT title FROM wp_posts' ) );
		$this->assertSame( 'live post', $this->value( 'SELECT title FROM zlb_test99_wp_posts' ) );
	}

	/**
	 * A staged table that has disappeared stops the swap before anything moves.
	 */
	public function test_missing_staged_table(): void {
		$this->build( Engine::MYSQL );
		$this->target->pdo->exec( 'DROP TABLE zlt_test01_newtable' );

		$this->expectException( ImportException::class );
		$this->expectExceptionMessageMatches( '/zlt_test01_newtable is missing/' );
		TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );
	}

	/**
	 * Backups can be dropped once they are no longer wanted; bad prefixes are refused.
	 */
	public function test_drop_backups(): void {
		$this->build( Engine::MYSQL );
		TableSwapper::swap( $this->import(), $this->target, self::PLUGIN, self::BACKUP );

		$this->assertSame( 2, TableSwapper::drop_backups( $this->target, self::BACKUP ) );
		$this->assertSame( array(), $this->target->tables_with_prefix( self::BACKUP ) );

		$this->expectException( ImportException::class );
		TableSwapper::drop_backups( $this->target, 'wp_' );
	}

	/**
	 * Builds a live site (wp_) and a staged import (zlt_test01_).
	 *
	 * @param string $engine Engine type.
	 */
	private function build( string $engine ): void {
		$this->target = new PdoTarget( new \PDO( 'sqlite::memory:' ), new Engine( $engine, Engine::SQLITE === $engine ? '3.45.2' : '8.0.36' ) );
		$pdo          = $this->target->pdo;
		$options      = 'option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name varchar(191) UNIQUE, option_value longtext, autoload varchar(20)';

		foreach ( array( 'wp_options', 'zlt_test01_options' ) as $table ) {
			$pdo->exec( "CREATE TABLE {$table} ({$options})" );
		}

		$live = $pdo->prepare( 'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, ?)' );
		$live->execute( array( 'siteurl', 'http://live.test', 'yes' ) );
		$live->execute( array( 'zipline_storage', 'zipline-livefolder', 'yes' ) );
		$live->execute( array( 'active_plugins', serialize( array( self::PLUGIN ) ), 'yes' ) );

		$staged = $pdo->prepare( 'INSERT INTO zlt_test01_options (option_name, option_value, autoload) VALUES (?, ?, ?)' );
		$staged->execute( array( 'siteurl', 'https://new.test', 'yes' ) );
		$staged->execute( array( 'zipline_storage', 'zipline-sourcefolder', 'yes' ) );
		$staged->execute( array( 'zipline_source_only', 'x', 'no' ) );
		$staged->execute( array( 'active_plugins', serialize( array( 'woocommerce/woocommerce.php' ) ), 'yes' ) );

		$pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, title text)' );
		$pdo->exec( "INSERT INTO wp_posts VALUES (1, 'live post')" );
		$pdo->exec( 'CREATE TABLE zlt_test01_posts (ID INTEGER PRIMARY KEY, title text)' );
		$pdo->exec( "INSERT INTO zlt_test01_posts VALUES (1, 'imported post')" );
		$pdo->exec( 'CREATE TABLE zlt_test01_newtable (id INTEGER PRIMARY KEY, note text)' );
		$pdo->exec( "INSERT INTO zlt_test01_newtable VALUES (1, 'new rows')" );
		$pdo->exec( 'CREATE TABLE wp_extra (id INTEGER PRIMARY KEY, note text)' );
		$pdo->exec( "INSERT INTO wp_extra VALUES (1, 'untouched')" );

		StateStore::create( $this->target, self::STATE );
	}

	/**
	 * Import cursor for the staged tables.
	 *
	 * @return array{temp_prefix: string, source_prefix: string, dest_prefix: string, tables: array<string, array{temp: string, final: string}>}
	 */
	private function import(): array {
		return array(
			'temp_prefix'   => 'zlt_test01_',
			'source_prefix' => 'wp_',
			'dest_prefix'   => 'wp_',
			'tables'        => array(
				'wp_options'  => array(
					'temp'  => 'zlt_test01_options',
					'final' => 'wp_options',
				),
				'wp_posts'    => array(
					'temp'  => 'zlt_test01_posts',
					'final' => 'wp_posts',
				),
				'wp_newtable' => array(
					'temp'  => 'zlt_test01_newtable',
					'final' => 'wp_newtable',
				),
			),
		);
	}

	/**
	 * First column of the first row of a query.
	 *
	 * @param string $sql Query.
	 */
	private function value( string $sql ): ?string {
		$value = $this->target->pdo->query( $sql )->fetchColumn();

		return false === $value || null === $value ? null : (string) $value;
	}

	/**
	 * A live option value.
	 *
	 * @param string $name Option name.
	 */
	private function option( string $name ): ?string {
		return $this->value( 'SELECT option_value FROM wp_options WHERE option_name = ' . $this->target->pdo->quote( $name ) );
	}
}
