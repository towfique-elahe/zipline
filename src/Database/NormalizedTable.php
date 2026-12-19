<?php
/**
 * A CREATE TABLE statement made safe for a target engine.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Result of SchemaNormalizer::normalize().
 */
final class NormalizedTable {

	/**
	 * Creates the result.
	 *
	 * @param string   $name     Table name, unquoted.
	 * @param string   $sql      CREATE TABLE statement, without a trailing semicolon.
	 * @param string[] $warnings What had to change in a way the user should know about.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $sql,
		public readonly array $warnings = array()
	) {}
}
