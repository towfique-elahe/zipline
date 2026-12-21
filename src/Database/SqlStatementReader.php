<?php
/**
 * Streams SQL statements out of a dump file, resumable by byte offset.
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

// Archives, SQL dumps and logs of several gigabytes are streamed in chunks at byte
// offsets, which WP_Filesystem cannot do. Only Zipline's storage folder and the
// site's own folders are touched.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread

/**
 * Reads one statement at a time from a MySQL-dialect SQL file of any size.
 *
 * The file is read in chunks, so memory stays at roughly one chunk plus the
 * largest statement. After each statement, offset() gives the byte position
 * to resume from in a later request.
 *
 * Understands what Zipline's exporter and common dumps contain:
 * - 'single' and "double" quoted strings, with backslash escapes and doubled quotes;
 * - `backtick` identifiers, with doubled backticks;
 * - comments: "-- " and "#" to end of line, and block comments, which are dropped;
 * - executable comments such as "/*!40101 SET NAMES utf8mb4 *\/", which are kept;
 * - a final statement without a semicolon.
 *
 * It does not support DELIMITER (stored routines and triggers), which Zipline
 * does not export.
 */
final class SqlStatementReader {

	public const DEFAULT_CHUNK_BYTES = 1048576;

	public const DEFAULT_MAX_STATEMENT_BYTES = 134217728;

	private const NORMAL        = 0;
	private const QUOTED        = 1;
	private const LINE_COMMENT  = 2;
	private const BLOCK_COMMENT = 3;

	/**
	 * Open file handle.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Bytes read from the file and not yet consumed.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * File offset of $buffer[0].
	 *
	 * @var int
	 */
	private int $buffer_start;

	/**
	 * Read position inside $buffer.
	 *
	 * @var int
	 */
	private int $pos = 0;

	/**
	 * Whether the end of the file has been reached.
	 *
	 * @var bool
	 */
	private bool $eof = false;

	/**
	 * File offset just after the last statement returned.
	 *
	 * @var int
	 */
	private int $offset;

	/**
	 * Opens a dump file at a statement boundary.
	 *
	 * @param string $path                Absolute path of the SQL file.
	 * @param int    $offset              Byte offset to start at: 0, or a value offset() returned earlier.
	 * @param int    $chunk_bytes         How many bytes to read at a time.
	 * @param int    $max_statement_bytes Largest statement accepted; protects memory from a malformed file.
	 * @throws SqlReaderException When the file cannot be opened or the offset is invalid.
	 */
	public function __construct(
		string $path,
		int $offset = 0,
		private readonly int $chunk_bytes = self::DEFAULT_CHUNK_BYTES,
		private readonly int $max_statement_bytes = self::DEFAULT_MAX_STATEMENT_BYTES
	) {
		if ( $chunk_bytes < 1 || $offset < 0 ) {
			throw new SqlReaderException( __( 'Chunk size must be positive and the offset not negative.', 'zipline' ), $offset );
		}

		$handle = is_readable( $path ) ? fopen( $path, 'rb' ) : false;

		if ( false === $handle ) {
			throw new SqlReaderException(
				sprintf(
					/* translators: %s: file path. */
					__( 'Cannot open SQL file %s.', 'zipline' ),
					$path
				),
				$offset
			);
		}

		if ( 0 !== fseek( $handle, $offset ) ) {
			fclose( $handle );
			throw new SqlReaderException( __( 'Cannot seek to the resume offset.', 'zipline' ), $offset );
		}

		$this->handle       = $handle;
		$this->buffer_start = $offset;
		$this->offset       = $offset;

		if ( 0 === $offset ) {
			$this->skip_byte_order_mark();
		}
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * Byte offset just after the last statement returned; pass it to a new reader to resume.
	 */
	public function offset(): int {
		return $this->offset;
	}

	/**
	 * The next statement, trimmed and without its semicolon, or null at the end of the file.
	 *
	 * @throws SqlReaderException On an unterminated string or comment, or an oversized statement.
	 */
	public function next(): ?string {
		$statement = '';
		$state     = self::NORMAL;
		$quote     = '';
		$keep      = false;

		while ( true ) {
			if ( $this->pos >= strlen( $this->buffer ) && ! $this->fill() ) {
				break;
			}

			if ( strlen( $statement ) > $this->max_statement_bytes ) {
				throw new SqlReaderException( __( 'A statement is larger than the allowed maximum.', 'zipline' ), $this->offset );
			}

			if ( self::NORMAL === $state ) {
				$length     = strcspn( $this->buffer, "'\"`;-#/", $this->pos );
				$statement .= substr( $this->buffer, $this->pos, $length );
				$this->pos += $length;

				if ( $this->pos >= strlen( $this->buffer ) ) {
					continue;
				}

				$char = $this->buffer[ $this->pos ];

				if ( ';' === $char ) {
					++$this->pos;
					$statement = trim( $statement );

					if ( '' === $statement ) {
						continue;
					}

					$this->offset = $this->buffer_start + $this->pos;

					return $statement;
				}

				if ( "'" === $char || '"' === $char || '`' === $char ) {
					$statement .= $char;
					$quote      = $char;
					$state      = self::QUOTED;
					++$this->pos;
					continue;
				}

				if ( '#' === $char ) {
					$state = self::LINE_COMMENT;
					++$this->pos;
					continue;
				}

				$this->ensure( 3 );
				$next  = $this->buffer[ $this->pos + 1 ] ?? '';
				$third = $this->buffer[ $this->pos + 2 ] ?? '';

				// MySQL only treats "--" as a comment when whitespace (or the end) follows.
				if ( '-' === $char && '-' === $next && ( '' === $third || ctype_space( $third ) ) ) {
					$state      = self::LINE_COMMENT;
					$this->pos += 2;
					continue;
				}

				if ( '/' === $char && '*' === $next ) {
					$keep       = '!' === $third;
					$state      = self::BLOCK_COMMENT;
					$statement .= $keep ? '/*' : ' ';
					$this->pos += 2;
					continue;
				}

				$statement .= $char;
				++$this->pos;
				continue;
			}

			if ( self::QUOTED === $state ) {
				$specials   = '`' === $quote ? '`' : $quote . '\\';
				$length     = strcspn( $this->buffer, $specials, $this->pos );
				$statement .= substr( $this->buffer, $this->pos, $length );
				$this->pos += $length;

				if ( $this->pos >= strlen( $this->buffer ) ) {
					continue;
				}

				$this->ensure( 2 );
				$char = $this->buffer[ $this->pos ];
				$next = $this->buffer[ $this->pos + 1 ] ?? '';

				if ( '\\' === $char ) {
					if ( '' === $next ) {
						break;
					}
					$statement .= $char . $next;
					$this->pos += 2;
					continue;
				}

				if ( $next === $quote ) {
					$statement .= $char . $next;
					$this->pos += 2;
					continue;
				}

				$statement .= $char;
				$state      = self::NORMAL;
				++$this->pos;
				continue;
			}

			if ( self::LINE_COMMENT === $state ) {
				$end = strpos( $this->buffer, "\n", $this->pos );

				if ( false === $end ) {
					$this->pos = strlen( $this->buffer );
					continue;
				}

				$statement .= "\n";
				$this->pos  = $end + 1;
				$state      = self::NORMAL;
				continue;
			}

			// Block comment: look for "*/", which may straddle two chunks.
			$end = strpos( $this->buffer, '*/', $this->pos );

			if ( false === $end ) {
				$keep_tail = str_ends_with( $this->buffer, '*' ) ? 1 : 0;
				$stop      = strlen( $this->buffer ) - $keep_tail;

				if ( $keep ) {
					$statement .= substr( $this->buffer, $this->pos, $stop - $this->pos );
				}

				$this->pos = $stop;

				if ( $keep_tail && ! $this->fill() ) {
					break;
				}
				continue;
			}

			if ( $keep ) {
				$statement .= substr( $this->buffer, $this->pos, $end + 2 - $this->pos );
			}

			$this->pos = $end + 2;
			$state     = self::NORMAL;
		}

		if ( self::QUOTED === $state ) {
			throw new SqlReaderException( __( 'The file ends inside a quoted string.', 'zipline' ), $this->offset );
		}

		if ( self::BLOCK_COMMENT === $state ) {
			throw new SqlReaderException( __( 'The file ends inside a /* comment */.', 'zipline' ), $this->offset );
		}

		$statement = trim( $statement );

		if ( '' === $statement ) {
			return null;
		}

		$this->offset = $this->buffer_start + $this->pos;

		return $statement;
	}

	/**
	 * Reads the next chunk, dropping the part of the buffer already consumed.
	 *
	 * @return bool False at the end of the file.
	 */
	private function fill(): bool {
		if ( $this->eof ) {
			return false;
		}

		$data = fread( $this->handle, $this->chunk_bytes );

		if ( false === $data || '' === $data ) {
			$this->eof = feof( $this->handle ) || false === $data;
			return false;
		}

		$this->buffer        = substr( $this->buffer, $this->pos ) . $data;
		$this->buffer_start += $this->pos;
		$this->pos           = 0;

		return true;
	}

	/**
	 * Makes at least $bytes bytes available from the read position, unless the file ends first.
	 *
	 * @param int $bytes Bytes needed.
	 */
	private function ensure( int $bytes ): void {
		$available = strlen( $this->buffer ) - $this->pos;

		while ( $available < $bytes ) {
			if ( ! $this->fill() ) {
				return;
			}
			$available = strlen( $this->buffer ) - $this->pos;
		}
	}

	/**
	 * Skips a UTF-8 byte order mark at the start of the file.
	 */
	private function skip_byte_order_mark(): void {
		$this->ensure( 3 );

		if ( str_starts_with( $this->buffer, "\xEF\xBB\xBF" ) ) {
			$this->pos = 3;
		}
	}
}
