<?php
/**
 * What a post-processor works on.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Compat;

use Zipline\Database\RowEscaper;
use Zipline\Database\Target\TargetInterface;

defined( 'ABSPATH' ) || exit;

/**
 * The site as it now is: its database, table prefix and folders, and the
 * address rewrites the import made (empty after a rollback, which changes
 * no addresses).
 */
final class Context {

	/**
	 * Creates the context.
	 *
	 * @param TargetInterface       $db          The site's database.
	 * @param string                $prefix      Table prefix.
	 * @param string                $content_dir wp-content folder.
	 * @param string                $uploads_dir Uploads folder.
	 * @param array<string, string> $pairs       Search => replace pairs the import used.
	 * @param string                $environment wp_get_environment_type() of this site.
	 */
	public function __construct(
		public readonly TargetInterface $db,
		public readonly string $prefix,
		public readonly string $content_dir,
		public readonly string $uploads_dir,
		public readonly array $pairs = array(),
		public readonly string $environment = 'production'
	) {}

	/**
	 * Whether a table (without the prefix) exists.
	 *
	 * @param string $name Table name without the prefix, such as "wc_orders".
	 */
	public function has_table( string $name ): bool {
		return in_array( $this->prefix . $name, $this->db->tables_with_prefix( $this->prefix . $name ), true );
	}

	/**
	 * A table name with the prefix, quoted for SQL.
	 *
	 * @param string $name Table name without the prefix.
	 */
	public function table( string $name ): string {
		return RowEscaper::identifier( $this->prefix . $name );
	}

	/**
	 * An option's raw value, or null.
	 *
	 * @param string $name Option name.
	 */
	public function option( string $name ): ?string {
		return $this->db->value( 'SELECT `option_value` FROM ' . $this->table( 'options' ) . ' WHERE `option_name` = ' . RowEscaper::value( $name ) );
	}
}
