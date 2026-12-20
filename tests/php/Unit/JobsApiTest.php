<?php
/**
 * Pieces behind the jobs REST API: job tokens, archive names, results and log entries.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Jobs\Job;
use Zipline\Jobs\Pipelines;
use Zipline\Jobs\Steps\ExtractFiles;
use Zipline\Jobs\Steps\FinishRollback;
use Zipline\Jobs\Steps\RestoreDatabase;
use Zipline\Jobs\Steps\RestoreFiles;
use Zipline\Jobs\Steps\SwapTables;
use Zipline\Jobs\Steps\ValidateArchive;
use Zipline\Jobs\Steps\WriteManifest;
use Zipline\Support\Archives;
use Zipline\Support\Logger;

/**
 * Job::accepts_token, Archives, Pipelines::result and Logger::entries.
 */
final class JobsApiTest extends TestCase {

	/**
	 * Temporary folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Creates an empty temporary folder.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zipline-api-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/archives', 0755, true );
		mkdir( $this->dir . '/uploads', 0755, true );
	}

	/**
	 * Removes the temporary folder.
	 */
	protected function tearDown(): void {
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
		}
		rmdir( $this->dir );
	}

	/**
	 * The token works for its own job only, and stops working an hour after the job stops.
	 */
	public function test_token_works_while_running_and_for_a_grace_period(): void {
		[ $job, $token ] = Job::create( 'import', array( 'validate', 'swap' ) );
		[ , $other ]     = Job::create( 'import', array( 'validate' ) );

		$this->assertSame( 48, strlen( $token ) );
		$this->assertTrue( $job->accepts_token( $token ) );
		$this->assertFalse( $job->accepts_token( '' ) );
		$this->assertFalse( $job->accepts_token( $other ) );
		$this->assertFalse( $job->accepts_token( strtoupper( $token ) ) );
		$this->assertStringNotContainsString( $token, (string) json_encode( $job->to_array() ) );
		$this->assertArrayNotHasKey( 'token_hash', $job->summary() );

		$job->cancel();
		$stopped = (int) $job->to_array()['finished'];

		$this->assertTrue( $job->accepts_token( $token, $stopped + Job::TOKEN_GRACE ) );
		$this->assertFalse( $job->accepts_token( $token, $stopped + Job::TOKEN_GRACE + 1 ) );
	}

	/**
	 * Archive names.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function names(): array {
		return array(
			'export name'        => array( 'furnible-local-8881-20261220-101500.zipline', true ),
			'upload name'        => array( 'Site_Backup.v2.zipline', true ),
			'wrong extension'    => array( 'site.zip', false ),
			'extension only'     => array( '.zipline', false ),
			'folder'             => array( 'archives/site.zipline', false ),
			'parent folder'      => array( '../site.zipline', false ),
			'dots inside'        => array( 'a..zipline', false ),
			'absolute path'      => array( '/etc/passwd.zipline', false ),
			'backslash'          => array( 'a\\b.zipline', false ),
			'null byte'          => array( "a\0.zipline", false ),
			'trailing newline'   => array( "site.zipline\n", false ),
			'space'              => array( 'my site.zipline', false ),
			'starts with a dash' => array( '-site.zipline', false ),
		);
	}

	/**
	 * Only plain .zipline file names are accepted.
	 *
	 * @param string $name  Name.
	 * @param bool   $valid Whether it is valid.
	 */
	#[DataProvider( 'names' )]
	public function test_archive_names( string $name, bool $valid ): void {
		$this->assertSame( $valid, Archives::is_valid_name( $name ) );
	}

	/**
	 * Archives are found in archives/ first, then uploads/, and nowhere else.
	 */
	public function test_finds_archives_only_in_storage_folders(): void {
		file_put_contents( $this->dir . '/archives/a.zipline', 'a' );
		file_put_contents( $this->dir . '/uploads/b.zipline', 'b' );
		file_put_contents( $this->dir . '/uploads/a.zipline', 'shadowed' );
		file_put_contents( $this->dir . '/c.zipline', 'outside' );
		mkdir( $this->dir . '/archives/d.zipline' );
		symlink( $this->dir . '/c.zipline', $this->dir . '/uploads/e.zipline' );

		$this->assertSame( $this->dir . '/archives/a.zipline', Archives::find( 'a.zipline', $this->dir ) );
		$this->assertSame( $this->dir . '/uploads/b.zipline', Archives::find( 'b.zipline', $this->dir . '/' ) );
		$this->assertNull( Archives::find( 'c.zipline', $this->dir ) );
		$this->assertNull( Archives::find( '../c.zipline', $this->dir . '/archives' ) );
		$this->assertNull( Archives::find( 'd.zipline', $this->dir ), 'A folder is not an archive.' );
		$this->assertNull( Archives::find( 'e.zipline', $this->dir ), 'A symlink could point anywhere.' );
		$this->assertNull( Archives::find( 'missing.zipline', $this->dir ) );
	}

	/**
	 * An export's result is its archive, once written; never its full path.
	 */
	public function test_export_result(): void {
		[ $job ] = Job::create( Pipelines::EXPORT, Pipelines::steps_for( Pipelines::EXPORT ) );

		$this->assertSame( array( 'archive' => null ), Pipelines::result( $job ) );

		$job->set_state(
			WriteManifest::NAME,
			array(
				'archive' => '/srv/www/wp-content/zipline-abc/archives/site-20261220-101500.zipline',
				'size'    => 53280123,
			)
		);

		$this->assertSame(
			array(
				'archive' => array(
					'name' => 'site-20261220-101500.zipline',
					'size' => 53280123,
				),
			),
			Pipelines::result( $job )
		);
	}

	/**
	 * An import's result: source, counts, warnings, and whether the swap happened.
	 */
	public function test_import_result(): void {
		[ $job ] = Job::create( Pipelines::IMPORT, Pipelines::steps_for( Pipelines::IMPORT ), array( 'archive' => '/srv/zipline/uploads/site.zipline' ) );

		$this->assertSame(
			array(
				'archive'  => 'site.zipline',
				'source'   => null,
				'files'    => null,
				'bytes'    => null,
				'warnings' => array(),
				'swapped'  => false,
				'backup'   => null,
				'replaced' => 0,
				'added'    => 0,
			),
			Pipelines::result( $job )
		);

		$job->set_state(
			ValidateArchive::NAME,
			array(
				'manifest' => array( 'site' => array( 'home' => 'http://localhost:8881' ) ),
				'files'    => 11167,
				'bytes'    => 170393600,
				'warnings' => array( 'The source’s wp-config.php sets WP_MEMORY_LIMIT.' ),
			)
		);
		$job->set_state( SwapTables::NAME, array( 'backup_prefix' => 'zlb_1a2b3c_' ) );

		$result = Pipelines::result( $job );

		$this->assertSame( 'http://localhost:8881', $result['source'] );
		$this->assertSame( 11167, $result['files'] );
		$this->assertSame( 170393600, $result['bytes'] );
		$this->assertSame( array( 'The source’s wp-config.php sets WP_MEMORY_LIMIT.' ), $result['warnings'] );
		$this->assertTrue( $result['swapped'] );
		$this->assertSame( 'zlb_1a2b3c_', $result['backup'] );

		$job->set_state(
			ExtractFiles::NAME,
			array(
				'replaced' => 7,
				'added'    => 2,
			)
		);
		$this->assertSame( array( 7, 2 ), array( Pipelines::result( $job )['replaced'], Pipelines::result( $job )['added'] ) );
	}

	/**
	 * A rollback puts files back, then the database, then tidies up; its
	 * result counts the files.
	 */
	public function test_rollback_result(): void {
		$this->assertSame( array( RestoreFiles::NAME, RestoreDatabase::NAME, FinishRollback::NAME ), Pipelines::steps_for( Pipelines::ROLLBACK ) );

		[ $job ] = Job::create( Pipelines::ROLLBACK, Pipelines::steps_for( Pipelines::ROLLBACK ), array( 'backup' => 'zlb_1a2b3c_' ) );

		$this->assertSame(
			array(
				'backup'   => 'zlb_1a2b3c_',
				'restored' => 0,
				'removed'  => 0,
				'database' => false,
			),
			Pipelines::result( $job )
		);

		$job->set_state(
			RestoreFiles::NAME,
			array(
				'restored' => 12,
				'removed'  => 3,
			)
		);
		$job->set_state( RestoreDatabase::NAME, array( 'tables' => 59 ) );

		$this->assertSame(
			array(
				'backup'   => 'zlb_1a2b3c_',
				'restored' => 12,
				'removed'  => 3,
				'database' => true,
			),
			Pipelines::result( $job )
		);
	}

	/**
	 * Log lines come back split into time, level and message.
	 */
	public function test_log_entries(): void {
		$file = $this->dir . '/log.txt';
		$log  = new Logger( $file );

		$log->info( 'Started export job.' );
		$log->warning( "Two\nlines" );
		$log->error( 'Disk full.' );
		file_put_contents( $file, "not a log line\n", FILE_APPEND );

		$entries = $log->entries();

		$this->assertCount( 4, $entries );
		$this->assertSame( array( 'info', 'warning', 'error', 'info' ), array_column( $entries, 'level' ) );
		$this->assertSame( array( 'Started export job.', 'Two lines', 'Disk full.', 'not a log line' ), array_column( $entries, 'message' ) );
		$this->assertEqualsWithDelta( time(), (int) $entries[0]['time'], 5 );
		$this->assertNull( $entries[3]['time'] );
		$this->assertSame( array( 'Disk full.', 'not a log line' ), array_column( $log->entries( 2 ), 'message' ) );
		$this->assertSame( array(), ( new Logger( $this->dir . '/missing.txt' ) )->entries() );
	}
}
