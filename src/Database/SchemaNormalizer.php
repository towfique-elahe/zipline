<?php
/**
 * Rewrites CREATE TABLE statements so they work on the destination engine.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Database;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Makes a CREATE TABLE from any source (MySQL, MariaDB, or the MySQL-on-SQLite
 * driver's SHOW CREATE TABLE) safe for a given target engine and version.
 *
 * For MySQL and MariaDB targets:
 * - table options are rebuilt from a whitelist: ENGINE=InnoDB, the
 *   AUTO_INCREMENT counter (so IDs of deleted rows are not handed out again),
 *   charset, collation, comment and ROW_FORMAT=DYNAMIC; partitions,
 *   tablespaces and similar server-specific options are dropped;
 * - collations the target lacks are mapped (utf8mb4_0900_* on MySQL 5.7 and
 *   MariaDB, utf8mb4_uca1400_* on MySQL and old MariaDB, utf8mb3_* names);
 * - on servers limited to 767-byte index keys (MySQL < 5.7.7, MariaDB < 10.2.2),
 *   over-long index parts get a prefix length, such as (191) for utf8mb4;
 * - TEXT/BLOB literal defaults are removed where the server rejects them
 *   (MySQL < 8.0.13, MariaDB < 10.2.1).
 *
 * For SQLite targets, FULLTEXT and SPATIAL indexes and foreign keys are dropped,
 * since the SQLite driver cannot create them.
 */
final class SchemaNormalizer {

	private const COMPACT_KEY_PART_BYTES = 767;

	private const TEXT_TYPES = array( 'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'json', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection' );

	private const STRING_TYPES = array( 'char', 'varchar', 'binary', 'varbinary', 'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob' );

	private const QUOTED_LITERAL = "'(?:[^'\\\\]|\\\\.|'')*'";

	/**
	 * Normalizes one CREATE TABLE statement for a target engine.
	 *
	 * @param string $create_table CREATE TABLE statement, with or without a trailing semicolon.
	 * @param Engine $target       The destination's engine and version.
	 * @throws \InvalidArgumentException When the statement is not a CREATE TABLE.
	 */
	public static function normalize( string $create_table, Engine $target ): NormalizedTable {
		$table    = self::split( rtrim( trim( $create_table ), ';' ) );
		$name     = $table['name'];
		$warnings = array();
		$charset  = self::table_option( $table['options'], '(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)' ) ?? 'utf8mb4';
		$columns  = array();
		$keys     = array();
		$output   = array();

		foreach ( $table['definitions'] as $definition ) {
			if ( str_starts_with( $definition, '`' ) ) {
				$column                     = self::normalize_column( $definition, $name, $charset, $target, $warnings );
				$columns[ $column['name'] ] = $column;
				$output[]                   = $column['sql'];
			} else {
				$keys[] = $definition;
			}
		}

		foreach ( $keys as $key ) {
			$normalized = self::normalize_key( $key, $name, $columns, $target, $warnings );

			if ( null !== $normalized ) {
				$output[] = $normalized;
			}
		}

		$sql = sprintf(
			"CREATE TABLE %s (\n  %s\n) %s",
			RowEscaper::identifier( $name ),
			implode( ",\n  ", $output ),
			self::table_options( $table['options'], $name, $target, $warnings )
		);

		return new NormalizedTable( $name, $sql, array_values( array_unique( $warnings ) ) );
	}

	/**
	 * Maps a collation to one the target supports.
	 *
	 * @param string $collation Collation name.
	 * @param Engine $target    Destination engine.
	 */
	public static function map_collation( string $collation, Engine $target ): string {
		$collation = strtolower( $collation );

		if ( $target->is_sqlite() ) {
			return $collation;
		}

		if ( str_starts_with( $collation, 'utf8mb3_' ) ) {
			$collation = 'utf8_' . substr( $collation, 8 );
		}

		$is_mariadb  = Engine::MARIADB === $target->type;
		$version     = $target->version;
		$lacks_0900  = $is_mariadb || self::older_than( $version, '8.0.0' );
		$lacks_uca14 = ! $is_mariadb || self::older_than( $version, '10.10.1' );
		$unsupported = ( $lacks_0900 && str_contains( $collation, '_0900_' ) )
			|| ( $lacks_uca14 && str_contains( $collation, '_uca1400_' ) );

		if ( ! $unsupported ) {
			return $collation;
		}

		$charset = (string) strstr( $collation, '_', true );
		$suffix  = ! $is_mariadb && self::older_than( $version, '5.6.0' ) ? '_unicode_ci' : '_unicode_520_ci';

		return $charset . $suffix;
	}

	/**
	 * Maps a character set name to one every target understands.
	 *
	 * @param string $charset Character set name.
	 * @param Engine $target  Destination engine.
	 */
	public static function map_charset( string $charset, Engine $target ): string {
		$charset = strtolower( $charset );

		return ! $target->is_sqlite() && 'utf8mb3' === $charset ? 'utf8' : $charset;
	}

	/**
	 * Splits a CREATE TABLE into its name, definitions and trailing table options.
	 *
	 * @param string $sql CREATE TABLE statement.
	 * @return array{name: string, definitions: list<string>, options: string}
	 * @throws \InvalidArgumentException When the statement cannot be parsed.
	 */
	private static function split( string $sql ): array {
		$pattern = '/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)\s*\(/i';

		if ( 1 !== preg_match( $pattern, $sql, $matches ) ) {
			throw new \InvalidArgumentException( __( 'Not a CREATE TABLE statement.', 'zipline' ) );
		}

		$name        = str_starts_with( $matches[1], '`' ) ? str_replace( '``', '`', substr( $matches[1], 1, -1 ) ) : $matches[1];
		$length      = strlen( $sql );
		$depth       = 1;
		$quote       = '';
		$current     = '';
		$definitions = array();

		for ( $i = strlen( $matches[0] ); $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '' !== $quote ) {
				$current .= $char;

				if ( '\\' === $char && '`' !== $quote && $i + 1 < $length ) {
					$current .= $sql[ ++$i ];
				} elseif ( $char === $quote ) {
					if ( $i + 1 < $length && $sql[ $i + 1 ] === $quote ) {
						$current .= $sql[ ++$i ];
					} else {
						$quote = '';
					}
				}
				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote    = $char;
				$current .= $char;
			} elseif ( '(' === $char ) {
				++$depth;
				$current .= $char;
			} elseif ( ')' === $char ) {
				--$depth;

				if ( 0 === $depth ) {
					$definitions[] = trim( $current );

					return array(
						'name'        => $name,
						'definitions' => array_values( array_filter( $definitions, static fn( string $d ): bool => '' !== $d ) ),
						'options'     => trim( substr( $sql, $i + 1 ) ),
					);
				}

				$current .= $char;
			} elseif ( ',' === $char && 1 === $depth ) {
				$definitions[] = trim( $current );
				$current       = '';
			} else {
				$current .= $char;
			}
		}

		throw new \InvalidArgumentException(
			sprintf(
				/* translators: %s: database table name. */
				__( 'Unbalanced parentheses in CREATE TABLE %s.', 'zipline' ),
				$name
			)
		);
	}

	/**
	 * Normalizes a column definition and records its type for index checks.
	 *
	 * @param string   $definition    Column definition.
	 * @param string   $table         Table name, for warnings.
	 * @param string   $table_charset Table's default character set.
	 * @param Engine   $target        Destination engine.
	 * @param string[] $warnings      Collected warnings.
	 * @return array{name: string, type: string, length: int, charset: string, sql: string}
	 */
	private static function normalize_column( string $definition, string $table, string $table_charset, Engine $target, array &$warnings ): array {
		preg_match( '/^`((?:[^`]|``)+)`\s+([A-Za-z]+)\s*(?:\(\s*(\d+)[^)]*\))?/', $definition, $matches );

		$name    = str_replace( '``', '`', $matches[1] ?? '' );
		$type    = strtolower( $matches[2] ?? '' );
		$length  = isset( $matches[3] ) ? (int) $matches[3] : 0;
		$charset = self::table_option( $definition, '(?:CHARACTER\s+SET|CHARSET)' ) ?? $table_charset;
		$sql     = self::map_charsets_and_collations( $definition, $table, $target, $warnings );

		if ( in_array( $type, self::TEXT_TYPES, true ) && self::rejects_text_defaults( $target ) ) {
			$stripped = (string) preg_replace( '/\s+DEFAULT\s+(?!NULL\b)(' . self::QUOTED_LITERAL . '|[^\s,]+)/i', '', $sql, 1, $count );

			if ( $count > 0 ) {
				$sql        = $stripped;
				$warnings[] = sprintf(
					/* translators: 1: database table name, 2: column name, 3: database product, such as MySQL, 4: its version, 5: column type, such as TEXT. */
					__( '%1$s.%2$s: removed a default value, which %3$s %4$s does not allow on %5$s columns.', 'zipline' ),
					$table,
					$name,
					$target->name(),
					$target->version,
					strtoupper( $type )
				);
			}
		}

		return array(
			'name'    => $name,
			'type'    => $type,
			'length'  => $length,
			'charset' => strtolower( $charset ),
			'sql'     => $sql,
		);
	}

	/**
	 * Normalizes an index or constraint, or returns null to drop it.
	 *
	 * @param string                                                                                      $definition Index or constraint definition.
	 * @param string                                                                                      $table      Table name, for warnings.
	 * @param array<string, array{name: string, type: string, length: int, charset: string, sql: string}> $columns    Columns by name.
	 * @param Engine                                                                                      $target     Destination engine.
	 * @param string[]                                                                                    $warnings   Collected warnings.
	 */
	private static function normalize_key( string $definition, string $table, array $columns, Engine $target, array &$warnings ): ?string {
		$kind = strtoupper( (string) strtok( $definition, " \t\n(" ) );

		if ( $target->is_sqlite() ) {
			if ( 'FULLTEXT' === $kind || 'SPATIAL' === $kind ) {
				$warnings[] = sprintf(
					/* translators: 1: database table name, 2: index type, FULLTEXT or SPATIAL. */
					__( '%1$s: dropped a %2$s index, which SQLite does not support. Searches still work, just without that index.', 'zipline' ),
					$table,
					$kind
				);
				return null;
			}
		}

		// Foreign keys are dropped on every engine. On MySQL their names are
		// unique per database, so the staged copy would clash with the live
		// table's, and they follow a table when it is renamed, so the swap
		// would leave live tables pointing at the backups.
		if ( 1 === preg_match( '/\bFOREIGN\s+KEY\b/i', $definition ) ) {
			$warnings[] = sprintf(
				/* translators: %s: database table name. */
				__( '%s: dropped a foreign key. The rows are all there; the database just no longer checks the link between the tables.', 'zipline' ),
				$table
			);
			return null;
		}

		if ( ! in_array( $kind, array( 'PRIMARY', 'UNIQUE', 'KEY', 'INDEX' ), true ) || ! self::has_compact_key_limit( $target ) ) {
			return $definition;
		}

		$open = strpos( $definition, '(' );
		if ( false === $open ) {
			return $definition;
		}

		$close = self::matching_paren( $definition, $open );
		if ( null === $close ) {
			return $definition;
		}

		$parts     = self::split_top_level( substr( $definition, $open + 1, $close - $open - 1 ) );
		$shortened = false;

		foreach ( $parts as $index => $part ) {
			if ( 1 !== preg_match( '/^`((?:[^`]|``)+)`\s*(?:\(\s*(\d+)\s*\))?\s*(ASC|DESC)?$/i', $part, $matches ) ) {
				continue;
			}

			$column = $columns[ str_replace( '``', '`', $matches[1] ) ] ?? null;
			if ( null === $column || ! in_array( $column['type'], self::STRING_TYPES, true ) ) {
				continue;
			}

			$bytes_per_char = in_array( $column['type'], array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob' ), true )
				? 1
				: self::bytes_per_char( $column['charset'] );
			$chars          = isset( $matches[2] ) && '' !== $matches[2] ? (int) $matches[2] : $column['length'];

			if ( $chars * $bytes_per_char <= self::COMPACT_KEY_PART_BYTES ) {
				continue;
			}

			$prefix          = intdiv( self::COMPACT_KEY_PART_BYTES, $bytes_per_char );
			$order           = isset( $matches[3] ) ? ' ' . strtoupper( $matches[3] ) : ''; // A trailing unmatched group is absent, never ''.
			$parts[ $index ] = sprintf( '`%s`(%d)%s', $matches[1], $prefix, $order );
			$shortened       = true;

			if ( 'PRIMARY' === $kind || 'UNIQUE' === $kind ) {
				$warnings[] = sprintf(
					/* translators: 1: database table name, 2: column name, 3: number of characters, 4: database product, such as MySQL, 5: its version. */
					__( '%1$s: the unique index on %2$s now compares only the first %3$d characters, the most %4$s %5$s allows.', 'zipline' ),
					$table,
					$column['name'],
					$prefix,
					$target->name(),
					$target->version
				);
			}
		}

		if ( ! $shortened ) {
			return $definition;
		}

		$warnings[] = sprintf(
			/* translators: 1: database table name, 2: database product, such as MySQL, 3: its version. */
			__( '%1$s: shortened index prefixes to fit the 767-byte key limit of %2$s %3$s.', 'zipline' ),
			$table,
			$target->name(),
			$target->version
		);

		return substr( $definition, 0, $open + 1 ) . implode( ', ', $parts ) . substr( $definition, $close );
	}

	/**
	 * Rebuilds the table options from a whitelist.
	 *
	 * @param string   $options  Original options after the closing parenthesis.
	 * @param string   $table    Table name, for warnings.
	 * @param Engine   $target   Destination engine.
	 * @param string[] $warnings Collected warnings.
	 */
	private static function table_options( string $options, string $table, Engine $target, array &$warnings ): string {
		$engine    = self::table_option( $options, 'ENGINE' );
		$charset   = self::table_option( $options, '(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)' );
		$collation = self::table_option( $options, '(?:DEFAULT\s+)?COLLATE' );
		$output    = array( 'ENGINE=InnoDB' );

		if ( 1 === preg_match( '/\bAUTO_INCREMENT\s*=\s*(\d+)/i', $options, $matches ) ) {
			$output[] = 'AUTO_INCREMENT=' . $matches[1];
		}

		if ( null !== $engine && 'innodb' !== strtolower( $engine ) && ! $target->is_sqlite() ) {
			$warnings[] = sprintf(
				/* translators: 1: database table name, 2: storage engine name, such as MyISAM. */
				__( '%1$s: converted from ENGINE=%2$s to InnoDB.', 'zipline' ),
				$table,
				$engine
			);
		}

		if ( 1 === preg_match( '/\bPARTITION\s+BY\b/i', $options ) ) {
			$warnings[] = sprintf(
				/* translators: %s: database table name. */
				__( '%s: removed table partitioning; the data is kept in one partition.', 'zipline' ),
				$table
			);
		}

		if ( null !== $charset ) {
			$output[] = 'DEFAULT CHARSET=' . self::map_charset( $charset, $target );
		}

		if ( null !== $collation ) {
			$mapped = self::map_collation( $collation, $target );

			if ( strtolower( $collation ) !== $mapped && ! str_starts_with( strtolower( $collation ), 'utf8mb3_' ) ) {
				$warnings[] = sprintf(
					/* translators: 1: database table name, 2: collation name, 3: database product, such as MySQL, 4: its version, 5: collation used instead. */
					__( '%1$s: collation %2$s is not available on %3$s %4$s; using %5$s.', 'zipline' ),
					$table,
					strtolower( $collation ),
					$target->name(),
					$target->version,
					$mapped
				);
			}

			$output[] = 'COLLATE=' . $mapped;
		}

		if ( 1 === preg_match( '/\bCOMMENT\s*=?\s*(' . self::QUOTED_LITERAL . ')/i', $options, $matches ) ) {
			$output[] = 'COMMENT=' . $matches[1];
		}

		if ( ! $target->is_sqlite() ) {
			$output[] = 'ROW_FORMAT=DYNAMIC';
		}

		return implode( ' ', $output );
	}

	/**
	 * Maps every CHARACTER SET and COLLATE clause in a column definition.
	 *
	 * @param string   $definition Column definition.
	 * @param string   $table      Table name, for warnings.
	 * @param Engine   $target     Destination engine.
	 * @param string[] $warnings   Collected warnings.
	 */
	private static function map_charsets_and_collations( string $definition, string $table, Engine $target, array &$warnings ): string {
		$definition = (string) preg_replace_callback(
			'/\b(CHARACTER\s+SET|CHARSET)(\s*=\s*|\s+)([A-Za-z0-9_]+)/i',
			static fn( array $m ): string => $m[1] . $m[2] . self::map_charset( $m[3], $target ),
			$definition
		);

		return (string) preg_replace_callback(
			'/\b(COLLATE)(\s*=\s*|\s+)([A-Za-z0-9_]+)/i',
			static function ( array $m ) use ( $table, $target, &$warnings ): string {
				$mapped = self::map_collation( $m[3], $target );

				if ( strtolower( $m[3] ) !== $mapped && ! str_starts_with( strtolower( $m[3] ), 'utf8mb3_' ) ) {
					$warnings[] = sprintf(
						/* translators: 1: database table name, 2: collation name, 3: database product, such as MySQL, 4: its version, 5: collation used instead. */
						__( '%1$s: collation %2$s is not available on %3$s %4$s; using %5$s.', 'zipline' ),
						$table,
						strtolower( $m[3] ),
						$target->name(),
						$target->version,
						$mapped
					);
				}

				return $m[1] . $m[2] . $mapped;
			},
			$definition
		);
	}

	/**
	 * Value of a table or column option such as ENGINE=InnoDB or CHARSET utf8mb4.
	 *
	 * @param string $text Options text.
	 * @param string $name Regex for the option name.
	 */
	private static function table_option( string $text, string $name ): ?string {
		return 1 === preg_match( '/\b' . $name . '\s*=?\s*([A-Za-z0-9_]+)/i', $text, $matches ) ? $matches[1] : null;
	}

	/**
	 * Whether the target limits index key parts to 767 bytes (COMPACT row format, no large prefix).
	 *
	 * @param Engine $target Destination engine.
	 */
	private static function has_compact_key_limit( Engine $target ): bool {
		return match ( $target->type ) {
			Engine::MYSQL   => self::older_than( $target->version, '5.7.7' ),
			Engine::MARIADB => self::older_than( $target->version, '10.2.2' ),
			default         => false,
		};
	}

	/**
	 * Whether the target rejects literal defaults on TEXT, BLOB, JSON and GEOMETRY columns.
	 *
	 * @param Engine $target Destination engine.
	 */
	private static function rejects_text_defaults( Engine $target ): bool {
		return match ( $target->type ) {
			Engine::MYSQL   => self::older_than( $target->version, '8.0.13' ),
			Engine::MARIADB => self::older_than( $target->version, '10.2.1' ),
			default         => false,
		};
	}

	/**
	 * Whether a known version is older than another; unknown versions count as current.
	 *
	 * @param string $version Version to test; '' when unknown.
	 * @param string $than    Version to compare with.
	 */
	private static function older_than( string $version, string $than ): bool {
		return '' !== $version && version_compare( $version, $than, '<' );
	}

	/**
	 * Maximum bytes one character takes in a character set.
	 *
	 * @param string $charset Character set name.
	 */
	private static function bytes_per_char( string $charset ): int {
		return match ( strtolower( $charset ) ) {
			'utf8mb4', 'utf16', 'utf16le', 'utf32' => 4,
			'utf8', 'utf8mb3'                      => 3,
			'ucs2', 'gbk', 'big5', 'sjis', 'euckr' => 2,
			default                                => 1,
		};
	}

	/**
	 * Position of the parenthesis closing the one at $open, ignoring quoted text.
	 *
	 * @param string $text Text.
	 * @param int    $open Position of "(".
	 */
	private static function matching_paren( string $text, int $open ): ?int {
		$depth  = 0;
		$quote  = '';
		$length = strlen( $text );

		for ( $i = $open; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( '' !== $quote ) {
				if ( $char === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && 0 === --$depth ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Splits a comma-separated list at the top nesting level.
	 *
	 * @param string $text List text.
	 * @return list<string>
	 */
	private static function split_top_level( string $text ): array {
		$parts   = array();
		$depth   = 0;
		$quote   = '';
		$current = '';
		$length  = strlen( $text );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( '' !== $quote ) {
				$current .= $char;
				if ( $char === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				--$depth;
			} elseif ( ',' === $char && 0 === $depth ) {
				$parts[] = trim( $current );
				$current = '';
				continue;
			}

			$current .= $char;
		}

		$parts[] = trim( $current );

		return $parts;
	}
}
