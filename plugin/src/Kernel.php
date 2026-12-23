<?php
/**
 * Plugin kernel.
 *
 * @package Aiw
 */

namespace Aiw;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Container;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Aiw\Contracts\Modules\Module;
use Aiw\Contracts\Modules\ModuleRegistry;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Contracts\Settings\Settings;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Core\Modules\ModuleSwitches;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Core\Permissions\UserPermissions;
use Aiw\Core\Settings\OptionSettings;
use Aiw\Core\Skills\NullSkillResolver;
use Throwable;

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
	 * The role matrix, built at plugins_loaded.
	 *
	 * @var CapabilityMap|null
	 */
	private static $capabilities = null;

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
	 * Builds the container, binds core services and collects modules.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( null !== self::$container ) {
			return;
		}

		self::$container = new ServiceContainer();
		self::$container->bindCore(
			Redactor::class,
			static function (): Redactor {
				return new SecretRedactor();
			}
		);
		self::$container->bindCore(
			Logger::class,
			static function ( Container $services ): Logger {
				$redactor = $services->get( Redactor::class );
				assert( $redactor instanceof Redactor );

				return new ErrorLogLogger( $redactor, defined( 'WP_DEBUG' ) && WP_DEBUG );
			}
		);
		self::$container->bindCore(
			SkillResolver::class,
			static function (): SkillResolver {
				return new NullSkillResolver();
			}
		);

		$modules = self::collect_modules( self::$container );

		self::$container->bindCore(
			ModuleRegistry::class,
			static function () use ( $modules ): ModuleRegistry {
				return $modules;
			}
		);

		$capabilities       = new CapabilityMap( $modules->declared_capabilities( ... ) );
		self::$capabilities = $capabilities;
		self::$container->bindCore(
			Permissions::class,
			static function () use ( $capabilities ): Permissions {
				return new UserPermissions( $capabilities );
			}
		);

		self::$container->bindCore(
			Settings::class,
			static function ( Container $services ): Settings {
				$permissions = $services->get( Permissions::class );
				$redactor    = $services->get( Redactor::class );
				$logger      = $services->get( Logger::class );
				$audit       = $services->has( AuditLog::class ) ? $services->get( AuditLog::class ) : null;
				assert( $permissions instanceof Permissions && $redactor instanceof Redactor && $logger instanceof Logger );
				assert( null === $audit || $audit instanceof AuditLog );

				return new OptionSettings( $permissions, $redactor, $logger, $audit );
			}
		);

		// Activation runs after init, so modules first start on the next request.
		add_action( 'init', array( $modules, 'register_all' ), 5 );
		add_action( 'init', array( $modules, 'boot_all' ), 25 );
		add_action( 'init', array( self::class, 'grant_capabilities' ), 30 );
	}

	/**
	 * Grants what has not been granted before. Activation alone would miss updates, other sites of a
	 * network, newly enabled modules and roles that appear later, such as WooCommerce's.
	 *
	 * @return void
	 */
	public static function grant_capabilities(): void {
		if ( null !== self::$capabilities ) {
			( new CapabilityGrants() )->apply( self::$capabilities->all() );
		}
	}

	/**
	 * Grants the core capabilities when the plugin is activated.
	 *
	 * @return void
	 */
	public static function activate(): void {
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );
	}

	/**
	 * Builds the registry from the modules add-ons offer. There are no built-in modules yet.
	 *
	 * @param Container $services Given to modules.
	 * @return ModuleRunner
	 */
	private static function collect_modules( Container $services ): ModuleRunner {
		$switches = new ModuleSwitches();
		$modules  = new ModuleRunner(
			$services,
			$switches->disabled( ... ),
			static function ( string $plugin ): bool {
				$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();

				return in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) || isset( $network[ $plugin ] );
			},
			(string) get_bloginfo( 'version' )
		);

		try {
			/**
			 * Lets add-ons offer modules. Add to this filter before plugins_loaded priority 10.
			 *
			 * @param mixed[] $offered Module instances; anything else is ignored.
			 */
			$offered = (array) apply_filters( 'aiw_register_modules', array() );
		} catch ( Throwable $error ) {
			// A broken add-on must not stop the kernel. The message could contain sensitive values.
			error_log( sprintf( 'aiw-platform: aiw_register_modules threw %s at %s:%d', get_class( $error ), $error->getFile(), $error->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$offered = array();
		}

		foreach ( $offered as $module ) {
			if ( $module instanceof Module ) {
				$modules->add( $module );
			}
		}

		return $modules;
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
