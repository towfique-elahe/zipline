<?php
/**
 * An archive cannot be deleted while a job uses it.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by Archives::delete() when the job in progress reads or writes the archive.
 */
final class ArchiveInUseException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string $job ID of the job using the archive.
	 */
	public function __construct( public readonly string $job ) {
		parent::__construct(
			sprintf(
				/* translators: %s: job ID. */
				__( 'Job %s is using this archive. Let it finish, or cancel it, first.', 'zipline' ),
				$job
			)
		);
	}
}
