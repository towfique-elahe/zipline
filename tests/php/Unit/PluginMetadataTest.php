<?php
/**
 * Keeps version numbers and author details in step across every file that declares them.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Plugin header, constants, readme.txt and composer.json must agree.
 */
final class PluginMetadataTest extends TestCase {

	private const ROOT = __DIR__ . '/../../..';

	/**
	 * The header version, ZIPLINE_VERSION and the readme Stable tag must match.
	 */
	public function test_versions_match(): void {
		$version = $this->header( 'Version' );

		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $version );
		$this->assertSame( $version, $this->constant( 'ZIPLINE_VERSION' ) );
		$this->assertSame( $version, $this->readme( 'Stable tag' ) );
	}

	/**
	 * Minimum PHP and WordPress versions must match in every place they appear.
	 */
	public function test_minimum_versions_match(): void {
		$php = $this->header( 'Requires PHP' );
		$wp  = $this->header( 'Requires at least' );

		$this->assertSame( $php, $this->constant( 'ZIPLINE_MIN_PHP' ) );
		$this->assertSame( $php, $this->readme( 'Requires PHP' ) );
		$this->assertSame( '>=' . $php, $this->composer()['require']['php'] );

		$this->assertSame( $wp, $this->constant( 'ZIPLINE_MIN_WP' ) );
		$this->assertSame( $wp, $this->readme( 'Requires at least' ) );
	}

	/**
	 * Author details must be the same in the plugin header and composer.json.
	 */
	public function test_author_matches(): void {
		$author = $this->composer()['authors'][0];

		$this->assertSame( 'Towfique Elahe', $this->header( 'Author' ) );
		$this->assertSame( 'https://towfiqueelahe.com', $this->header( 'Author URI' ) );
		$this->assertSame( $this->header( 'Author' ), $author['name'] );
		$this->assertSame( $this->header( 'Author URI' ), $author['homepage'] );
		$this->assertSame( 'zipline', $this->header( 'Text Domain' ) );
	}

	/**
	 * Reads a field from the zipline.php plugin header.
	 *
	 * @param string $field Header field name.
	 */
	private function header( string $field ): string {
		return $this->field( 'zipline.php', '/^\s*\*\s*' . preg_quote( $field, '/' ) . ':\s*(.+)$/m' );
	}

	/**
	 * Reads a field from the readme.txt header.
	 *
	 * @param string $field Header field name.
	 */
	private function readme( string $field ): string {
		return $this->field( 'readme.txt', '/^' . preg_quote( $field, '/' ) . ':\s*(.+)$/m' );
	}

	/**
	 * Reads the value of a define() in zipline.php.
	 *
	 * @param string $name Constant name.
	 */
	private function constant( string $name ): string {
		return $this->field( 'zipline.php', "/define\(\s*'" . preg_quote( $name, '/' ) . "',\s*'([^']+)'\s*\)/" );
	}

	/**
	 * Decoded composer.json.
	 *
	 * @return array<string, mixed>
	 */
	private function composer(): array {
		$json = file_get_contents( self::ROOT . '/composer.json' );
		$this->assertIsString( $json );

		$data = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * First capture group of a pattern in a plugin file, trimmed.
	 *
	 * @param string $file    File relative to the plugin root.
	 * @param string $pattern Regex with one capture group.
	 */
	private function field( string $file, string $pattern ): string {
		$contents = file_get_contents( self::ROOT . '/' . $file );
		$this->assertIsString( $contents );
		$this->assertSame( 1, preg_match( $pattern, $contents, $matches ), "Missing {$pattern} in {$file}" );

		return trim( $matches[1] );
	}
}
