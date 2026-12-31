<?php
/**
 * The module registry.
 *
 * @package Aiw
 */

namespace Aiw\Core\Modules;

use Aiw\Contracts\Admin\Screen;
use Aiw\Contracts\Container;
use Aiw\Contracts\Modules\Context;
use Aiw\Contracts\Modules\Module;
use Aiw\Contracts\Modules\ModuleRegistry;
use Aiw\Contracts\Modules\ModuleState;
use Aiw\Contracts\Modules\ModuleStatus;
use Aiw\Contracts\Modules\ProvidesData;
use Aiw\Contracts\Modules\ProvidesRoutes;
use Aiw\Contracts\Modules\ProvidesScreens;
use Aiw\Contracts\Modules\ProvidesSkillResolver;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Privacy\PurgeTarget;
use Aiw\Contracts\Rest\Route;
use Aiw\Contracts\Skills\SkillResolver;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Orders modules by what they require, registers them all, then boots them all. A module that cannot
 * run is left out with a reason, together with the modules that require it; the others continue.
 *
 * This is not a sandbox. Modules are ordinary PHP, and hooks or services a module added before it
 * failed stay in place.
 */
final class ModuleRunner implements ModuleRegistry {

	/**
	 * The module API version this core provides.
	 */
	public const API_VERSION = 1;

	// Schema components that are not modules.
	private const RESERVED = array( 'core', 'gateway' );

	/**
	 * Modules by id.
	 *
	 * @var array<string, Module>
	 */
	private $modules = array();

	/**
	 * Ids each module requires.
	 *
	 * @var array<string, string[]>
	 */
	private $requires = array();

	/**
	 * Modules that are out, or active after booting.
	 *
	 * @var array<string, ModuleStatus>
	 */
	private $statuses = array();

	/**
	 * Ids of registered modules, dependencies first.
	 *
	 * @var string[]
	 */
	private $order = array();

	/**
	 * Registrations that were refused outright.
	 *
	 * @var string[]
	 */
	private $rejected = array();

	/**
	 * Whether register_all() has run.
	 *
	 * @var bool
	 */
	private $started = false;

	/**
	 * Whether boot_all() has run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Creates a registry.
	 *
	 * @param Container    $services      Given to modules.
	 * @param Closure      $disabled      Returns the ids the site owner switched off.
	 * @param Closure      $plugin_active Given a plugin file, says whether it is active.
	 * @param string       $wp_version    Running WordPress version.
	 * @param Closure|null $prepare       Given an id and a module, readies what it needs; returns why
	 *                                    it cannot run, or null. Runs before any module registers.
	 */
	public function __construct(
		private readonly Container $services,
		private readonly Closure $disabled,
		private readonly Closure $plugin_active,
		private readonly string $wp_version,
		private readonly ?Closure $prepare = null
	) {
	}

	/**
	 * Adds a module. The first module to use an id keeps it.
	 *
	 * @param Module $module The module.
	 * @return void
	 */
	public function add( Module $module ): void {
		$class = get_class( $module );

		try {
			$id = $module->id();
		} catch ( Throwable $error ) {
			$this->rejected[] = $class . ': ' . self::describe( 'id()', $error );
			return;
		}

		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $id ) ) {
			$this->rejected[] = $class . ': the module id is not valid';
		} elseif ( in_array( $id, self::RESERVED, true ) ) {
			$this->rejected[] = $class . ': the id "' . $id . '" belongs to the platform';
		} elseif ( $this->started ) {
			$this->rejected[] = $class . ': added after modules had started';
		} elseif ( isset( $this->modules[ $id ] ) ) {
			$this->rejected[] = $class . ': the id "' . $id . '" is already used';
		} else {
			$this->modules[ $id ] = $module;
		}
	}

	/**
	 * State of a module.
	 *
	 * @param string $id Module id.
	 * @return ModuleStatus State and reason.
	 */
	public function status( string $id ): ModuleStatus {
		if ( isset( $this->statuses[ $id ] ) ) {
			return $this->statuses[ $id ];
		}

		return new ModuleStatus( ModuleState::Unavailable, isset( $this->modules[ $id ] ) ? 'Not started yet.' : 'Unknown module.' );
	}

	/**
	 * State of every module that was added.
	 *
	 * @return array<string, ModuleStatus> By module id.
	 */
	public function statuses(): array {
		$statuses = array();

		foreach ( array_keys( $this->modules ) as $id ) {
			$statuses[ $id ] = $this->status( $id );
		}

		return $statuses;
	}

	/**
	 * Capabilities declared by the modules that are running.
	 *
	 * @return mixed[] One declaration per module.
	 */
	public function declared_capabilities(): array {
		$declared = array();

		foreach ( $this->statuses as $id => $status ) {
			if ( ModuleState::Active !== $status->state ) {
				continue;
			}

			try {
				$declared[] = $this->modules[ $id ]->capabilities();
			} catch ( Throwable $error ) {
				// The module keeps running; it just adds no capabilities.
				continue;
			}
		}

		return $declared;
	}

	/**
	 * Registrations that were refused, for diagnostics.
	 *
	 * @return string[]
	 */
	public function rejected(): array {
		return $this->rejected;
	}

	/**
	 * Personal data handlers of every module offered, running or not: stored data outlives a switch.
	 *
	 * @return PersonalDataHandler[]
	 */
	public function personal_data_handlers(): array {
		return $this->collect( $this->modules, ProvidesData::class, 'personal_data_handlers', PersonalDataHandler::class );
	}

	/**
	 * Purge targets of every module offered, running or not.
	 *
	 * @return PurgeTarget[]
	 */
	public function purge_targets(): array {
		return $this->collect( $this->modules, ProvidesData::class, 'purge_targets', PurgeTarget::class );
	}

	/**
	 * The Skill resolver of a running module.
	 *
	 * @return SkillResolver|null
	 */
	public function skill_resolver(): ?SkillResolver {
		foreach ( $this->order as $id ) {
			$module = $this->modules[ $id ];

			if ( $module instanceof ProvidesSkillResolver && ModuleState::Active === $this->status( $id )->state ) {
				try {
					return $module->skill_resolver();
				} catch ( Throwable $error ) {
					return null;
				}
			}
		}

		return null;
	}

	/**
	 * Admin screens of running modules.
	 *
	 * @return Screen[]
	 */
	public function screens(): array {
		return $this->collect( $this->running(), ProvidesScreens::class, 'screens', Screen::class );
	}

	/**
	 * REST routes of running modules.
	 *
	 * @return Route[]
	 */
	public function routes(): array {
		return $this->collect( $this->running(), ProvidesRoutes::class, 'routes', Route::class );
	}

	/**
	 * The modules that started, dependencies first.
	 *
	 * @return Module[]
	 */
	private function running(): array {
		$running = array();

		foreach ( $this->order as $id ) {
			if ( ModuleState::Active === $this->status( $id )->state ) {
				$running[] = $this->modules[ $id ];
			}
		}

		return $running;
	}

	/**
	 * What modules hand over, keeping only objects of the expected kind. A module that throws adds
	 * nothing and does not stop the others.
	 *
	 * @param Module[] $modules   Modules to ask.
	 * @param string   $provides  Optional contract that offers the method.
	 * @param string   $method    Its method.
	 * @param string   $type      Expected class of each item.
	 * @return mixed[]
	 */
	private function collect( array $modules, string $provides, string $method, string $type ): array {
		$found = array();

		foreach ( $modules as $module ) {
			if ( ! $module instanceof $provides ) {
				continue;
			}

			try {
				foreach ( $module->$method() as $item ) {
					if ( $item instanceof $type ) {
						$found[] = $item;
					}
				}
			} catch ( Throwable $error ) {
				continue;
			}
		}

		return $found;
	}

	/**
	 * First pass: checks each module and lets it bind its services.
	 *
	 * @return void
	 */
	public function register_all(): void {
		if ( $this->started ) {
			return;
		}

		$this->started = true;
		$disabled      = (array) ( $this->disabled )();

		foreach ( $this->modules as $id => $module ) {
			try {
				$this->check( $id, $module, $disabled );
			} catch ( Throwable $error ) {
				$this->fail( $id, self::describe( 'requirements', $error ) );
			}
		}

		foreach ( array_keys( $this->modules ) as $id ) {
			$this->visit( $id, array() );
		}

		if ( null !== $this->prepare ) {
			foreach ( $this->order as $id ) {
				if ( ! $this->requirements_hold( $id ) ) {
					continue;
				}

				try {
					$reason = ( $this->prepare )( $id, $this->modules[ $id ] );

					if ( null !== $reason ) {
						$this->leave_out( $id, (string) $reason );
					}
				} catch ( Throwable $error ) {
					$this->fail( $id, self::describe( 'preparation', $error ) );
				}
			}
		}

		foreach ( $this->order as $id ) {
			if ( ! $this->requirements_hold( $id ) ) {
				continue;
			}

			try {
				$this->modules[ $id ]->register( $this->services );
			} catch ( Throwable $error ) {
				$this->fail( $id, self::describe( 'register()', $error ) );
			}
		}
	}

	/**
	 * Second pass: boots what registered, dependencies first.
	 *
	 * @return void
	 */
	public function boot_all(): void {
		if ( ! $this->started || $this->booted ) {
			return;
		}

		$this->booted = true;
		$context      = new Context( $this->services );

		foreach ( $this->order as $id ) {
			if ( isset( $this->statuses[ $id ] ) || ! $this->requirements_hold( $id ) ) {
				continue;
			}

			try {
				$this->modules[ $id ]->boot( $context );
				$this->statuses[ $id ] = new ModuleStatus( ModuleState::Active );
			} catch ( Throwable $error ) {
				$this->fail( $id, self::describe( 'boot()', $error ) );
			}
		}
	}

	/**
	 * Applies the checks that do not depend on other modules.
	 *
	 * @param string   $id       Module id.
	 * @param Module   $module   The module.
	 * @param string[] $disabled Switched-off ids.
	 * @return void
	 */
	private function check( string $id, Module $module, array $disabled ): void {
		if ( in_array( $id, $disabled, true ) ) {
			$this->statuses[ $id ] = new ModuleStatus( ModuleState::Disabled, 'Switched off by the site owner.' );
			return;
		}

		if ( self::API_VERSION !== $module->apiVersion() ) {
			$this->leave_out( $id, 'Written for another module API version.' );
			return;
		}

		$requirements = $module->requirements();

		if ( null !== $requirements->wordpress && version_compare( (string) preg_replace( '/-.*$/', '', $this->wp_version ), $requirements->wordpress, '<' ) ) {
			$this->leave_out( $id, 'Requires WordPress ' . $requirements->wordpress . ' or newer.' );
			return;
		}

		foreach ( $requirements->plugins as $plugin ) {
			if ( ! ( $this->plugin_active )( $plugin ) ) {
				$this->leave_out( $id, 'Requires the plugin "' . $plugin . '".' );
				return;
			}
		}

		$this->requires[ $id ] = array_values( $requirements->modules );
	}

	/**
	 * Depth-first ordering. Every member of a cycle fails.
	 *
	 * @param string   $id   Module id.
	 * @param string[] $path Ids that led here.
	 * @return void
	 */
	private function visit( string $id, array $path ): void {
		$start = array_search( $id, $path, true );

		if ( false !== $start ) {
			$cycle = array_slice( $path, (int) $start );
			$text  = 'Dependency cycle: ' . implode( ' -> ', array_merge( $cycle, array( $id ) ) ) . '.';

			foreach ( $cycle as $member ) {
				$this->fail( $member, $text );
			}
			return;
		}

		if ( isset( $this->statuses[ $id ] ) || in_array( $id, $this->order, true ) || ! isset( $this->modules[ $id ] ) ) {
			return;
		}

		$path[] = $id;

		foreach ( $this->requires[ $id ] as $required ) {
			$this->visit( $required, $path );
		}

		// A cycle found further down may have failed this module.
		if ( ! isset( $this->statuses[ $id ] ) && ! in_array( $id, $this->order, true ) ) {
			$this->order[] = $id;
		}
	}

	/**
	 * Leaves the module out if a module it requires is missing or out.
	 *
	 * @param string $id Module id.
	 * @return bool True when every required module is still in.
	 */
	private function requirements_hold( string $id ): bool {
		if ( isset( $this->statuses[ $id ] ) ) {
			return false;
		}

		foreach ( $this->requires[ $id ] as $required ) {
			$out = ! isset( $this->modules[ $required ] ) || ( isset( $this->statuses[ $required ] ) && ModuleState::Active !== $this->statuses[ $required ]->state );

			if ( $out ) {
				$this->leave_out( $id, 'Requires the module "' . $required . '", which is not running.' );
				return false;
			}
		}

		return true;
	}

	/**
	 * Marks a module unavailable.
	 *
	 * @param string $id     Module id.
	 * @param string $reason Why.
	 * @return void
	 */
	private function leave_out( string $id, string $reason ): void {
		$this->statuses[ $id ] = new ModuleStatus( ModuleState::Unavailable, $reason );
	}

	/**
	 * Marks a module failed.
	 *
	 * @param string $id     Module id.
	 * @param string $reason Why.
	 * @return void
	 */
	private function fail( string $id, string $reason ): void {
		$this->statuses[ $id ] = new ModuleStatus( ModuleState::Failed, $reason );
	}

	/**
	 * Says where something was thrown. The message is left out: it could contain sensitive values.
	 *
	 * @param string    $step  What was running.
	 * @param Throwable $error What was thrown.
	 * @return string
	 */
	private static function describe( string $step, Throwable $error ): string {
		return sprintf( '%s threw %s at %s:%d.', $step, get_class( $error ), basename( $error->getFile() ), $error->getLine() );
	}
}
