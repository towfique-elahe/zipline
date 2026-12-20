<?php
/**
 * Marks a step after which the current request must stop.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Once a step like this finishes, the runner ends the tick even if time is
 * left. Swapping tables replaces the database under the running request:
 * its loaded options, object cache and current user all describe the old
 * site, so the steps after it start in a fresh request that loads the new one.
 */
interface EndsRequest extends StepInterface {}
