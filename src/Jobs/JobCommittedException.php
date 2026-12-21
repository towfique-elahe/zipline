<?php
/**
 * Thrown when a job is past the point where it can be cancelled.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * The job has begun a step it cannot back out of (see PointOfNoReturn).
 */
final class JobCommittedException extends JobException {}
