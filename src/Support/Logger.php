<?php
/**
 * A job's plain-text log.
 *
 * @package Zipline
 * @author  Towfique Elahe <https://towfiqueelahe.com>
 */

declare( strict_types=1 );

namespace Zipline\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Appends timestamped lines such as
 * "2026-12-20 01:02:03 UTC  INFO     Exported 59 tables".
 *
 * Lines are appended with an exclusive lock, so a log stays readable even if
 * two requests write at once.
 */
final class Logger {

	public const INFO    = 'INFO';
	public const WARNING = 'WARNING';
	public const ERROR   = 'ERROR';

	/**
	 * Creates the logger.
	 *
	 * @param string $file Log file; '' to discard messages.
	 */
	public function __construct( private readonly string $file ) {}

	/**
	 * Logs progress.
	 *
	 * @param string $message Message.
	 */
	public function info( string $message ): void {
		$this->write( self::INFO, $message );
	}

	/**
	 * Logs something the user should know about.
	 *
	 * @param string $message Message.
	 */
	public function warning( string $message ): void {
		$this->write( self::WARNING, $message );
	}

	/**
	 * Logs a failure.
	 *
	 * @param string $message Message.
	 */
	public function error( string $message ): void {
		$this->write( self::ERROR, $message );
	}

	/**
	 * The last lines of the log.
	 *
	 * @param int $count Lines to return.
	 * @return list<string>
	 */
	public function tail( int $count = 200 ): array {
		if ( '' === $this->file || ! is_readable( $this->file ) ) {
			return array();
		}

		$lines = file( $this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		return false === $lines ? array() : array_slice( $lines, -$count );
	}

	/**
	 * The last lines of the log, split into time, level and message.
	 *
	 * @param int $count Lines to return.
	 * @return list<array{time: int|null, level: string, message: string}>
	 */
	public function entries( int $count = 200 ): array {
		$entries = array();

		foreach ( $this->tail( $count ) as $line ) {
			if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) UTC\s+([A-Z]+)\s+(.*)$/', $line, $match ) ) {
				$time      = strtotime( $match[1] . ' UTC' );
				$entries[] = array(
					'time'    => false === $time ? null : $time,
					'level'   => strtolower( $match[2] ),
					'message' => $match[3],
				);
			} else {
				$entries[] = array(
					'time'    => null,
					'level'   => 'info',
					'message' => $line,
				);
			}
		}

		return $entries;
	}

	/**
	 * Appends one line.
	 *
	 * @param string $level   Level.
	 * @param string $message Message; newlines are flattened.
	 */
	private function write( string $level, string $message ): void {
		if ( '' === $this->file ) {
			return;
		}

		$line = sprintf( "%s UTC  %-8s %s\n", gmdate( 'Y-m-d H:i:s' ), $level, str_replace( array( "\r", "\n" ), ' ', $message ) );

		file_put_contents( $this->file, $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private storage folder.
	}
}
