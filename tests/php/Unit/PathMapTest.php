<?php
/**
 * Mapping archive paths to this server's folders.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Filesystem\PathMap;

/**
 * PathMap.
 */
final class PathMapTest extends TestCase {

	/**
	 * The longest matching root wins in both directions, and unknown paths map to nothing.
	 */
	public function test_maps_both_ways(): void {
		$map = new PathMap(
			array(
				array(
					'path' => '/srv/site/content',
					'as'   => 'wp-content',
				),
				array(
					'path' => '/data/media',
					'as'   => 'wp-content/uploads',
				),
			)
		);

		$this->assertSame( '/srv/site/content/plugins/a/a.php', $map->absolute( 'wp-content/plugins/a/a.php' ) );
		$this->assertSame( '/data/media/2026/12/x.jpg', $map->absolute( 'wp-content/uploads/2026/12/x.jpg' ) );
		$this->assertSame( '/srv/site/content/uploads-old/x.jpg', $map->absolute( 'wp-content/uploads-old/x.jpg' ) );
		$this->assertNull( $map->absolute( 'wp-admin/index.php' ) );

		$this->assertSame( 'wp-content/uploads/x.jpg', $map->archive_path( '/data/media/x.jpg' ) );
		$this->assertSame( 'wp-content/themes/t/style.css', $map->archive_path( '/srv/site/content/themes/t/style.css' ) );
		$this->assertNull( $map->archive_path( '/srv/site/wp-config.php' ) );
	}
}
