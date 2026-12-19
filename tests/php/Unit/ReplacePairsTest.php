<?php
/**
 * URL and path variants for search-replace.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Replace\ReplacePairs;

/**
 * ReplacePairs.
 */
final class ReplacePairsTest extends TestCase {

	/**
	 * A Studio URL becomes a live HTTPS URL in every encoding.
	 */
	public function test_local_to_live(): void {
		$pairs = ReplacePairs::build( array( array( 'http://localhost:8886/', 'https://shop.example.com' ) ) );

		$this->assertSame(
			array(
				'https%3A%2F%2Flocalhost%3A8886' => 'https%3A%2F%2Fshop.example.com',
				'http%3A%2F%2Flocalhost%3A8886'  => 'https%3A%2F%2Fshop.example.com',
				'https:\/\/localhost:8886'       => 'https:\/\/shop.example.com',
				'http:\/\/localhost:8886'        => 'https:\/\/shop.example.com',
				'%2F%2Flocalhost%3A8886'         => '%2F%2Fshop.example.com',
				'https://localhost:8886'         => 'https://shop.example.com',
				'http://localhost:8886'          => 'https://shop.example.com',
				'\/\/localhost:8886'             => '\/\/shop.example.com',
				'//localhost:8886'               => '//shop.example.com',
			),
			$pairs
		);
	}

	/**
	 * Real domains also match their www twin; subfolders are kept.
	 */
	public function test_www_twin_and_paths(): void {
		$pairs = ReplacePairs::build( array( array( 'https://www.old.test/blog', 'https://new.test/site' ) ) );

		$this->assertSame( 'https://new.test/site', $pairs['https://www.old.test/blog'] );
		$this->assertSame( 'https://new.test/site', $pairs['http://old.test/blog'] );
		$this->assertSame( '//new.test/site', $pairs['//old.test/blog'] );
		$this->assertSame( 'https:\/\/new.test\/site', $pairs['http:\/\/old.test\/blog'] );
		$this->assertArrayNotHasKey( 'https://www.www.old.test/blog', $pairs );
	}

	/**
	 * Longest searches come first, so specific URLs win over their prefixes.
	 */
	public function test_longest_first_and_first_mapping_wins(): void {
		$pairs = ReplacePairs::build(
			array(
				array( 'https://old.test', 'https://new.test' ),
				array( 'https://old.test/wp', 'https://new.test/core' ),
				array( 'https://old.test', 'https://ignored.test' ),
			)
		);
		$keys  = array_keys( $pairs );

		$this->assertSame( 'https://new.test', $pairs['https://old.test'] );
		$this->assertLessThan( array_search( 'https://old.test', $keys, true ), array_search( 'https://old.test/wp', $keys, true ) );

		$lengths = array_map( 'strlen', $keys );
		$sorted  = $lengths;
		rsort( $sorted );
		$this->assertSame( $sorted, $lengths );
	}

	/**
	 * Paths are replaced plain and JSON-escaped; tiny paths are refused.
	 */
	public function test_paths(): void {
		$pairs = ReplacePairs::build( array(), array( array( '/Users/me/Studio/site/', '/home/u/public_html' ), array( '/', '/srv' ) ) );

		$this->assertSame(
			array(
				'\/Users\/me\/Studio\/site' => '\/home\/u\/public_html',
				'/Users/me/Studio/site'     => '/home/u/public_html',
			),
			$pairs
		);
	}

	/**
	 * Identical URLs and unparseable input produce nothing.
	 */
	public function test_no_op_and_garbage(): void {
		$this->assertSame( array(), ReplacePairs::build( array( array( 'not a url', 'https://x.test' ) ) ) );

		$same = ReplacePairs::build( array( array( 'https://same.test', 'https://same.test' ) ) );
		$this->assertArrayNotHasKey( 'https://same.test', $same );
		$this->assertSame( 'https://same.test', $same['http://same.test'], 'http links still upgrade to https.' );
	}
}
