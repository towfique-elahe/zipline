<?php
/**
 * What a step reports after a slice of work.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the step finished, how far it got, and what to tell the user.
 */
final class StepResult {

	/**
	 * Creates the result.
	 *
	 * @param bool   $done     Whether the step has finished.
	 * @param float  $progress Share of the step done, 0 to 1.
	 * @param string $message  What is happening, for people (such as "Exporting wp_posts").
	 */
	public function __construct(
		public readonly bool $done,
		public readonly float $progress,
		public readonly string $message
	) {}

	/**
	 * A finished step.
	 *
	 * @param string $message Summary.
	 */
	public static function done( string $message ): self {
		return new self( true, 1.0, $message );
	}

	/**
	 * A step with more to do.
	 *
	 * @param float  $progress Share done.
	 * @param string $message  What is happening.
	 */
	public static function more( float $progress, string $message ): self {
		return new self( false, $progress, $message );
	}
}
