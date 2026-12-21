<?php
/**
 * Ticks a job whose step kills PHP, in a process of its own (see JobsTest).
 *
 * Usage: php crash-worker.php <jobs folder> <job ID> <memory|time|sleep>
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

use Zipline\Jobs\JobStore;
use Zipline\Jobs\Lock;
use Zipline\Jobs\Runner;
use Zipline\Tests\Support\HogStep;

// A development tool: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require dirname( __DIR__ ) . '/bootstrap.php';

[ , $zipline_dir, $zipline_id, $zipline_mode ] = array_map( 'strval', (array) $_SERVER['argv'] );

( new Runner( new JobStore( $zipline_dir ), array( 'hog' => new HogStep( 'hog', $zipline_mode ) ), new Lock( $zipline_dir . '/.lock' ), 0.0 ) )
	->tick( $zipline_id, microtime( true ) + 60 );
