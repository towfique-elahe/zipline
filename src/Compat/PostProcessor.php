<?php
/**
 * Something to set right after a site's database and files change.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * A plugin's (or a kind of plugin's) tidy-up after an import, pull or
 * rollback: generated files and caches that still describe the old site,
 * queues locked by the old server, and settings worth a warning.
 *
 * It runs in the request after the table swap, so the plugins loaded are the
 * new site's. It must not fail: anything it cannot do is logged as a warning.
 */
interface PostProcessor {

	/**
	 * What it looks after, for the log ("Elementor").
	 */
	public function name(): string;

	/**
	 * Tidies up.
	 *
	 * @param Context $context What changed.
	 * @param Logger  $log     Log for what was done and what to check.
	 */
	public function run( Context $context, Logger $log ): void;
}
