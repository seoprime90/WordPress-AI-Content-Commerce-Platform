<?php
/**
 * Diagnostic logging.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Diagnostic logging. Everything written is redacted first.
 */
interface Logger {

	/**
	 * Writes one entry. Never throws.
	 *
	 * @param string               $level   "debug", "info", "warning" or "error".
	 * @param string               $channel Component, for example "jobs".
	 * @param string               $message What happened.
	 * @param array<string, mixed> $context Details.
	 * @return void
	 */
	public function log( string $level, string $channel, string $message, array $context = array() ): void;
}
