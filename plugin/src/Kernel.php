<?php
/**
 * Plugin kernel.
 *
 * @package Aiw
 */

namespace Aiw;

use Aiw\Contracts\Container;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Skills\NullSkillResolver;

defined( 'ABSPATH' ) || exit;

/**
 * The composition root: the one place that knows which implementation serves each contract.
 */
final class Kernel {

	/**
	 * Whether start() has run in this request.
	 *
	 * @var bool
	 */
	private static $started = false;

	/**
	 * Built at plugins_loaded.
	 *
	 * @var ServiceContainer|null
	 */
	private static $container = null;

	/**
	 * Starts the plugin once per request.
	 *
	 * @return void
	 */
	public static function start(): void {
		if ( self::$started ) {
			return;
		}

		self::$started = true;

		// Activation loads the plugin after plugins_loaded has already fired.
		if ( did_action( 'plugins_loaded' ) ) {
			self::boot();
			return;
		}

		add_action( 'plugins_loaded', array( self::class, 'boot' ), 10 );
	}

	/**
	 * Builds the container and binds core services.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( null !== self::$container ) {
			return;
		}

		self::$container = new ServiceContainer();
		self::$container->bindCore(
			SkillResolver::class,
			static function (): SkillResolver {
				return new NullSkillResolver();
			}
		);
	}

	/**
	 * Whether the kernel has started.
	 *
	 * @return bool
	 */
	public static function is_started(): bool {
		return self::$started;
	}

	/**
	 * The container, once built.
	 *
	 * @return Container|null Null before plugins_loaded.
	 */
	public static function container(): ?Container {
		return self::$container;
	}
}
