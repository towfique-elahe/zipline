<?php
/**
 * Picks the import target for this site's database.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database\Target;

use Zipline\Database\Engine;
use Zipline\Database\EngineDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Factory for TargetInterface implementations.
 */
final class Targets {

	/**
	 * The target for this site's own database.
	 */
	public static function current(): TargetInterface {
		return self::for_engine( EngineDetector::detect() );
	}

	/**
	 * The target class for an engine.
	 *
	 * @param Engine $engine Destination engine.
	 */
	public static function for_engine( Engine $engine ): TargetInterface {
		return $engine->is_sqlite() ? new SqliteTarget( $engine ) : new MySqlTarget( $engine );
	}
}
