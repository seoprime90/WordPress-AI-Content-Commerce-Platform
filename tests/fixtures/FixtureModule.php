<?php
/**
 * A module that only records what the registry did with it. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures;

use Aiw\Contracts\Container;
use Aiw\Contracts\Modules\Context;
use Aiw\Contracts\Modules\Module;
use Aiw\Contracts\Modules\ProvidesData;
use Aiw\Contracts\Modules\ProvidesRoutes;
use Aiw\Contracts\Modules\ProvidesScreens;
use Aiw\Contracts\Modules\ProvidesSkillResolver;
use Aiw\Contracts\Modules\Requirements;
use Aiw\Contracts\Skills\SkillResolver;
use RuntimeException;
use stdClass;

/**
 * Configurable fixture module.
 */
final class FixtureModule implements Module, ProvidesData, ProvidesSkillResolver, ProvidesScreens, ProvidesRoutes {

	/**
	 * Admin screens every fixture offers.
	 *
	 * @var mixed[]
	 */
	public static $screens = array();

	/**
	 * Routes every fixture offers.
	 *
	 * @var mixed[]
	 */
	public static $routes = array();

	/**
	 * Personal data handlers every fixture offers; a test sets and clears them.
	 *
	 * @var mixed[]
	 */
	public static $handlers = array();

	/**
	 * Purge targets every fixture offers.
	 *
	 * @var mixed[]
	 */
	public static $targets = array();

	/**
	 * The resolver every fixture offers.
	 *
	 * @var SkillResolver|null
	 */
	public static $resolver = null;

	/**
	 * Steps taken by every fixture, in order.
	 *
	 * @var string[]
	 */
	public static $calls = array();

	/**
	 * Creates a fixture.
	 *
	 * @param string                  $id           Module id.
	 * @param Requirements|null       $requirements What it needs.
	 * @param string                  $throws_in    "register", "boot", "requirements", "capabilities" or empty.
	 * @param int                     $api_version  Module API version.
	 * @param array<string, string[]> $capabilities Declared capabilities.
	 * @param mixed[]                 $migrations   Schema steps.
	 */
	public function __construct(
		private readonly string $id = 'fixture',
		private readonly ?Requirements $requirements = null,
		private readonly string $throws_in = '',
		private readonly int $api_version = 1,
		private readonly array $capabilities = array(),
		private readonly array $migrations = array()
	) {
	}

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Module API version.
	 *
	 * @return int
	 */
	public function apiVersion(): int {
		return $this->api_version;
	}

	/**
	 * What it needs.
	 *
	 * @return Requirements
	 */
	public function requirements(): Requirements {
		$this->maybe_throw( 'requirements' );

		return $this->requirements ?? new Requirements();
	}

	/**
	 * Binds one service.
	 *
	 * @param Container $services The container.
	 * @return void
	 */
	public function register( Container $services ): void {
		$this->maybe_throw( 'register' );
		self::$calls[] = 'register ' . $this->id;

		if ( ! $services->has( 'fixture.' . $this->id ) ) {
			$services->bind(
				'fixture.' . $this->id,
				static function () {
					return new stdClass();
				}
			);
		}
	}

	/**
	 * Records the boot.
	 *
	 * @param Context $context Boot context.
	 * @return void
	 */
	public function boot( Context $context ): void {
		$this->maybe_throw( 'boot' );
		$context->services->get( 'fixture.' . $this->id );
		self::$calls[] = 'boot ' . $this->id;
	}

	/**
	 * As configured. "capabilities" can also be told to throw.
	 *
	 * @return array<string, string[]>
	 */
	public function capabilities(): array {
		$this->maybe_throw( 'capabilities' );

		return $this->capabilities;
	}

	/**
	 * As configured.
	 *
	 * @return mixed[]
	 */
	public function migrations(): array {
		return $this->migrations;
	}

	/**
	 * As set. "data" can be told to throw.
	 *
	 * @return mixed[]
	 */
	public function personal_data_handlers(): array {
		$this->maybe_throw( 'data' );

		return self::$handlers;
	}

	/**
	 * As set.
	 *
	 * @return mixed[]
	 */
	public function purge_targets(): array {
		$this->maybe_throw( 'data' );

		return self::$targets;
	}

	/**
	 * As set.
	 *
	 * @return SkillResolver|null
	 */
	public function skill_resolver(): ?SkillResolver {
		return self::$resolver;
	}

	/**
	 * As set.
	 *
	 * @return mixed[]
	 */
	public function screens(): array {
		return self::$screens;
	}

	/**
	 * As set.
	 *
	 * @return mixed[]
	 */
	public function routes(): array {
		return self::$routes;
	}

	/**
	 * Throws when asked to fail at this step.
	 *
	 * @param string $step Current step.
	 * @return void
	 * @throws RuntimeException When configured to.
	 */
	private function maybe_throw( string $step ): void {
		if ( $step === $this->throws_in ) {
			throw new RuntimeException( 'canary-secret-must-not-appear' );
		}
	}
}
