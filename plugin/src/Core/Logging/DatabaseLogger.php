<?php
/**
 * Diagnostic entries in the diagnostic_log table (AIW-501).
 *
 * @package Aiw
 */

namespace Aiw\Core\Logging;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Stores redacted entries. When the table cannot take one, it goes to the PHP error log instead.
 * Nothing is thrown, and the caller's last query error and insert id are left as they were.
 */
final class DatabaseLogger implements Logger {

	/**
	 * How long an entry is kept (architecture, personal data table). The purge is AIW-505.
	 */
	private const KEEP_SECONDS = 1209600;

	/**
	 * Set while writing, so that something logging from a query filter cannot recurse.
	 *
	 * @var bool
	 */
	private $writing = false;

	/**
	 * Creates the logger.
	 *
	 * @param Redactor $redactor Applied to everything stored.
	 * @param Logger   $fallback Used when an entry cannot be stored.
	 * @param bool     $debug    Whether debug entries are stored.
	 */
	public function __construct(
		private readonly Redactor $redactor,
		private readonly Logger $fallback,
		private readonly bool $debug = false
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
		if ( 'debug' === $level && ! $this->debug ) {
			return;
		}

		try {
			if ( ! $this->writing && $this->store( $level, $channel, $message, $context ) ) {
				return;
			}
		} catch ( Throwable $error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// The fallback below is the report.
		}

		$this->fallback->log( $level, $channel, $message, $context );
	}

	/**
	 * Inserts the row.
	 *
	 * @param string               $level   Level.
	 * @param string               $channel Component.
	 * @param string               $message What happened.
	 * @param array<string, mixed> $context Details.
	 * @return bool Whether it was stored.
	 */
	private function store( string $level, string $channel, string $message, array $context ): bool {
		global $wpdb;

		$now = time();

		// The redactor cuts by bytes, which can split a character; the database refuses that.
		$message = wp_check_invalid_utf8( (string) $this->redactor->redact( $message ), true );
		$json    = $context
			? json_encode( $this->redactor->redact( $context ), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Keeps what it can.
			: false;

		// Before init, asking would settle who the user is before sign-in plugins have run.
		$user = did_action( 'init' ) ? get_current_user_id() : 0;

		$last_error    = $wpdb->last_error;
		$insert_id     = $wpdb->insert_id;
		$quiet         = $wpdb->suppress_errors( true );
		$this->writing = true;

		try {
			return 1 === $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'aiw_diagnostic_log',
				array(
					'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
					'user_id'    => $user > 0 ? $user : null,
					'level'      => in_array( $level, array( 'debug', 'info', 'warning', 'error' ), true ) ? $level : 'error',
					'channel'    => substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $channel ) ), 0, 40 ),
					'message'    => $message,
					'context'    => false === $json ? null : $json,
					'expires_at' => gmdate( 'Y-m-d H:i:s', $now + self::KEEP_SECONDS ),
				)
			);
		} finally {
			$this->writing    = false;
			$wpdb->last_error = $last_error;
			$wpdb->insert_id  = $insert_id;
			$wpdb->suppress_errors( $quiet );
		}
	}
}
