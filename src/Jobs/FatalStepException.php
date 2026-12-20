<?php
/**
 * A step failure that trying again cannot fix.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by a step when the job cannot go on as things stand: a multisite
 * network, too little disk space, an archive that is missing or describes
 * no site. The runner fails the job at once instead of retrying, and the
 * message is shown to the user as the reason.
 */
final class FatalStepException extends \RuntimeException {}
