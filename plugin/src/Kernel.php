<?php
/**
 * Plugin kernel.
 *
 * @package Aiw
 */

namespace Aiw;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the startup order. Core services are added by later tasks.
 */
final class Kernel {

	/**
	 * Whether start() has run in this request.
	 *
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Starts the plugin once per request.
	 *
	 * @return void
	 */
	public static function start(): void {
		self::$started = true;
	}

	/**
	 * Whether the kernel has started.
	 *
	 * @return bool
	 */
	public static function is_started(): bool {
		return self::$started;
	}
}
