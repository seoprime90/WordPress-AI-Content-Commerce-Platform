<?php
/**
 * Plugin kernel.
 *
 * @package Aiw
 */

namespace Aiw;

use Aiw\Contracts\Admin\Screen;
use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\ProviderAdapter;
use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Container;
use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Aiw\Contracts\Modules\Module;
use Aiw\Contracts\Modules\ModuleRegistry;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Contracts\Settings\Settings;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Admin\AdminScreens;
use Aiw\Core\Audit\DatabaseAuditLog;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\MigrationRunner;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Jobs\ActionSchedulerDriver;
use Aiw\Core\Jobs\ActionSchedulerReadiness;
use Aiw\Core\Jobs\DatabaseJobQueue;
use Aiw\Core\Jobs\JobDriver;
use Aiw\Core\Jobs\WpCronDriver;
use Aiw\Core\Jobs\WpJobStore;
use Aiw\Core\Logging\DatabaseLogger;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Core\Modules\ModuleSwitches;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Core\Permissions\UserPermissions;
use Aiw\Core\Privacy\AuditLogPrivacy;
use Aiw\Core\Privacy\DiagnosticLogPrivacy;
use Aiw\Core\Privacy\JobsPrivacy;
use Aiw\Core\Privacy\PrivacyCoordinator;
use Aiw\Core\Privacy\PurgeJob;
use Aiw\Core\Privacy\PurgeRunner;
use Aiw\Core\Privacy\RetentionSettings;
use Aiw\Core\Rest\JobRoute;
use Aiw\Core\Rest\RestRoutes;
use Aiw\Core\Rest\StatusRoute;
use Aiw\Core\Settings\OptionSettings;
use Aiw\Core\Skills\ModuleSkillResolver;
use Aiw\Gateway\AdapterList;
use Aiw\Gateway\Adapters\WpAiClient\WpAiClientAdapter;
use Aiw\Gateway\Budget\AttemptRecord;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\Recovery;
use Aiw\Gateway\Budget\RecoveryJob;
use Aiw\Gateway\Budget\SpendingLockResolver;
use Aiw\Gateway\Disclosure;
use Aiw\Gateway\Pipeline;
use Aiw\Gateway\Privacy\AiCountersPrivacy;
use Aiw\Gateway\Privacy\AiRequestsPrivacy;
use Aiw\Gateway\Privacy\DisclosurePrivacy;
use Aiw\Gateway\Rest\AiReportRoutes;
use Aiw\Gateway\Rest\AiRoutes;
use Aiw\Modules\Skills\SkillsModule;
use Aiw\Gateway\TaskList;
use Closure;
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
	 * The admin menu, once WordPress asked for it.
	 *
	 * @var AdminScreens|null
	 */
	private static ?AdminScreens $screens = null;

	/**
	 * The provider adapters, built on first use.
	 *
	 * @var AdapterList|null
	 */
	private static $adapters = null;

	/**
	 * The role matrix, built at plugins_loaded.
	 *
	 * @var CapabilityMap|null
	 */
	private static $capabilities = null;

	/**
	 * The migration runner, built at plugins_loaded.
	 *
	 * @var MigrationRunner|null
	 */
	private static $migrations = null;

	/**
	 * The WP-Cron fallback driver, built at plugins_loaded so custom cron schedules stay registered.
	 *
	 * @var WpCronDriver|null
	 */
	private static $cron_driver = null;

	/**
	 * The concrete job queue instance once resolved from the container.
	 *
	 * @var DatabaseJobQueue|null
	 */
	private static $jobs = null;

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

				$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;

				return new DatabaseLogger( $redactor, new ErrorLogLogger( $redactor, $debug ), $debug );
			}
		);
		self::$container->bindCore(
			AuditLog::class,
			static function ( Container $services ): AuditLog {
				$redactor = $services->get( Redactor::class );
				assert( $redactor instanceof Redactor );

				return new DatabaseAuditLog( $redactor );
			}
		);
		self::$container->bindCore(
			TaskRegistry::class,
			static function (): TaskRegistry {
				$tasks = new TaskList();
				$tasks->add( AiRoutes::test_task() );

				return $tasks;
			}
		);
		self::$container->bindCore(
			AiGateway::class,
			static function ( Container $services ): AiGateway {
				return self::gateway( $services );
			}
		);
		self::$container->bindCore(
			SkillResolver::class,
			static function ( Container $services ): SkillResolver {
				return new ModuleSkillResolver(
					static function () use ( $services ): ?SkillResolver {
						$modules = $services->get( ModuleRegistry::class );

						return $modules instanceof ModuleRunner ? $modules->skill_resolver() : null;
					}
				);
			}
		);

		$logger   = self::$container->get( Logger::class );
		$redactor = self::$container->get( Redactor::class );
		assert( $logger instanceof Logger && $redactor instanceof Redactor );

		// Migrations report to the error log: it works before the tables exist, and the admin notice
		// for a failed update sends the reader there.
		$migrations       = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), new ErrorLogLogger( $redactor ), AIW_VERSION );
		self::$migrations = $migrations;

		foreach ( MigrationRunner::PLATFORM as $component ) {
			$migrations->add(
				$component,
				static function () use ( $component ): array {
					return self::platform_migrations( $component );
				}
			);
		}

		self::$container->bindCore(
			SchemaStatus::class,
			static function () use ( $migrations ): SchemaStatus {
				return $migrations;
			}
		);

		$modules = self::collect_modules( self::$container, $migrations );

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
				$audit       = $services->get( AuditLog::class );
				assert( $permissions instanceof Permissions && $redactor instanceof Redactor && $logger instanceof Logger );
				assert( $audit instanceof AuditLog );

				$settings = new OptionSettings( $permissions, $redactor, $logger, $audit );
				$settings->declare( RetentionSettings::MODULE, RetentionSettings::schema() );

				return $settings;
			}
		);

		$cron_driver       = new WpCronDriver();
		self::$cron_driver = $cron_driver;
		self::$container->bindCore(
			JobQueue::class,
			static function ( Container $services ) use ( $cron_driver ): JobQueue {
				$logger   = $services->get( Logger::class );
				$redactor = $services->get( Redactor::class );
				assert( $logger instanceof Logger && $redactor instanceof Redactor );

				$readiness  = new ActionSchedulerReadiness();
				$is_ready   = $readiness->is_ready( ... );
				self::$jobs = new DatabaseJobQueue(
					new WpJobStore(),
					new ActionSchedulerDriver( $is_ready ),
					$cron_driver,
					$logger,
					$redactor,
					$is_ready
				);

				return self::$jobs;
			}
		);

		// Activation runs after init, so modules first start on the next request.
		add_action( 'action_scheduler_init', array( self::class, 'on_action_scheduler_init' ), 10, 0 );
		add_action( 'init', array( self::class, 'check_job_queue_fallback' ), 2, 0 );
		add_action( JobDriver::JOB_HOOK, array( self::class, 'run_job' ), 10, 1 );
		add_action( JobDriver::RECURRING_HOOK, array( self::class, 'run_recurring_job' ), 10, 1 );
		add_action( JobDriver::SWEEP_HOOK, array( self::class, 'sweep_jobs' ), 10, 0 );
		add_filter( 'cron_schedules', array( self::class, 'filter_cron_schedules' ) );
		add_action( 'init', array( self::class, 'migrate_platform' ), 5 );
		add_action( 'init', array( $modules, 'register_all' ), 5 );
		add_action( 'init', array( $modules, 'boot_all' ), 25 );
		add_action( 'init', array( self::class, 'grant_capabilities' ), 30 );
		add_action( 'init', array( self::class, 'schedule_recovery' ), 10, 0 );
		// After modules boot (25), so their purge targets are included.
		add_action( 'init', array( self::class, 'schedule_privacy_purge' ), 30, 0 );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_privacy_exporters' ), 10, 1 );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_privacy_erasers' ), 10, 1 );
		add_action( 'delete_user', array( self::class, 'on_delete_user' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( self::class, 'on_remove_user_from_blog' ), 10, 2 );
		add_action( 'wpmu_delete_user', array( self::class, 'on_wpmu_delete_user' ), 10, 1 );
		add_action( 'admin_init', array( self::class, 'register_privacy_policy_content' ), 10, 0 );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ), 10, 0 );
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_screen' ) );
		add_action( 'admin_notices', array( self::class, 'report_schema_problems' ) );
		add_action( 'network_admin_notices', array( self::class, 'report_schema_problems' ) );
	}

	/**
	 * Notifies the job queue once Action Scheduler has initialised.
	 *
	 * @return void
	 */
	public static function on_action_scheduler_init(): void {
		self::job_queue()?->on_scheduler_ready();
	}

	/**
	 * Switches the job queue to WP-Cron if Action Scheduler did not initialise at init priority 1.
	 *
	 * @return void
	 */
	public static function check_job_queue_fallback(): void {
		self::job_queue()?->on_init_fallback_check();
	}

	/**
	 * Executes a scheduled job by uuid.
	 *
	 * @param mixed $uuid Scheduled job uuid.
	 * @return void
	 */
	public static function run_job( mixed $uuid ): void {
		if ( ! self::core_schema_ready() || ! is_string( $uuid ) ) {
			return;
		}

		self::job_queue()?->run_job( $uuid );
	}

	/**
	 * Executes a scheduled recurring system maintenance job.
	 *
	 * @param mixed $type Scheduled job type.
	 * @return void
	 */
	public static function run_recurring_job( mixed $type ): void {
		if ( ! self::core_schema_ready() || ! is_string( $type ) ) {
			return;
		}

		self::job_queue()?->run_recurring( $type );
	}

	/**
	 * Runs the periodic stale-job and unscheduled-job sweep.
	 *
	 * @return void
	 */
	public static function sweep_jobs(): void {
		if ( ! self::core_schema_ready() ) {
			return;
		}

		self::job_queue()?->sweep();
	}

	/**
	 * Registers custom WP-Cron intervals used by the fallback job driver.
	 *
	 * @param array<string, array<string, mixed>> $schedules Existing WP-Cron schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function filter_cron_schedules( array $schedules ): array {
		return null === self::$cron_driver ? $schedules : self::$cron_driver->filter_cron_schedules( $schedules );
	}

	/**
	 * Resolves the concrete job queue service from the container.
	 *
	 * @return DatabaseJobQueue|null
	 */
	private static function job_queue(): ?DatabaseJobQueue {
		if ( null !== self::$jobs ) {
			return self::$jobs;
		}

		if ( null === self::$container ) {
			return null;
		}

		$queue = self::$container->get( JobQueue::class );

		return $queue instanceof DatabaseJobQueue ? $queue : null;
	}

	/**
	 * Whether the core database tables (including aiw_jobs) are ready for queries.
	 *
	 * @return bool
	 */
	private static function core_schema_ready(): bool {
		return null !== self::$migrations && SchemaState::Ready === self::$migrations->state( 'core' );
	}

	/**
	 * The adapters that can call a provider. Deliberately not in the container, which modules get:
	 * only the gateway and the kernel hold them (ADR-016).
	 *
	 * @param Container $services Core services.
	 * @return AdapterList
	 */
	private static function adapters( Container $services ): AdapterList {
		if ( null === self::$adapters ) {
			$redactor = $services->get( Redactor::class );
			$logger   = $services->get( Logger::class );
			assert( $redactor instanceof Redactor && $logger instanceof Logger );

			self::$adapters = new AdapterList();
			self::$adapters->add( new WpAiClientAdapter( $redactor, $logger ) );
		}

		return self::$adapters;
	}

	/**
	 * Builds the AI gateway and its ledger.
	 *
	 * @param Container $services Core services.
	 * @return Pipeline
	 */
	private static function gateway( Container $services ): Pipeline {
		$tasks       = $services->get( TaskRegistry::class );
		$adapters    = self::adapters( $services );
		$permissions = $services->get( Permissions::class );
		$audit       = $services->get( AuditLog::class );
		$schema      = $services->get( SchemaStatus::class );
		$logger      = $services->get( Logger::class );
		assert( $tasks instanceof TaskRegistry && $permissions instanceof Permissions );
		assert( $audit instanceof AuditLog && $schema instanceof SchemaStatus && $logger instanceof Logger );

		$calculator = new CostCalculator();
		$clock      = new PeriodClock();

		return new Pipeline(
			$tasks,
			$adapters,
			$permissions,
			new BudgetLedger( new BudgetConfigStore(), $calculator, new LedgerTransaction(), $clock, self::recovery( $logger ), $schema, $logger ),
			$calculator,
			$clock,
			new Disclosure( $audit ),
			$logger
		);
	}

	/**
	 * Registers the aiw/v1 routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		if ( null === self::$container ) {
			return;
		}

		$services    = self::$container;
		$permissions = $services->get( Permissions::class );
		$logger      = $services->get( Logger::class );
		$jobs        = $services->get( JobQueue::class );
		assert( $permissions instanceof Permissions && $logger instanceof Logger && $jobs instanceof JobQueue );

		$routes = new RestRoutes( $permissions, $logger );
		$routes->register( StatusRoute::define( self::status_sections( $services, $logger ), $logger ) );
		$routes->register( JobRoute::define( $jobs ) );

		$tasks = $services->get( TaskRegistry::class );
		assert( $tasks instanceof TaskRegistry );
		$reports = new AiReportRoutes( self::adapters( $services ), $tasks, new PeriodClock() );

		foreach ( array_merge( self::ai_routes( $services, $permissions, $logger )->routes(), $reports->routes() ) as $route ) {
			$routes->register( $route );
		}

		foreach ( self::module_runner()?->routes() ?? array() as $route ) {
			$routes->register( $route );
		}
	}

	/**
	 * Adds the admin menu.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		$permissions = self::$container?->get( Permissions::class );

		if ( ! $permissions instanceof Permissions ) {
			return;
		}

		self::$screens = new AdminScreens(
			$permissions,
			static fn(): array => array_merge(
				array(
					new Screen( 'overview', __( 'Overview', 'aiw-platform' ), 'aiw_manage', plugins_url( 'assets/overview.js', AIW_PLUGIN_FILE ) ),
					new Screen( 'control', __( 'AI Control', 'aiw-platform' ), 'aiw_manage_ai', plugins_url( 'assets/control.js', AIW_PLUGIN_FILE ) ),
				),
				self::module_runner()?->screens() ?? array()
			)
		);
		self::$screens->register_menu();
	}

	/**
	 * Loads the current screen's script.
	 *
	 * @param mixed $hook The screen's hook.
	 * @return void
	 */
	public static function enqueue_screen( mixed $hook ): void {
		self::$screens?->enqueue( (string) $hook );
	}

	/**
	 * Builds the /ai routes.
	 *
	 * @param Container   $services    Services.
	 * @param Permissions $permissions Capability checks.
	 * @param Logger      $logger      Logger.
	 * @return AiRoutes
	 */
	private static function ai_routes( Container $services, Permissions $permissions, Logger $logger ): AiRoutes {
		$gateway  = $services->get( AiGateway::class );
		$adapters = self::adapters( $services );
		$audit    = $services->get( AuditLog::class );
		assert( $gateway instanceof AiGateway && $audit instanceof AuditLog );

		$clock        = new PeriodClock();
		$transactions = new LedgerTransaction();

		return new AiRoutes(
			$gateway,
			$adapters,
			new SpendingLockResolver( $permissions, $audit, $transactions, $clock, $logger ),
			new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), $transactions, $clock, null, null, $logger ),
			new Disclosure( $audit ),
			$audit,
			$clock
		);
	}

	/**
	 * What GET /status reports. Nothing here calls a provider: a configuration check may cost money.
	 *
	 * @param Container $services Services.
	 * @param Logger    $logger   Logger.
	 * @return array<string, Closure>
	 */
	private static function status_sections( Container $services, Logger $logger ): array {
		return array(
			'modules'       => static function () use ( $services ): array {
				$modules = $services->get( ModuleRegistry::class );
				assert( $modules instanceof ModuleRunner );

				$list = array();

				foreach ( $modules->statuses() as $id => $status ) {
					$list[] = array(
						'id'     => (string) $id,
						'state'  => $status->state->value,
						'reason' => $status->reason,
					);
				}

				return $list;
			},
			'schema'        => static function () use ( $services ): array {
				$schema = $services->get( SchemaStatus::class );
				assert( $schema instanceof SchemaStatus );

				$states = array();

				$components = null === self::$migrations ? MigrationRunner::PLATFORM : self::$migrations->components();

				foreach ( $components as $component ) {
					$states[ $component ] = $schema->state( $component )->value;
				}

				return $states;
			},
			'queue'         => static function (): array {
				return array(
					'driver' => self::job_queue()?->active_driver_name(),
					'jobs'   => (object) ( new WpJobStore() )->counts(),
				);
			},
			'providers'     => static function () use ( $services ): array {
				return array_map(
					static fn( ProviderAdapter $adapter ): array => array(
						'id'     => $adapter->id(),
						'costed' => $adapter->incursCost(),
					),
					self::adapters( $services )->all()
				);
			},
			'database'      => static function (): array {
				global $wpdb;

				$quiet = $wpdb->suppress_errors( true );
				$value = $wpdb->get_var( 'SELECT @@GLOBAL.innodb_flush_log_at_trx_commit' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A server setting, read live.
				$wpdb->suppress_errors( $quiet );

				return array(
					'innodb_flush_log_at_trx_commit' => null === $value ? null : (string) $value,
					'warning'                        => '1' === (string) $value ? null : __( 'A database crash could lose the record of an AI call: innodb_flush_log_at_trx_commit is not 1 or cannot be read.', 'aiw-platform' ),
				);
			},
			'spending_lock' => static function () use ( $logger ): array {
				$clock  = new PeriodClock();
				$ledger = new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $clock, null, null, $logger );
				$lock   = $ledger->lock_status();

				return array(
					'lock_row'          => $lock->exists,
					'held'              => $lock->held,
					'holder_attempt_id' => $lock->held ? $lock->holder_attempt_id : null,
					'held_since'        => $lock->held_since,
					'age_seconds'       => $lock->age_seconds,
					'blocking'          => array_map(
						static fn( AttemptRecord $attempt ): array => array(
							'id'              => $attempt->id,
							'request_uuid'    => $attempt->request_uuid,
							'attempt_no'      => $attempt->attempt_no,
							'user_id'         => $attempt->user_id,
							'state'           => $attempt->state,
							'block_reason'    => $attempt->block_reason,
							'reserved_micros' => $attempt->reserved_micros,
							'cost_micros'     => $attempt->cost_micros,
							'cost_source'     => $attempt->cost_source,
							'created_at'      => $attempt->created_at,
							'expires_at'      => $attempt->expires_at,
						),
						$ledger->blocking_attempts()
					),
				);
			},
			'ai_warning'    => static function () use ( $services ): string {
				$audit = $services->get( AuditLog::class );
				assert( $audit instanceof AuditLog );

				return WpAiClientAdapter::warning_text();
			},
		);
	}

	/**
	 * Schedules recovery of interrupted AI attempts. It needs the job tables, not the gateway's.
	 *
	 * @return void
	 */
	public static function schedule_recovery(): void {
		$queue  = self::core_schema_ready() ? self::job_queue() : null;
		$logger = self::$container?->get( Logger::class );

		if ( null === $queue || ! $logger instanceof Logger ) {
			return;
		}

		$queue->register( RecoveryJob::TYPE, new RecoveryJob( self::recovery( $logger ) ) );
		$queue->recurring( RecoveryJob::TYPE, RecoveryJob::INTERVAL_SECONDS );
	}

	/**
	 * Schedules the daily retention purge job. Unset retention settings purge nothing.
	 *
	 * @return void
	 */
	public static function schedule_privacy_purge(): void {
		$queue    = self::core_schema_ready() ? self::job_queue() : null;
		$settings = self::$container?->get( Settings::class );
		$logger   = self::$container?->get( Logger::class );
		$schema   = self::$container?->get( SchemaStatus::class );

		if ( null === $queue || ! $settings instanceof Settings || ! $logger instanceof Logger || ! $schema instanceof SchemaStatus ) {
			return;
		}

		$transactions = new LedgerTransaction();
		$clock        = new PeriodClock();
		$runner       = new PurgeRunner(
			new RetentionSettings( $settings ),
			array_merge(
				array(
					new JobsPrivacy( $queue ),
					new AuditLogPrivacy(),
					new DiagnosticLogPrivacy(),
					new AiRequestsPrivacy( $transactions, $schema ),
					new AiCountersPrivacy( $transactions, $clock, $schema ),
				),
				self::module_runner()?->purge_targets() ?? array()
			),
			$logger
		);

		$queue->register( PurgeJob::TYPE, new PurgeJob( $runner, self::privacy_coordinator() ) );
		$queue->recurring( PurgeJob::TYPE, PurgeJob::INTERVAL_SECONDS );
	}

	/**
	 * Registers the plugin's WordPress personal data exporters.
	 *
	 * @param array<string, array<string, mixed>> $exporters Existing exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_privacy_exporters( array $exporters ): array {
		$coordinator = self::privacy_coordinator();

		return null === $coordinator ? $exporters : $coordinator->register_exporters( $exporters );
	}

	/**
	 * Registers the plugin's WordPress personal data erasers.
	 *
	 * @param array<string, array<string, mixed>> $erasers Existing erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_privacy_erasers( array $erasers ): array {
		$coordinator = self::privacy_coordinator();

		return null === $coordinator ? $erasers : $coordinator->register_erasers( $erasers );
	}

	/**
	 * Runs personal data clean-up when a user is deleted on a single site.
	 *
	 * @param mixed $user_id Deleted user id.
	 * @return void
	 */
	public static function on_delete_user( mixed $user_id ): void {
		if ( ! is_numeric( $user_id ) ) {
			return;
		}

		self::privacy_coordinator()?->on_delete_user( (int) $user_id );
	}

	/**
	 * Runs personal data clean-up for a blog when a user is removed from it on multisite.
	 *
	 * @param mixed $user_id User id.
	 * @param mixed $blog_id Blog id.
	 * @return void
	 */
	public static function on_remove_user_from_blog( mixed $user_id, mixed $blog_id ): void {
		if ( ! is_numeric( $user_id ) || ! is_numeric( $blog_id ) ) {
			return;
		}

		self::privacy_coordinator()?->on_remove_user_from_blog( (int) $user_id, (int) $blog_id );
	}

	/**
	 * Runs personal data clean-up across sites when a user is deleted network-wide on multisite.
	 *
	 * @param mixed $user_id Deleted user id.
	 * @return void
	 */
	public static function on_wpmu_delete_user( mixed $user_id ): void {
		if ( ! is_numeric( $user_id ) ) {
			return;
		}

		self::privacy_coordinator()?->on_wpmu_delete_user( (int) $user_id );
	}

	/**
	 * Registers suggested privacy policy text in the WordPress Privacy Policy Guide.
	 *
	 * @return void
	 */
	public static function register_privacy_policy_content(): void {
		$coordinator = self::privacy_coordinator();
		$audit       = self::$container?->get( AuditLog::class );

		if ( null === $coordinator || ! $audit instanceof AuditLog ) {
			return;
		}

		$coordinator->add_privacy_policy_content( WpAiClientAdapter::warning_text() );
	}

	/**
	 * Builds the privacy coordinator for all milestone tables and warning acknowledgements.
	 *
	 * @return PrivacyCoordinator|null
	 */
	private static function privacy_coordinator(): ?PrivacyCoordinator {
		if ( null === self::$container ) {
			return null;
		}

		$jobs   = self::$container->get( JobQueue::class );
		$logger = self::$container->get( Logger::class );

		if ( ! $jobs instanceof JobQueue || ! $logger instanceof Logger ) {
			return null;
		}

		$transactions = new LedgerTransaction();
		$clock        = new PeriodClock();

		return new PrivacyCoordinator(
			array_merge(
				array(
					new JobsPrivacy( $jobs ),
					new AuditLogPrivacy(),
					new DiagnosticLogPrivacy(),
					new AiRequestsPrivacy( $transactions ),
					new AiCountersPrivacy( $transactions, $clock ),
					new DisclosurePrivacy(),
				),
				self::module_runner()?->personal_data_handlers() ?? array()
			),
			$logger
		);
	}

	/**
	 * The module runner, once the container is built.
	 *
	 * @return ModuleRunner|null
	 */
	private static function module_runner(): ?ModuleRunner {
		$modules = self::$container?->get( ModuleRegistry::class );

		return $modules instanceof ModuleRunner ? $modules : null;
	}

	/**
	 * Builds recovery. A missing lock row is repaired by running the gateway migration again.
	 *
	 * @param Logger $logger Logger.
	 * @return Recovery
	 */
	private static function recovery( Logger $logger ): Recovery {
		return new Recovery(
			new LedgerTransaction(),
			new PeriodClock(),
			$logger,
			static function (): void {
				self::$migrations?->rerun( 'gateway' );
			}
		);
	}

	/**
	 * Applies pending core and gateway steps.
	 *
	 * @return void
	 */
	public static function migrate_platform(): void {
		if ( null !== self::$migrations ) {
			foreach ( MigrationRunner::PLATFORM as $component ) {
				self::$migrations->run( $component );
			}
		}
	}

	/**
	 * Tells administrators which parts are off because of their database.
	 *
	 * @return void
	 */
	public static function report_schema_problems(): void {
		if ( null === self::$migrations || ! function_exists( 'aiw_platform_print_notice' ) ) {
			return;
		}

		foreach ( self::$migrations->problems() as $component => $state ) {
			$message = SchemaState::Newer === $state
				/* translators: %s: component name. */
				? __( 'AI Content and Commerce Platform: the database for "%s" was written by a newer version, so that part is off. Reinstall the newer version or restore a backup.', 'aiw-platform' )
				/* translators: %s: component name. */
				: __( 'AI Content and Commerce Platform: the database update for "%s" failed, so that part is off. Details are in the server error log.', 'aiw-platform' );

			aiw_platform_print_notice( sprintf( $message, $component ) );
		}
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
		self::migrate_platform();
	}

	/**
	 * Steps of the platform's own tables.
	 *
	 * @param string $component "core" or "gateway".
	 * @return Migration[]
	 */
	private static function platform_migrations( string $component ): array {
		return 'core' === $component ? array( new CoreTables() ) : array( new LedgerTables(), new LedgerReportedModel() );
	}

	/**
	 * Builds the registry from the modules add-ons offer. There are no built-in modules yet.
	 *
	 * @param Container       $services   Given to modules.
	 * @param MigrationRunner $migrations Runs each module's steps before it registers.
	 * @return ModuleRunner
	 */
	private static function collect_modules( Container $services, MigrationRunner $migrations ): ModuleRunner {
		$switches = new ModuleSwitches();
		$modules  = new ModuleRunner(
			$services,
			$switches->disabled( ... ),
			static function ( string $plugin ): bool {
				$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();

				return in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) || isset( $network[ $plugin ] );
			},
			(string) get_bloginfo( 'version' ),
			static function ( string $id, Module $module ) use ( $migrations ): ?string {
				$migrations->add( $id, $module->migrations( ... ) );
				$migrations->run( $id );
				$state = $migrations->state( $id );

				return SchemaState::Ready === $state ? null : 'Its database is not ready (' . $state->value . ').';
			}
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

		// Built-in modules first, so an add-on cannot take their ids.
		foreach ( array_merge( array( new SkillsModule() ), $offered ) as $module ) {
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
