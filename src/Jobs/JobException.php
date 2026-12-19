<?php
/**
 * Error raised by the job system.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * A job cannot be created, loaded, saved or run.
 */
class JobException extends \RuntimeException {}
