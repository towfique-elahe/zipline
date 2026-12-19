<?php
/**
 * Raised when another request holds the job lock.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Another request is working on jobs right now; try again shortly.
 */
final class JobBusyException extends JobException {}
