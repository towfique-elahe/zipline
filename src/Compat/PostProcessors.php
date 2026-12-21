<?php
/**
 * Runs every post-processor.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs Elementor, WooCommerce and page-cache post-processing after an
 * import, a pull or a rollback. One failing never stops the others, nor the
 * job: it is logged as a warning, since the site has already moved.
 */
final class PostProcessors {

	/**
	 * Every post-processor, in order.
	 *
	 * @return list<PostProcessor>
	 */
	public static function all(): array {
		return array( new Elementor(), new WooCommerce(), new PageCaches() );
	}

	/**
	 * Runs them all.
	 *
	 * @param Context     $context    What changed.
	 * @param Logger|null $log        Log (null: nothing is logged).
	 * @param array|null  $processors Post-processors (default: all()).
	 * @phpstan-param list<PostProcessor>|null $processors
	 */
	public static function run( Context $context, ?Logger $log, ?array $processors = null ): void {
		$log = $log ?? new Logger( '' );

		foreach ( $processors ?? self::all() as $processor ) {
			try {
				$processor->run( $context, $log );
			} catch ( \Throwable $e ) {
				$log->warning(
					sprintf(
						/* translators: 1: plugin name, such as Elementor, 2: what went wrong. */
						__( '%1$s: tidying up after the move did not finish (%2$s). The site works, but check that plugin’s pages.', 'zipline' ),
						$processor->name(),
						rtrim( $e->getMessage(), '.' )
					)
				);
			}
		}
	}
}
