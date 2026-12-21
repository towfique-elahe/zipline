<?php
/**
 * Summarizes a request log written by request-log.php.
 *
 * Usage: php tests/perf/summarize.php wp-content/cache/zipline-perf-requests.jsonl [since-unix-time]
 *
 * Prints, per kind of request: how many, how many failed, the slowest and
 * the 95th percentile in seconds, and the highest peak memory.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

// A development tool: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$zipline_file  = $argv[1] ?? '';
$zipline_since = (int) ( $argv[2] ?? 0 );

if ( ! is_file( $zipline_file ) ) {
	fwrite( STDERR, "Usage: php summarize.php <requests.jsonl> [since]\n" );
	exit( 1 );
}

$zipline_groups = array();

foreach ( (array) file( $zipline_file ) as $zipline_line ) {
	$zipline_entry = json_decode( (string) $zipline_line, true );

	if ( ! is_array( $zipline_entry ) || (int) $zipline_entry['at'] < $zipline_since ) {
		continue;
	}

	// "jobs/import-20261220-1a2b3c/tick?seconds=5" becomes "POST jobs/{id}/tick".
	$zipline_route = (string) preg_replace( array( '/\?.*$/', '/[a-z]+-\d{8}-[a-f0-9]{6}/', '/uploads\/[a-f0-9]{16}/', '/archives\/[^\/]+\.zipline/' ), array( '', '{id}', 'uploads/{id}', 'archives/{name}' ), (string) $zipline_entry['route'] );
	$zipline_key   = $zipline_entry['method'] . ' ' . $zipline_route;

	$zipline_groups[ $zipline_key ][] = $zipline_entry;
}

printf( "%-34s %6s %7s %9s %9s %9s\n", 'request', 'count', 'failed', 'max s', 'p95 s', 'peak MB' );

foreach ( $zipline_groups as $zipline_key => $zipline_entries ) {
	$zipline_seconds = array_column( $zipline_entries, 'seconds' );
	sort( $zipline_seconds );
	$zipline_failed = count( array_filter( $zipline_entries, static fn( array $e ): bool => 'died' === $e['status'] || (int) $e['status'] >= 500 ) );

	printf(
		"%-34s %6d %7d %9.2f %9.2f %9.1f\n",
		$zipline_key,
		count( $zipline_entries ),
		$zipline_failed,
		end( $zipline_seconds ),
		$zipline_seconds[ (int) floor( 0.95 * ( count( $zipline_seconds ) - 1 ) ) ],
		max( array_column( $zipline_entries, 'peak_mb' ) )
	);
}

$zipline_first = reset( $zipline_groups );
if ( false !== $zipline_first ) {
	printf( "\nLimits: memory_limit %s, max_execution_time %d s\n", $zipline_first[0]['limit'], $zipline_first[0]['max_time'] );
}
