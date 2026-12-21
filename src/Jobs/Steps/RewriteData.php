<?php
/**
 * Import step 4: rename the table prefix in data and replace URLs and paths.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Jobs\Steps;

use Zipline\Database\Importer;
use Zipline\Database\PrefixRewriter;
use Zipline\Database\Target\Targets;
use Zipline\Jobs\FatalStepException;
use Zipline\Jobs\Job;
use Zipline\Jobs\StepResult;
use Zipline\Replace\ReplacePairs;
use Zipline\Replace\TableReplacer;
use Zipline\Support\Logger;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text, never HTML: REST answers carry them as JSON,
// the admin app shows them as text, and WP-CLI prints them. Escaping would corrupt them.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Runs PrefixRewriter once, then TableReplacer over the temporary tables,
 * replacing the source's URLs and paths (from the manifest) with this site's.
 *
 * @phpstan-import-type Cursor from Importer as ImportCursor
 * @phpstan-import-type Cursor from TableReplacer as ReplaceCursor
 */
final class RewriteData extends AbstractStep {

	public const NAME = 'rewrite';

	/**
	 * Step name.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Rewrites until done or the deadline.
	 *
	 * @param Job    $job      Job.
	 * @param float  $deadline Deadline.
	 * @param Logger $log      Log.
	 * @throws FatalStepException When the import has not run.
	 */
	public function run( Job $job, float $deadline, Logger $log ): StepResult {
		$target = Targets::current();
		$import = $job->state( ImportDatabase::NAME );
		$state  = $job->state( self::NAME );

		if ( null === $import ) {
			throw new FatalStepException( __( 'The database has not been imported for this job.', 'zipline' ) );
		}

		/**
		 * Importer cursor.
		 *
		 * @phpstan-var ImportCursor $import
		 */
		if ( null === $state ) {
			$renamed = PrefixRewriter::for_import( $import, $target );

			if ( $renamed['options'] + $renamed['usermeta'] > 0 ) {
				$log->info(
					sprintf(
						/* translators: 1: number of options, 2: number of user settings. */
						__( 'Renamed the table prefix in %1$d option(s) and %2$d user setting(s).', 'zipline' ),
						$renamed['options'],
						$renamed['usermeta']
					)
				);
			}

			$pairs = self::pairs( ValidateArchive::manifest( $job ) );
			$state = array( 'replace' => TableReplacer::for_import( $import, $target, $pairs, (bool) $job->option( 'replace_guids', false ) ) );

			$log->info(
				sprintf(
					/* translators: %d: number of patterns. */
					_n( 'Replacing %d URL and path pattern.', 'Replacing %d URL and path patterns.', count( $pairs ), 'zipline' ),
					count( $pairs )
				)
			);
			$job->set_state( self::NAME, $state );

			return StepResult::more( 0.0, __( 'Updating URLs and paths', 'zipline' ) );
		}

		/**
		 * Replacer cursor saved by an earlier slice.
		 *
		 * @phpstan-var ReplaceCursor $replace
		 */
		$replace          = $state['replace'];
		$replace          = TableReplacer::step( $replace, $target, $deadline, $job->pace() );
		$state['replace'] = $replace;
		$job->set_state( self::NAME, $state );

		if ( ! $replace['done'] ) {
			return StepResult::more(
				TableReplacer::progress( $replace ),
				sprintf(
					/* translators: %d: percentage done. */
					__( 'Updating URLs and paths: %d%%', 'zipline' ),
					(int) floor( TableReplacer::progress( $replace ) * 100 )
				)
			);
		}

		foreach ( $replace['warnings'] as $warning ) {
			$log->warning( $warning );
		}

		if ( $replace['skipped_serialized'] > 0 ) {
			$log->warning(
				sprintf(
					/* translators: %s: number of stored values. */
					_n( '%s stored value was already damaged serialized data and was left unchanged.', '%s stored values were already damaged serialized data and were left unchanged.', (int) $replace['skipped_serialized'], 'zipline' ),
					number_format_i18n( (int) $replace['skipped_serialized'] )
				)
			);
		}

		$rows = (int) array_sum( $replace['rows_changed'] );

		return StepResult::done(
			sprintf(
				/* translators: %s: number of rows. */
				_n( 'Updated %s row for this site’s URL and folders.', 'Updated %s rows for this site’s URL and folders.', $rows, 'zipline' ),
				number_format_i18n( $rows )
			)
		);
	}

	/**
	 * Search/replace pairs from the source (manifest) to this site.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, string>
	 */
	public static function pairs( array $manifest ): array {
		$site    = (array) ( $manifest['site'] ?? array() );
		$uploads = wp_upload_dir( null, false );
		$home    = (string) ( $site['home'] ?? '' );

		return ReplacePairs::build(
			array(
				array( $home, home_url() ),
				array( (string) ( $site['siteurl'] ?? $home ), site_url() ),
			),
			array(
				array( (string) ( $site['path'] ?? '' ), ABSPATH ),
				array( (string) ( $site['uploads_path'] ?? '' ), (string) $uploads['basedir'] ),
			)
		);
	}

	/**
	 * The replacements an import makes, for people: the source's address and
	 * folders and what each becomes here. ReplacePairs adds the http/https,
	 * www, JSON-escaped and URL-encoded forms of each on top.
	 *
	 * @param array<string, mixed> $manifest Archive manifest.
	 * @return list<array{kind: string, from: string, to: string}>
	 */
	public static function preview( array $manifest ): array {
		$site    = (array) ( $manifest['site'] ?? array() );
		$uploads = wp_upload_dir( null, false );
		$home    = (string) ( $site['home'] ?? '' );
		$rows    = array(
			array( 'url', $home, home_url() ),
			array( 'url', (string) ( $site['siteurl'] ?? $home ), site_url() ),
			array( 'path', (string) ( $site['path'] ?? '' ), ABSPATH ),
			array( 'path', (string) ( $site['uploads_path'] ?? '' ), (string) $uploads['basedir'] ),
		);
		$preview = array();

		foreach ( $rows as [ $kind, $from, $to ] ) {
			$from = untrailingslashit( $from );
			$to   = untrailingslashit( $to );

			if ( '' === $from || $from === $to || in_array( $from, array_column( $preview, 'from' ), true ) ) {
				continue;
			}

			$preview[] = array(
				'kind' => $kind,
				'from' => $from,
				'to'   => $to,
			);
		}

		return $preview;
	}
}
