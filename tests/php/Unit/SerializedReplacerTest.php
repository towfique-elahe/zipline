<?php
/**
 * Serialization-safe search-replace.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zipline\Replace\ReplacePairs;
use Zipline\Replace\SerializedReplacer;

/**
 * SerializedReplacer.
 */
final class SerializedReplacerTest extends TestCase {

	private const OLD = 'http://localhost:8886';
	private const NEW = 'https://shop.example.com';

	/**
	 * Replacer for the local-to-live move.
	 *
	 * @var SerializedReplacer
	 */
	private SerializedReplacer $replacer;

	/**
	 * Builds the replacer.
	 */
	protected function setUp(): void {
		$this->replacer = new SerializedReplacer(
			ReplacePairs::build(
				array( array( self::OLD, self::NEW ) ),
				array( array( '/Users/me/Studio/site', '/home/u/public_html' ) )
			)
		);
	}

	/**
	 * Nested arrays keep valid lengths; keys are left alone.
	 */
	public function test_nested_array(): void {
		$data = array(
			'logo'                  => self::OLD . '/wp-content/uploads/logo.png',
			'menu'                  => array(
				'home'  => self::OLD . '/',
				'count' => 3,
				'on'    => true,
				'ratio' => 0.5,
				'none'  => null,
			),
			self::OLD . '/as-a-key' => 'value',
			'path'                  => '/Users/me/Studio/site/wp-content/cache',
		);

		$result = $this->replacer->replace( serialize( $data ) );

		$this->assertSame(
			array(
				'logo'                  => self::NEW . '/wp-content/uploads/logo.png',
				'menu'                  => array(
					'home'  => self::NEW . '/',
					'count' => 3,
					'on'    => true,
					'ratio' => 0.5,
					'none'  => null,
				),
				self::OLD . '/as-a-key' => 'value',
				'path'                  => '/home/u/public_html/wp-content/cache',
			),
			unserialize( $result, array( 'allowed_classes' => false ) )
		);
	}

	/**
	 * Multibyte text is measured in bytes.
	 */
	public function test_multibyte_lengths(): void {
		$data   = array( 'caption' => 'Café 🚀 日本 ' . self::OLD . '/ü' );
		$result = $this->replacer->replace( serialize( $data ) );

		$this->assertSame( array( 'caption' => 'Café 🚀 日本 ' . self::NEW . '/ü' ), unserialize( $result, array( 'allowed_classes' => false ) ) );
	}

	/**
	 * Values serialized twice (a serialized string inside a serialized string) are fixed at both levels.
	 */
	public function test_double_serialized(): void {
		$inner  = serialize( array( 'url' => self::OLD . '/inner' ) );
		$result = $this->replacer->replace( serialize( array( 'blob' => $inner ) ) );

		$outer = unserialize( $result, array( 'allowed_classes' => false ) );
		$this->assertIsArray( $outer );
		$this->assertSame( array( 'url' => self::NEW . '/inner' ), unserialize( $outer['blob'], array( 'allowed_classes' => false ) ) );
	}

	/**
	 * Objects of classes this server does not have come back byte for byte, apart from replaced strings.
	 */
	public function test_unknown_class_objects(): void {
		$object     = static function ( string $url ): string {
			$class  = 'Some_Plugin_Settings';
			$secret = "\0*\0secret";
			$keep   = "\0Some_Plugin\0p";

			return 'O:' . strlen( $class ) . ':"' . $class . '":3:{'
				. 's:3:"url";s:' . strlen( $url ) . ':"' . $url . '";'
				. 's:' . strlen( $secret ) . ':"' . $secret . '";s:4:"keep";'
				. 's:' . strlen( $keep ) . ':"' . $keep . '";i:5;}';
		};
		$serialized = $object( self::OLD . '/x' );
		$expected   = $object( self::NEW . '/x' );

		$this->assertSame( $expected, $this->replacer->replace( $serialized ) );
		$this->assertFalse( class_exists( 'Some_Plugin_Settings', false ), 'No class was loaded.' );
	}

	/**
	 * Serializable (C:) payloads, enums and references are preserved exactly.
	 */
	public function test_opaque_and_reference_tokens(): void {
		$payload    = 'x:i:0;a:1:{s:3:"url";s:21:"' . self::OLD . '";};m:a:0:{}';
		$serialized = 'a:4:{s:1:"c";C:11:"ArrayObject":' . strlen( $payload ) . ':{' . $payload . '}s:1:"e";E:11:"Suit:Hearts";s:1:"r";R:2;s:1:"u";s:21:"' . self::OLD . '";}';
		$result     = $this->replacer->replace( $serialized );

		$this->assertStringContainsString( 'C:11:"ArrayObject":' . strlen( $payload ) . ':{' . $payload . '}', $result );
		$this->assertStringContainsString( 'E:11:"Suit:Hearts";', $result );
		$this->assertStringContainsString( 'R:2;', $result );
		$this->assertStringEndsWith( 's:1:"u";s:24:"' . self::NEW . '";}', $result );
	}

	/**
	 * JSON (Elementor data) is replaced in its escaped form and stays valid JSON.
	 */
	public function test_elementor_json(): void {
		$json   = (string) json_encode( array( array( 'settings' => array( 'image' => array( 'url' => self::OLD . '/wp-content/uploads/hero.jpg' ) ) ) ) );
		$result = $this->replacer->replace( $json );

		$this->assertStringContainsString( 'https:\/\/shop.example.com\/wp-content', $result );
		$this->assertSame( self::NEW . '/wp-content/uploads/hero.jpg', json_decode( $result, true )[0]['settings']['image']['url'] );
	}

	/**
	 * Plain text is replaced in one pass: replaced text is never replaced again.
	 */
	public function test_single_pass(): void {
		$replacer = new SerializedReplacer( array( 'http://a.test' => 'http://a.test/sub' ) );

		$this->assertSame( 'see http://a.test/sub/page', $replacer->replace( 'see http://a.test/page' ) );
	}

	/**
	 * Values without any old URL are returned as the same string.
	 */
	public function test_untouched_values(): void {
		$value = serialize( array( 'nothing' => 'to see' ) );

		$this->assertSame( $value, $this->replacer->replace( $value ) );
		$this->assertSame( 'N;', $this->replacer->replace( 'N;' ) );
	}

	/**
	 * Broken serialized data is left alone and counted, never "fixed" into something worse.
	 */
	public function test_corrupt_serialized_is_left_alone(): void {
		$corrupt = 'a:1:{s:3:"url";s:99:"' . self::OLD . '";}';

		$this->assertSame( $corrupt, $this->replacer->replace( $corrupt ) );
		$this->assertSame( 1, $this->replacer->skipped );
	}

	/**
	 * Text that merely starts like serialized data is treated as text.
	 */
	public function test_text_that_looks_almost_serialized(): void {
		$this->assertSame( 's: see ' . self::NEW, $this->replacer->replace( 's: see ' . self::OLD ) );
	}

	/**
	 * A large WordPress-like option round-trips through unserialize().
	 */
	public function test_widget_option(): void {
		$widgets = array(
			2              => array(
				'title' => 'About',
				'text'  => '<a href="' . self::OLD . '/about/">Read</a> <img src="' . self::OLD . '/wp-content/uploads/me.jpg">',
			),
			3              => array(
				'title' => 'Plain',
				'text'  => str_repeat( 'x', 5000 ),
			),
			'_multiwidget' => 1,
		);

		$result = unserialize( $this->replacer->replace( serialize( $widgets ) ), array( 'allowed_classes' => false ) );

		$this->assertIsArray( $result );
		$this->assertSame( '<a href="' . self::NEW . '/about/">Read</a> <img src="' . self::NEW . '/wp-content/uploads/me.jpg">', $result[2]['text'] );
		$this->assertSame( 1, $result['_multiwidget'] );
	}

	/**
	 * A match counts only where the old value ends, not where it runs on
	 * into a longer host, port, folder or file name.
	 *
	 * @param string $before Text.
	 * @param string $after  Expected text.
	 */
	#[DataProvider( 'boundaries' )]
	public function test_boundaries( string $before, string $after ): void {
		$replacer = new SerializedReplacer(
			ReplacePairs::build(
				array( array( 'https://shop.com', 'https://new.test' ) ),
				array( array( '/var/www/site', '/home/new/site' ) )
			)
		);

		$this->assertSame( $after, $replacer->replace( $before ) );
		$this->assertSame( $after, $replacer->replace_text( $before ) );
	}

	/**
	 * Boundary cases.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function boundaries(): array {
		return array(
			'path after'        => array( 'https://shop.com/page', 'https://new.test/page' ),
			'query after'       => array( 'https://shop.com?p=1', 'https://new.test?p=1' ),
			'end of text'       => array( 'see https://shop.com', 'see https://new.test' ),
			'end of a sentence' => array( 'Visit https://shop.com. Thanks', 'Visit https://new.test. Thanks' ),
			'quote after'       => array( '<a href="https://shop.com">', '<a href="https://new.test">' ),
			'JSON escaped'      => array( '{"u":"https:\\/\\/shop.com\\/a"}', '{"u":"https:\\/\\/new.test\\/a"}' ),
			'longer domain'     => array( 'https://shop.com.au/page', 'https://shop.com.au/page' ),
			'longer name'       => array( 'https://shop.community', 'https://shop.community' ),
			'hyphenated name'   => array( 'https://shop.com-old.net', 'https://shop.com-old.net' ),
			'port'              => array( 'https://shop.com:8080/x', 'https://new.test:8080/x' ),
			'sibling folder'    => array( '/var/www/site2/wp-content', '/var/www/site2/wp-content' ),
			'folder'            => array( '/var/www/site/wp-content', '/home/new/site/wp-content' ),
		);
	}

	/**
	 * Serialized data with white space around it (WordPress trims before
	 * unserializing) is walked, so its lengths stay right.
	 */
	public function test_serialized_with_white_space(): void {
		$value  = "\n " . serialize( array( 'url' => self::OLD . '/abc' ) ) . "\n";
		$result = $this->replacer->replace( $value );

		$this->assertStringStartsWith( "\n ", $result );
		$this->assertStringEndsWith( "\n", $result );
		$this->assertSame( array( 'url' => self::NEW . '/abc' ), unserialize( trim( $result ), array( 'allowed_classes' => false ) ) );
	}
}
