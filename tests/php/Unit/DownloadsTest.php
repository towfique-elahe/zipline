<?php
/**
 * Tests for signed download links, byte ranges and deleting archives.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Jobs\JobStore;
use Zipline\Support\ArchiveInUseException;
use Zipline\Support\Archives;
use Zipline\Support\ByteRange;
use Zipline\Support\DownloadLinks;

/**
 * Archive downloads.
 */
final class DownloadsTest extends TestCase {

	private const NOW = 1797750000;

	/**
	 * An archive as Archives::all() describes it.
	 *
	 * @var array{name: string, size: int, modified: int}
	 */
	private array $archive = array(
		'name'     => 'example-com-20261220-101500.zipline',
		'size'     => 5368709120,
		'modified' => 1797740000,
	);

	/**
	 * A link works until it expires, for that archive only, and only with
	 * the secret that signed it.
	 */
	public function test_signed_links(): void {
		$links = new DownloadLinks( str_repeat( 'k', 64 ) );
		$link  = $links->create( $this->archive, 900, self::NOW );

		$this->assertSame( self::NOW + 900, $link['expires'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $link['signature'] );
		$this->assertTrue( $links->verify( $this->archive, $link['expires'], $link['signature'], self::NOW ) );
		$this->assertTrue( $links->verify( $this->archive, $link['expires'], $link['signature'], self::NOW + 900 ), 'Valid up to the second it expires.' );
		$this->assertFalse( $links->verify( $this->archive, $link['expires'], $link['signature'], self::NOW + 901 ), 'Expired.' );

		$other = array( 'name' => 'other.zipline' ) + $this->archive;
		$this->assertFalse( $links->verify( $other, $link['expires'], $link['signature'], self::NOW ), 'Another archive.' );

		$replaced = array( 'modified' => $this->archive['modified'] + 1 ) + $this->archive;
		$this->assertFalse( $links->verify( $replaced, $link['expires'], $link['signature'], self::NOW ), 'Same name, replaced file.' );

		$this->assertFalse( $links->verify( $this->archive, $link['expires'] + 60, $link['signature'], self::NOW ), 'Extended expiry.' );
		$this->assertFalse( $links->verify( $this->archive, $link['expires'], strtoupper( $link['signature'] ), self::NOW ) );
		$this->assertFalse( $links->verify( $this->archive, $link['expires'], '', self::NOW ) );
		$this->assertFalse( ( new DownloadLinks( str_repeat( 'r', 64 ) ) )->verify( $this->archive, $link['expires'], $link['signature'], self::NOW ), 'Rotated secret.' );
	}

	/**
	 * Lifetimes are clamped, and links signed far into the future are refused.
	 */
	public function test_lifetimes(): void {
		$links = new DownloadLinks( str_repeat( 'k', 64 ) );

		$this->assertSame( self::NOW + DownloadLinks::MIN_TTL, $links->create( $this->archive, 1, self::NOW )['expires'] );
		$this->assertSame( self::NOW + DownloadLinks::MAX_TTL, $links->create( $this->archive, PHP_INT_MAX - self::NOW, self::NOW )['expires'] );

		$early = $links->create( $this->archive, DownloadLinks::MAX_TTL, self::NOW );
		$this->assertFalse( $links->verify( $this->archive, $early['expires'], $early['signature'], self::NOW - 60 ), 'More than a day ahead of the clock.' );

		$this->expectException( \InvalidArgumentException::class );
		new DownloadLinks( 'short' );
	}

	/**
	 * Range headers, for a 1,000-byte file.
	 *
	 * @param string|null                $header   Range header.
	 * @param array{int, int}|false|null $expected Range, false for 416, null for the whole file.
	 */
	#[DataProvider( 'ranges' )]
	public function test_byte_ranges( ?string $header, array|false|null $expected ): void {
		$this->assertSame( $expected, ByteRange::parse( $header, 1000 ) );
	}

	/**
	 * Range headers and what they mean.
	 *
	 * @return array<string, array{string|null, array{int, int}|false|null}>
	 */
	public static function ranges(): array {
		return array(
			'none'               => array( null, null ),
			'resume'             => array( 'bytes=500-', array( 500, 999 ) ),
			'part'               => array( 'bytes=0-99', array( 0, 99 ) ),
			'past the end'       => array( 'bytes=900-5000', array( 900, 999 ) ),
			'last bytes'         => array( 'bytes=-100', array( 900, 999 ) ),
			'more than the file' => array( 'bytes=-5000', array( 0, 999 ) ),
			'spaces and case'    => array( 'Bytes = 10 - 19', array( 10, 19 ) ),
			'starts after end'   => array( 'bytes=1000-', false ),
			'zero suffix'        => array( 'bytes=-0', false ),
			'backwards'          => array( 'bytes=500-100', null ),
			'several ranges'     => array( 'bytes=0-10,20-30', null ),
			'other unit'         => array( 'items=0-10', null ),
			'empty'              => array( 'bytes=-', null ),
		);
	}

	/**
	 * An archive the job in progress uses cannot be deleted; others can.
	 */
	public function test_delete_refuses_archives_in_use(): void {
		$dir   = sys_get_temp_dir() . '/zipline-delete-' . bin2hex( random_bytes( 4 ) );
		$store = new JobStore( $dir . '/jobs' );
		mkdir( $dir . '/jobs', 0755, true );
		$used = $dir . '/used.zipline';
		$free = $dir . '/free.zipline';
		file_put_contents( $used, 'x' );
		file_put_contents( $free, 'x' );

		[ $job ] = $store->create( 'import', array( 'validate' ), array( 'archive' => $used ) );

		$this->assertSame( $job->id(), Archives::in_use( $used, $store )?->id() );
		$this->assertNull( Archives::in_use( $free, $store ) );

		try {
			Archives::delete( $used, $store );
			$this->fail( 'Deleted an archive in use.' );
		} catch ( ArchiveInUseException $e ) {
			$this->assertSame( $job->id(), $e->job );
		}

		Archives::delete( $free, $store );
		$this->assertFileDoesNotExist( $free );
		$this->assertFileExists( $used );

		$job->cancel();
		$store->save( $job );
		Archives::delete( $used, $store );
		$this->assertFileDoesNotExist( $used );

		$store->delete( $job->id() );
		rmdir( $dir . '/jobs' );
		rmdir( $dir );
	}
}
