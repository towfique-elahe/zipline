<?php
/**
 * Tests for the Elementor, WooCommerce and page-cache post-processors.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Compat\Context;
use Zipline\Compat\Elementor;
use Zipline\Compat\PageCaches;
use Zipline\Compat\PostProcessor;
use Zipline\Compat\PostProcessors;
use Zipline\Compat\WooCommerce;
use Zipline\Support\Logger;
use Zipline\Tests\Support\PdoTarget;

/**
 * Compat post-processors.
 */
final class CompatTest extends TestCase {

	/**
	 * Temporary wp-content folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Database.
	 *
	 * @var PdoTarget
	 */
	private PdoTarget $db;

	/**
	 * Log.
	 *
	 * @var Logger
	 */
	private Logger $log;

	/**
	 * A small site: options, postmeta and a wp-content folder.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zipline-compat-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir . '/uploads', 0755, true );

		$this->db = new PdoTarget( new \PDO( 'sqlite::memory:' ) );
		$this->db->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT)' );
		$this->db->pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)' );

		$this->log = new Logger( $this->dir . '/log.txt' );
	}

	/**
	 * Removes the temporary folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $this->dir );
	}

	/**
	 * Elementor's generated CSS goes; its page data and other meta stay; its
	 * local Google Fonts CSS gets the new address.
	 */
	public function test_elementor(): void {
		$this->db->pdo->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('_elementor_global_css', 'x'), ('elementor-custom-breakpoints-files', 'x'), ('elementor_cpt_support', 'keep')" );
		$this->db->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, '_elementor_css', 'x'), (1, '_elementor_data', '[]'), (2, '_elementor_page_assets', 'x'), (2, '_elementor_element_cache', 'x'), (2, '_thumbnail_id', '9')" );

		mkdir( $this->dir . '/uploads/elementor/css', 0755, true );
		mkdir( $this->dir . '/uploads/elementor/google-fonts/css', 0755, true );
		file_put_contents( $this->dir . '/uploads/elementor/css/post-1.css', '.a{background:url(https://old.test/a.png)}' );
		file_put_contents( $this->dir . '/uploads/elementor/css/global.css', '' );
		file_put_contents( $this->dir . '/uploads/elementor/google-fonts/css/roboto.css', "@font-face{src:url(https://old.test/wp-content/uploads/elementor/google-fonts/fonts/roboto.woff2)}\n" );
		file_put_contents( $this->dir . '/uploads/elementor/google-fonts/css/plain.css', "body{}\n" );

		( new Elementor() )->run( $this->context( array( 'https://old.test' => 'http://localhost:8881' ) ), $this->log );

		$this->assertSame( array( 'elementor_cpt_support' ), $this->column( 'SELECT option_name FROM wp_options' ) );
		$this->assertSame( array( '_elementor_data', '_thumbnail_id' ), $this->column( 'SELECT meta_key FROM wp_postmeta ORDER BY meta_id' ) );
		$this->assertSame( array(), glob( $this->dir . '/uploads/elementor/css/*' ) );
		$this->assertStringContainsString( 'url(http://localhost:8881/wp-content/uploads/elementor/google-fonts/fonts/roboto.woff2)', (string) file_get_contents( $this->dir . '/uploads/elementor/google-fonts/css/roboto.css' ) );
		$this->assertSame(
			array( 'Elementor: cleared generated CSS (3 records, 2 files), rebuilt on the next page view; updated the address in 1 local Google Fonts files.' ),
			$this->messages()
		);
	}

	/**
	 * The old server's queue claims are released; in-progress and finished
	 * actions are left alone; shop permalinks are rebuilt.
	 */
	public function test_woocommerce_queue(): void {
		$this->woocommerce();
		$this->db->pdo->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('action_scheduler_lock_async-request-runner', '1797750000'), ('woocommerce_queue_flush_rewrite_rules', 'no')" );

		( new WooCommerce() )->run( $this->context( array(), 'production' ), $this->log );

		$this->assertSame(
			array( '1:pending:0', '2:pending:0', '3:in-progress:7', '4:complete:7', '5:pending:0' ),
			$this->column( "SELECT action_id || ':' || status || ':' || claim_id FROM wp_actionscheduler_actions ORDER BY action_id" )
		);
		$this->assertSame( '0', $this->db->value( 'SELECT COUNT(*) FROM wp_actionscheduler_claims' ) );
		$this->assertNull( $this->db->value( "SELECT option_value FROM wp_options WHERE option_name LIKE 'action_scheduler_lock_%'" ) );
		$this->assertSame( 'yes', $this->db->value( "SELECT option_value FROM wp_options WHERE option_name = 'woocommerce_queue_flush_rewrite_rules'" ) );
		$this->assertSame( array( 'Action Scheduler: released 2 scheduled actions claimed by the old server, so this site runs them.' ), $this->messages(), 'Production: no warning about outside calls.' );
	}

	/**
	 * A copy that is not production hears about webhooks and payments that
	 * would reach real services; HPOS without its tables is reported.
	 */
	public function test_woocommerce_warnings(): void {
		$this->woocommerce();
		$this->db->pdo->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('woocommerce_custom_orders_table_enabled', 'yes')" );

		( new WooCommerce() )->run( $this->context( array(), 'local' ), $this->log );

		$messages = $this->messages();
		$this->assertCount( 3, $messages );
		$this->assertStringContainsString( 'the wc_orders tables are missing', $messages[1] );
		$this->assertStringContainsString( '1 active webhooks and 2 scheduled deliveries or subscription payments', $messages[2] );

		// With its tables, HPOS is fine.
		$this->db->pdo->exec( 'CREATE TABLE wp_wc_orders (id INTEGER PRIMARY KEY)' );
		unlink( $this->dir . '/log.txt' );
		( new WooCommerce() )->run( $this->context( array(), 'production' ), $this->log );
		$this->assertSame( array(), $this->messages() );
	}

	/**
	 * Known cache folders are emptied; anything else, and whatever a link in
	 * them points to, stays.
	 */
	public function test_page_caches(): void {
		$files = array(
			'cache/wp-rocket/example.com/index.html',
			'cache/wp-rocket/example.com/index-https.html_gzip',
			'cache/min/1/style.css',
			'cache/supercache/example.com/index.html',
			'cache/wp-cache-abc.php',
			'cache/meta-wp-cache-abc.php',
			'cache/my-plugin/data.json',
			'cache/readme.txt',
			'litespeed/css/a.css',
			'outside/keep.txt',
		);

		foreach ( $files as $file ) {
			is_dir( dirname( $this->dir . '/' . $file ) ) || mkdir( dirname( $this->dir . '/' . $file ), 0755, true );
			file_put_contents( $this->dir . '/' . $file, 'x' );
		}
		symlink( $this->dir . '/outside', $this->dir . '/cache/wp-rocket/linked' );

		$this->assertSame(
			array(
				'WP Rocket'       => 3,
				'WP Super Cache'  => 3,
				'LiteSpeed Cache' => 1,
			),
			PageCaches::empty_folders( $this->dir )
		);

		foreach ( array( 'cache/my-plugin/data.json', 'cache/readme.txt', 'outside/keep.txt' ) as $kept ) {
			$this->assertFileExists( $this->dir . '/' . $kept );
		}
		$this->assertDirectoryExists( $this->dir . '/cache/wp-rocket', 'The folder itself stays.' );
		$this->assertSame( array(), glob( $this->dir . '/cache/wp-rocket/*' ) );
		$this->assertSame( array(), PageCaches::empty_folders( $this->dir ), 'Nothing left the second time.' );
	}

	/**
	 * A post-processor that fails is reported; the others still run.
	 */
	public function test_one_failure_does_not_stop_the_rest(): void {
		$failing = new class() implements PostProcessor {
			/**
			 * Name.
			 */
			public function name(): string {
				return 'Broken';
			}

			/**
			 * Fails.
			 *
			 * @param Context $context Context.
			 * @param Logger  $log     Log.
			 * @throws \RuntimeException Always.
			 */
			public function run( Context $context, Logger $log ): void {
				throw new \RuntimeException( 'Table is locked.' );
			}
		};

		$this->db->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, '_elementor_css', 'x')" );

		PostProcessors::run( $this->context(), $this->log, array( $failing, new Elementor() ) );

		$this->assertSame(
			array(
				'Broken: tidying up after the move did not finish (Table is locked). The site works, but check that plugin’s pages.',
				'Elementor: cleared generated CSS (1 records, 0 files), rebuilt on the next page view.',
			),
			$this->messages()
		);
	}

	/**
	 * A WooCommerce shop with an Action Scheduler queue and a webhook.
	 */
	private function woocommerce(): void {
		$this->db->pdo->exec( "INSERT INTO wp_options (option_name, option_value) VALUES ('woocommerce_version', '10.4.0')" );
		$this->db->pdo->exec( 'CREATE TABLE wp_actionscheduler_actions (action_id INTEGER PRIMARY KEY, hook TEXT, status TEXT, claim_id INTEGER)' );
		$this->db->pdo->exec( 'CREATE TABLE wp_actionscheduler_claims (claim_id INTEGER PRIMARY KEY, date_created_gmt TEXT)' );
		$this->db->pdo->exec( 'CREATE TABLE wp_wc_webhooks (webhook_id INTEGER PRIMARY KEY, status TEXT)' );
		$this->db->pdo->exec(
			"INSERT INTO wp_actionscheduler_actions VALUES
			(1, 'woocommerce_cleanup_sessions', 'pending', 7),
			(2, 'woocommerce_scheduled_subscription_payment', 'pending', 7),
			(3, 'wc_admin_import_orders', 'in-progress', 7),
			(4, 'woocommerce_deliver_webhook_async', 'complete', 7),
			(5, 'woocommerce_deliver_webhook_async', 'pending', 0)"
		);
		$this->db->pdo->exec( "INSERT INTO wp_actionscheduler_claims VALUES (7, '2026-12-20 10:00:00')" );
		$this->db->pdo->exec( "INSERT INTO wp_wc_webhooks VALUES (1, 'active'), (2, 'paused')" );
	}

	/**
	 * A context over the test site.
	 *
	 * @param array<string, string> $pairs       Address rewrites.
	 * @param string                $environment Environment type.
	 */
	private function context( array $pairs = array(), string $environment = 'production' ): Context {
		return new Context( $this->db, 'wp_', $this->dir, $this->dir . '/uploads', $pairs, $environment );
	}

	/**
	 * One column of a query.
	 *
	 * @param string $sql Query.
	 * @return list<string>
	 */
	private function column( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->db->results( $sql ) );
	}

	/**
	 * What was logged.
	 *
	 * @return list<string>
	 */
	private function messages(): array {
		return array_column( $this->log->entries( 100 ), 'message' );
	}
}
