<?php
/**
 * What the export's preflight records about wp-config.php.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Jobs\Steps\Preflight;

/**
 * Preflight::custom_constants().
 */
final class PreflightTest extends TestCase {

	/**
	 * Only names of non-standard constants are recorded; values (secrets) never are.
	 */
	public function test_custom_constants(): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'zipline-config-' );
		file_put_contents(
			$file,
			"<?php\ndefine( 'DB_PASSWORD', 'hunter2' );\ndefine('AUTH_KEY','x');\ndefine( \"WP_MEMORY_LIMIT\", '512M' );\n"
			. "define( 'DISALLOW_FILE_EDIT', true );\n// define( 'NOT_A_DEFINE_CALL_IN_CODE' )\ndefine( 'WP_MEMORY_LIMIT', '1G' );\n"
		);

		$constants = Preflight::custom_constants( $file );
		unlink( $file );

		$this->assertSame( array( 'WP_MEMORY_LIMIT', 'DISALLOW_FILE_EDIT', 'NOT_A_DEFINE_CALL_IN_CODE' ), $constants );
		$this->assertNotContains( 'DB_PASSWORD', $constants );
		$this->assertSame( array(), Preflight::custom_constants( '/nonexistent/wp-config.php' ) );
	}
}
