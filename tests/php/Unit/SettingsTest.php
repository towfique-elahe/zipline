<?php
/**
 * Tests for settings and the clean-ups they drive.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Zipline\Jobs\JobStore;
use Zipline\Support\Limits;
use Zipline\Support\Settings;

/**
 * Settings.
 */
final class SettingsTest extends TestCase {

	/**
	 * Missing, out-of-range and wrongly typed values fall back or are clamped.
	 */
	public function test_clean(): void {
		$this->assertSame( Settings::DEFAULTS, Settings::clean( array() ) );

		$clean = Settings::clean(
			array(
				'slice_seconds'   => 2,
				'upload_chunk_mb' => '16',
				'keep_jobs_days'  => 99999,
				'keep_backups'    => 'many',
				'exclude'         => array( ' *.mp4 ', '', '*.mp4', 'wp-content/cache/', 42, str_repeat( 'x', 501 ) ),
				'unknown'         => true,
			)
		);

		$this->assertSame(
			array(
				'slice_seconds'   => 5,
				'upload_chunk_mb' => 16,
				'exclude'         => array( '*.mp4', 'wp-content/cache/' ),
				'keep_jobs_days'  => 3650,
				'keep_backups'    => 0,
			),
			$clean
		);
	}

	/**
	 * A lower slice_seconds shortens every slice; it never lengthens one.
	 */
	public function test_slice_seconds_shorten_slices(): void {
		$this->assertSame( 1008.0, Limits::deadline( 1000.0, '0', 8.0 ) );
		$this->assertSame( 1005.0, Limits::deadline( 1000.0, '10', 8.0 ), 'Half of max_execution_time still wins when lower.' );
		$this->assertSame( 1020.0, Limits::deadline( 1000.0, '0', 60.0 ) );
	}

	/**
	 * Finished jobs older than the setting go; running and recent ones stay.
	 */
	public function test_prunes_old_jobs(): void {
		$dir   = sys_get_temp_dir() . '/zipline-prune-' . bin2hex( random_bytes( 4 ) );
		$store = new JobStore( $dir );
		mkdir( $dir, 0755, true );

		[ $old ] = $store->create( 'export', array( 'scan' ) );
		$old->cancel();
		$store->save( $old );
		[ $recent ] = $store->create( 'export', array( 'scan' ) );
		$recent->cancel();
		$store->save( $recent );
		[ $running ] = $store->create( 'export', array( 'scan' ) );

		$later = time() + 31 * 86400;

		$this->assertSame( 0, $store->prune( 0, $later ), '0 keeps every job.' );
		$this->assertSame( 2, $store->prune( 30, $later ) );
		$this->assertSame( array( $running->id() ), array_map( static fn( $job ): string => $job->id(), $store->all() ) );

		$store->delete( $running->id() );
		rmdir( $dir );
	}
}
