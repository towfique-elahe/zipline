<?php
/**
 * Development tool: checks that a database import reproduced the source exactly.
 *
 * Run on the destination right after `wp zipline import`, before visiting the
 * site (page loads change options such as cron):
 *
 *     wp eval-file wp-content/plugins/zipline/bin/verify-migration.php <source-dump.sql>
 *
 * The expected state is the source dump with the same transformations the
 * import applies: table prefix renamed, the prefix inside user_roles and user
 * meta keys renamed, and the source URL and paths replaced (GUIDs excluded).
 * Every row of every table is compared. Numbers are compared as numbers,
 * since SQLite and MySQL print decimals differently. zipline_* options are
 * skipped (the destination keeps its own), and so are options WordPress
 * rebuilds on every load: transients, cron, rewrite_rules, elementor_log.
 *
 * Also checks that no old URL is left, every serialized value still
 * unserializes, Elementor JSON still parses, and administrators kept their role.
 *
 * Requires the plugin's dev dependencies (composer install).
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

// phpcs:disable -- Development tool, run through `wp eval-file` only; not shipped.

use Zipline\Database\Importer;
use Zipline\Database\RowEscaper;
use Zipline\Database\SqlStatementReader;
use Zipline\Replace\ReplacePairs;
use Zipline\Replace\SerializedReplacer;
use Zipline\Tests\Support\SqlInsert;

// A development tool: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

global $wpdb;

$dump = $args[0] ?? '';
if ( '' === $dump || ! is_readable( $dump ) ) {
	WP_CLI::error( 'Usage: wp eval-file bin/verify-migration.php <source-dump.sql>' );
}

$header      = Importer::read_header( $dump );
$src_prefix  = $header['Table prefix'] ?? 'wp_';
$dest_prefix = $wpdb->prefix;
$old_home    = $header['Home URL'] ?? '';
$uploads     = wp_upload_dir( null, false );
$paths       = array();
if ( isset( $header['Path'] ) ) {
	$paths[] = array( $header['Path'], ABSPATH );
}
if ( isset( $header['Uploads path'] ) ) {
	$paths[] = array( $header['Uploads path'], $uploads['basedir'] );
}
$replacer = new SerializedReplacer(
	ReplacePairs::build( array( array( $old_home, home_url() ), array( $header['Site URL'] ?? $old_home, site_url() ) ), $paths )
);

// 1. Expected rows: the source dump, transformed like the import.
$expected = array();
$columns  = array();
$reader   = new SqlStatementReader( $dump );
for ( $sql = $reader->next(); null !== $sql; $sql = $reader->next() ) {
	if ( ! str_starts_with( $sql, 'INSERT INTO' ) ) {
		continue;
	}
	$insert = SqlInsert::parse( $sql );
	$table  = $insert['table'];
	$final  = str_starts_with( $table, $src_prefix ) ? $dest_prefix . substr( $table, strlen( $src_prefix ) ) : $table;

	$columns[ $final ] = $insert['columns'];
	foreach ( $insert['rows'] as $row ) {
		$row = array_combine( $insert['columns'], $row );
		foreach ( $row as $column => $value ) {
			if ( null !== $value && 'guid' !== $column ) {
				$row[ $column ] = $replacer->replace( $value );
			}
		}
		if ( str_ends_with( $final, 'options' ) && $src_prefix . 'user_roles' === $row['option_name'] ) {
			$row['option_name'] = $dest_prefix . 'user_roles';
		}
		if ( str_ends_with( $final, 'usermeta' ) && str_starts_with( (string) $row['meta_key'], $src_prefix ) ) {
			$row['meta_key'] = $dest_prefix . substr( (string) $row['meta_key'], strlen( $src_prefix ) );
		}
		$expected[ $final ][] = $row;
	}
}

// Tables created with no rows still need comparing (they must exist and be empty).
$reader = new SqlStatementReader( $dump );
for ( $sql = $reader->next(); null !== $sql; $sql = $reader->next() ) {
	if ( 1 === preg_match( '/^CREATE TABLE `([^`]+)`/', $sql, $m ) ) {
		$final              = str_starts_with( $m[1], $src_prefix ) ? $dest_prefix . substr( $m[1], strlen( $src_prefix ) ) : $m[1];
		$expected[ $final ] = $expected[ $final ] ?? array();
	}
}

$normalize = static function ( array $row, array $numeric ): string {
	foreach ( $row as $column => $value ) {
		if ( null !== $value && isset( $numeric[ $column ] ) && is_numeric( $value ) ) {
			$row[ $column ] = rtrim( rtrim( number_format( (float) $value, 8, '.', '' ), '0' ), '.' );
		}
	}
	return serialize( $row );
};

// 2. Compare with the live tables.
$report = array();
$total  = 0;
foreach ( $expected as $table => $rows ) {
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( null === $exists ) {
		$report[] = "MISSING TABLE {$table}";
		continue;
	}

	$numeric = array();
	foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ) as $field ) {
		if ( 'text' !== RowEscaper::kind_for_type( $field['Type'] ) ) {
			$numeric[ $field['Field'] ] = true;
		}
	}

	$cols   = $columns[ $table ] ?? array_keys( $numeric );
	$select = $cols ? implode( ', ', array_map( array( RowEscaper::class, 'identifier' ), $cols ) ) : '*';
	$actual = $wpdb->get_results( "SELECT {$select} FROM `{$table}`", ARRAY_A );

	// Zipline's own options come from the destination; the rest are rebuilt by WordPress
	// and plugins on every load (the import also clears rewrite_rules on purpose).
	$skip = static fn( array $row ): bool => isset( $row['option_name'] )
		&& 1 === preg_match( '/^(zipline_|_transient_|_site_transient_|rewrite_rules$|cron$|elementor_log$)/', (string) $row['option_name'] );
	$want = array_map( fn( $r ) => $normalize( $r, $numeric ), array_values( array_filter( $rows, fn( $r ) => ! $skip( $r ) ) ) );
	$have = array_map( fn( $r ) => $normalize( $r, $numeric ), array_values( array_filter( $actual, fn( $r ) => ! $skip( $r ) ) ) );
	sort( $want );
	sort( $have );
	$total += count( $want );

	if ( $want !== $have ) {
		$missing  = array_diff( $want, $have );
		$extra    = array_diff( $have, $want );
		$sample   = static function ( array $set ): string {
			$rows = array_map( static fn( string $row ): array => (array) unserialize( $row ), $set );
			// Options and meta are easier to read by name.
			$names = array_filter( array_map( static fn( array $row ): ?string => $row['option_name'] ?? $row['meta_key'] ?? null, $rows ) );
			return $names ? implode( ', ', array_unique( $names ) ) : substr( (string) json_encode( reset( $rows ) ), 0, 160 );
		};
		$report[] = sprintf( 'DIFF %s: %d expected, %d found; %d missing, %d unexpected. Missing e.g. %s | Unexpected e.g. %s', $table, count( $want ), count( $have ), count( $missing ), count( $extra ), $missing ? $sample( $missing ) : '-', $extra ? $sample( $extra ) : '-' );
	}
}

// 3. Leftover URLs, serialized and JSON validity, roles.
$old_host  = (string) wp_parse_url( $old_home, PHP_URL_HOST ) . ( wp_parse_url( $old_home, PHP_URL_PORT ) ? ':' . wp_parse_url( $old_home, PHP_URL_PORT ) : '' );
$leftover  = array();
$broken    = 0;
$bad_json  = 0;
foreach ( array_keys( $expected ) as $table ) {
	foreach ( $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ) as $field ) {
		if ( ! preg_match( '/char|text/i', $field['Type'] ) || 'guid' === $field['Field'] ) {
			continue;
		}
		foreach ( $wpdb->get_col( "SELECT `{$field['Field']}` FROM `{$table}`" ) as $value ) {
			if ( null === $value ) {
				continue;
			}
			if ( '' !== $old_host && str_contains( $value, $old_host ) ) {
				$leftover[ "{$table}.{$field['Field']}" ] = ( $leftover[ "{$table}.{$field['Field']}" ] ?? 0 ) + 1;
			}
			if ( is_serialized( $value ) && false === @unserialize( $value, array( 'allowed_classes' => false ) ) && 'b:0;' !== $value ) {
				++$broken;
			}
			if ( str_starts_with( $value, '[{"id":' ) && null === json_decode( $value ) ) {
				++$bad_json;
			}
		}
	}
}

$admins = get_users( array( 'role' => 'administrator', 'fields' => array( 'user_login' ) ) );

WP_CLI::log( sprintf( 'Compared %d rows in %d tables against the source dump.', $total, count( $expected ) ) );
WP_CLI::log( sprintf( 'Old host "%s" left outside guid: %s', $old_host, $leftover ? json_encode( $leftover ) : 'none' ) );
WP_CLI::log( sprintf( 'Broken serialized values: %d. Invalid Elementor JSON: %d.', $broken, $bad_json ) );
WP_CLI::log( sprintf( 'home=%s siteurl=%s administrators=%s', get_option( 'home' ), get_option( 'siteurl' ), implode( ',', wp_list_pluck( $admins, 'user_login' ) ) ) );

foreach ( $report as $line ) {
	WP_CLI::warning( $line );
}

if ( $report || $leftover || $broken || $bad_json || ! $admins ) {
	WP_CLI::error( 'Verification found differences.' );
}

WP_CLI::success( 'Every row matches the source.' );
