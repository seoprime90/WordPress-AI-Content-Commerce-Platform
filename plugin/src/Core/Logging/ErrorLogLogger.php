<?php
/**
 * Logging that needs no database.
 *
 * @package Aiw
 */

namespace Aiw\Core\Logging;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Writes redacted lines to the PHP error log. It works before any table exists, so migrations can use
 * it. Table storage comes with AIW-501.
 */
final class ErrorLogLogger implements Logger {

	/**
	 * Creates a logger.
	 *
	 * @param Redactor     $redactor Applied to everything written.
	 * @param bool         $debug    Whether debug entries are written.
	 * @param Closure|null $write    Receives each line; error_log() when null.
	 */
	public function __construct(
		private readonly Redactor $redactor,
		private readonly bool $debug = false,
		private readonly ?Closure $write = null
	) {
	}

	/**
	 * Writes one entry.
	 *
	 * @param string               $level   "debug", "info", "warning" or "error"; anything else counts as "error".
	 * @param string               $channel Component.
	 * @param string               $message What happened.
	 * @param array<string, mixed> $context Details.
	 * @return void
	 */
	public function log( string $level, string $channel, string $message, array $context = array() ): void {
		try {
			if ( 'debug' === $level && ! $this->debug ) {
				return;
			}

			$level   = in_array( $level, array( 'debug', 'info', 'warning', 'error' ), true ) ? $level : 'error';
			$channel = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $channel ) );
			// One entry is one line, so text cannot fake another entry.
			$line = 'aiw-platform.' . $channel . '.' . $level . ': '
				. preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $this->redactor->redact( $message ) );

			if ( $context ) {
				$line .= ' ' . json_encode( $this->redactor->redact( $context ), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must work without WordPress functions.
			}

			$this->write( $line );
		} catch ( Throwable $error ) {
			// Nothing from the failed entry is repeated.
			$this->write( 'aiw-platform: a log entry could not be written' );
		}
	}

	/**
	 * Sends one line out. Failures are ignored: logging must not break the caller.
	 *
	 * @param string $line Redacted line.
	 * @return void
	 */
	private function write( string $line ): void {
		try {
			if ( null === $this->write ) {
				error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			} else {
				( $this->write )( $line );
			}
		} catch ( Throwable $error ) {
			return;
		}
	}
}
