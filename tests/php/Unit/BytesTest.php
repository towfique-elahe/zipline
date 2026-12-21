<?php
/**
 * Bytes: sizes for people.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Support\Bytes;

/**
 * Bytes::format matches the admin app's formatBytes().
 */
final class BytesTest extends TestCase {

	/**
	 * Sizes and how they read.
	 *
	 * @return array<string, array{0: int|float, 1: string}>
	 */
	public static function sizes(): array {
		return array(
			'nothing'          => array( 0, '0 B' ),
			'negative'         => array( -5, '0 B' ),
			'bytes'            => array( 999, '999 B' ),
			'one kilobyte'     => array( 1000, '1.0 KB' ),
			'archive'          => array( 53011567, '53.0 MB' ),
			'hundreds'         => array( 336069765, '336 MB' ),
			'carry to next'    => array( 999960, '1.0 MB' ),
			'gigabytes'        => array( 4294967296, '4.3 GB' ),
			'beyond terabytes' => array( 5.0e15, '5,000 TB' ),
		);
	}

	/**
	 * Decimal units, one decimal below 100 of a unit.
	 *
	 * @param int|float $bytes    Bytes.
	 * @param string    $expected Text.
	 */
	#[DataProvider( 'sizes' )]
	public function test_formats_sizes( int|float $bytes, string $expected ): void {
		$this->assertSame( $expected, Bytes::format( $bytes ) );
	}
}
