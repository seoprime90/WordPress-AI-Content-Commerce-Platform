<?php
/**
 * Integration tests for the database-backed job queue on both Action Scheduler and WP-Cron drivers (AIW-502).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use ActionScheduler;
use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Jobs\JobState;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Core\Jobs\ActionSchedulerDriver;
use Aiw\Core\Jobs\DatabaseJobQueue;
use Aiw\Core\Jobs\JobDriver;
use Aiw\Core\Jobs\JobQueueConfig;
use Aiw\Core\Jobs\WpCronDriver;
use Aiw\Core\Jobs\WpJobStore;
use Aiw\Core\Logging\DatabaseLogger;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Kernel;
use RuntimeException;

/**
 * Covers real MySQL/MariaDB persistence, Action Scheduler, WP-Cron, early dispatch,
 * failed scheduling calls, lease recovery, defer max wait and removed users.
 */
final class JobQueueTest extends RealTablesTestCase {

	/**
	 * Controllable UTC timestamp for deterministic timing tests.
	 *
	 * @var int
	 */
	private int $now = 1767000000;

	/**
	 * Registered cron_schedules filter callbacks to clean up in tear_down().
	 *
	 * @var array<int, callable>
	 */
	private array $cron_filters = array();

	/**
	 * Ensures real aiw_jobs and aiw_diagnostic_log tables exist and starts clean.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		$this->now = time();
		Kernel::migrate_platform();

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_jobs' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_diagnostic_log' ) );
		$this->clear_scheduled_actions();
	}

	/**
	 * Cleans up rows, cron events and Action Scheduler actions.
	 */
	public function tear_down() {
		global $wpdb;

		foreach ( $this->cron_filters as $callback ) {
			remove_filter( 'cron_schedules', $callback );
		}
		$this->cron_filters = array();

		$this->clear_scheduled_actions();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_jobs' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_diagnostic_log' ) );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Removes all scheduled AIW hooks from Action Scheduler and WP-Cron.
	 *
	 * @return void
	 */
	private function clear_scheduled_actions(): void {
		if ( class_exists( 'ActionScheduler', false ) && ActionScheduler::is_initialized() ) {
			as_unschedule_all_actions( '', array(), ActionSchedulerDriver::GROUP );
		}

		wp_unschedule_hook( JobDriver::JOB_HOOK );
		wp_unschedule_hook( JobDriver::RECURRING_HOOK );
		wp_unschedule_hook( JobDriver::SWEEP_HOOK );
	}

	/**
	 * Both driver names for parameterized tests.
	 *
	 * @return array<string, array{string}>
	 */
	public static function drivers(): array {
		return array(
			'action_scheduler' => array( ActionSchedulerDriver::NAME ),
			'wp_cron'          => array( WpCronDriver::NAME ),
		);
	}

	/**
	 * Builds a real DatabaseJobQueue backed by WpJobStore, ActionSchedulerDriver and WpCronDriver.
	 *
	 * @param string              $driver_mode   'action_scheduler', 'wp_cron', or 'deferred'.
	 * @param JobQueueConfig|null $config        Optional queue config.
	 * @param bool|null           $primary_ready Mutable readiness flag reference (optional).
	 * @return DatabaseJobQueue
	 */
	private function make_queue( string $driver_mode, ?JobQueueConfig $config = null, ?bool &$primary_ready = null ): DatabaseJobQueue {
		$redactor = new SecretRedactor();
		$logger   = new DatabaseLogger( $redactor, new ErrorLogLogger( $redactor, false ), false );
		$cfg      = $config ?? new JobQueueConfig();

		if ( null === $primary_ready ) {
			$primary_ready = ActionSchedulerDriver::NAME === $driver_mode;
		}

		$is_ready    = static function () use ( &$primary_ready ): bool {
			return (bool) $primary_ready && class_exists( 'ActionScheduler', false ) && ActionScheduler::is_initialized();
		};
		$init_passed = WpCronDriver::NAME === $driver_mode;

		$cron_driver          = new WpCronDriver( $cfg->sweep_interval );
		$filter_callback      = array( $cron_driver, 'filter_cron_schedules' );
		$this->cron_filters[] = $filter_callback;
		add_filter( 'cron_schedules', $filter_callback ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Tests custom WP-Cron intervals.

		return new DatabaseJobQueue(
			new WpJobStore(),
			new ActionSchedulerDriver( $is_ready ),
			$cron_driver,
			$logger,
			$redactor,
			$is_ready,
			$cfg,
			fn (): int => $this->now,
			null,
			null,
			null,
			null,
			static fn (): bool => $init_passed
		);
	}

	/**
	 * A long Persian failure is cut at a byte limit and must still be stored as valid UTF-8.
	 */
	public function test_long_persian_error_is_stored_as_valid_utf8(): void {
		$queue = $this->make_queue( 'wp_cron' );
		// Three-byte and two-byte characters, so that the byte limit falls inside one.
		$message = 'a' . str_repeat( 'خطای نمونه‌ی فارسی؛ ', 200 );
		$queue->register(
			'demo.persian',
			$this->handler(
				static function () use ( $message ): JobOutcome {
					throw new RuntimeException( esc_html( $message ) );
				}
			)
		);

		$uuid = $queue->dispatch( 'demo.persian', array( 'item_id' => 1 ), null );
		$this->execute_scheduled_job( $queue, 'wp_cron', $uuid );

		$job = $queue->find( $uuid );
		$this->assertSame( 1, $job?->attempts );
		$this->assertStringContainsString( 'خطای نمونه‌ی فارسی', (string) $job?->error );
		$this->assertTrue( mb_check_encoding( (string) $job?->error, 'UTF-8' ) );
	}

	/**
	 * Wraps a closure as a JobHandler.
	 *
	 * @param callable(JobContext): JobOutcome $callback Handler callback.
	 * @return JobHandler
	 */
	private function handler( callable $callback ): JobHandler {
		return new class( $callback ) implements JobHandler {
			/**
			 * Callback.
			 *
			 * @var callable(JobContext): JobOutcome
			 */
			private $callback;

			/**
			 * Constructor.
			 *
			 * @param callable(JobContext): JobOutcome $callback Callback.
			 */
			public function __construct( callable $callback ) {
				$this->callback = $callback;
			}

			/**
			 * Runs callback.
			 *
			 * @param JobContext $job Job context.
			 * @return JobOutcome
			 */
			public function handle( JobContext $job ): JobOutcome {
				return ( $this->callback )( $job );
			}
		};
	}

	/**
	 * Triggers the scheduled job action/event for a uuid through the real driver hook,
	 * verifying that only the uuid was passed as the hook argument.
	 *
	 * @param DatabaseJobQueue $queue       Queue instance.
	 * @param string           $driver_name Active driver name.
	 * @param string           $uuid        Job uuid.
	 * @return void
	 */
	private function execute_scheduled_job( DatabaseJobQueue $queue, string $driver_name, string $uuid ): void {
		$captured_args = null;
		$listener      = static function ( ...$args ) use ( &$captured_args, $queue ): void {
			$captured_args = $args;
			$queue->run_job( (string) ( $args[0] ?? '' ) );
		};

		// Temporarily detach Kernel's global listener so our test queue handles the hook directly.
		remove_action( JobDriver::JOB_HOOK, array( Kernel::class, 'run_job' ), 10 );
		add_action( JobDriver::JOB_HOOK, $listener, 10, 1 );

		try {
			if ( ActionSchedulerDriver::NAME === $driver_name ) {
				$ids = as_get_scheduled_actions(
					array(
						'hook'   => JobDriver::JOB_HOOK,
						'args'   => array( $uuid ),
						'group'  => ActionSchedulerDriver::GROUP,
						'status' => \ActionScheduler_Store::STATUS_PENDING,
					),
					'ids'
				);
				$this->assertNotEmpty( $ids, 'Expected a pending Action Scheduler action for ' . $uuid );
				ActionScheduler::runner()->process_action( (int) $ids[0] );
			} else {
				$timestamp = wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) );
				$this->assertIsInt( $timestamp, 'Expected a pending WP-Cron event for ' . $uuid );
				wp_unschedule_event( $timestamp, JobDriver::JOB_HOOK, array( $uuid ) );
				do_action_ref_array( JobDriver::JOB_HOOK, array( $uuid ) );
			}
		} finally {
			remove_action( JobDriver::JOB_HOOK, $listener, 10 );
			add_action( JobDriver::JOB_HOOK, array( Kernel::class, 'run_job' ), 10, 1 );
		}

		$this->assertSame( array( $uuid ), $captured_args, 'Scheduled hook must receive uuid as its only argument.' );
	}

	/**
	 * The kernel binds JobQueue as a shared core service and hooks Action Scheduler.
	 */
	public function test_kernel_binds_job_queue_and_runs_with_action_scheduler(): void {
		$container = Kernel::container();
		$this->assertNotNull( $container );

		$queue = $container->get( JobQueue::class );
		$this->assertInstanceOf( DatabaseJobQueue::class, $queue );
		$this->assertSame( $queue, $container->get( JobQueue::class ) );
		$this->assertSame( ActionSchedulerDriver::NAME, $queue->active_driver_name() );

		$ran = 0;
		$queue->register(
			'core.kernel_smoke',
			$this->handler(
				static function () use ( &$ran ): JobOutcome {
					++$ran;
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'core.kernel_smoke', array( 'post_id' => 1 ), null );
		$ids  = as_get_scheduled_actions(
			array(
				'hook'   => JobDriver::JOB_HOOK,
				'args'   => array( $uuid ),
				'group'  => ActionSchedulerDriver::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $ids );

		ActionScheduler::runner()->process_action( (int) $ids[0] );

		$this->assertSame( 1, $ran );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
	}

	/**
	 * End-to-end dispatch, claim, continue, retry, defer, succeed and duplicate safety on both drivers.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_state_transitions_and_cursor_persistence_on_both_drivers( string $driver_name ): void {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$queue   = $this->make_queue( $driver_name, new JobQueueConfig( max_attempts: 3, max_wait_seconds: 86400 ) );
		$this->assertSame( $driver_name, $queue->active_driver_name() );

		$trace = array();
		$step  = 0;

		$queue->register(
			'content.batch',
			$this->handler(
				static function ( JobContext $job ) use ( &$trace, &$step ): JobOutcome {
					++$step;
					$trace[] = array(
						'step'    => $step,
						'attempt' => $job->attempt,
						'cursor'  => $job->cursor,
						'args'    => $job->args,
					);

					return match ( $step ) {
						1 => JobOutcome::continueFrom( array( 'page' => 2 ) ),
						2 => JobOutcome::deferFor( 20 ),
						3 => JobOutcome::retryAfter( 30 ),
						default => JobOutcome::done(),
					};
				}
			)
		);

		$uuid = $queue->dispatch( 'content.batch', array( 'post_id' => 55 ), $user_id );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );

		// Step 1: continueFrom(['page' => 2]) -> queued, 0 attempts used.
		$this->execute_scheduled_job( $queue, $driver_name, $uuid );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 0, $queue->find( $uuid )?->attempts );

		// Step 2: deferFor(20) -> queued, 0 attempts used, cursor preserved.
		$this->execute_scheduled_job( $queue, $driver_name, $uuid );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 0, $queue->find( $uuid )?->attempts );

		// Early duplicate trigger before 20s defer delay does nothing.
		$this->now += 10;
		$this->assertFalse( $queue->run_job( $uuid ) );

		// Step 3: at +20s, retryAfter(30) -> queued, 1 attempt used, cursor still preserved.
		$this->now += 10;
		$this->execute_scheduled_job( $queue, $driver_name, $uuid );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 1, $queue->find( $uuid )?->attempts );

		// Step 4: at +30s, done() -> succeeded, progress 100.
		$this->now += 30;
		$this->execute_scheduled_job( $queue, $driver_name, $uuid );
		$status = $queue->find( $uuid );
		$this->assertNotNull( $status );
		$this->assertSame( JobState::Succeeded, $status->state );
		$this->assertSame( 2, $status->attempts );
		$this->assertSame( 100, $status->progress );

		// Duplicate trigger after completion has no effect.
		$this->assertFalse( $queue->run_job( $uuid ) );
		$this->assertCount( 4, $trace );
		$this->assertSame( array( 'page' => 2 ), $trace[1]['cursor'] );
		$this->assertSame( array( 'page' => 2 ), $trace[2]['cursor'] );
		$this->assertSame( array( 'page' => 2 ), $trace[3]['cursor'] );
	}

	/**
	 * Retry limit, handler exception redaction and defer 24h maximum wait (F16) on both drivers.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_retry_limit_exception_redaction_and_defer_max_wait( string $driver_name ): void {
		global $wpdb;

		$queue = $this->make_queue(
			$driver_name,
			new JobQueueConfig(
				max_attempts: 2,
				max_wait_seconds: 86400,
				retry_base_seconds: 10,
				retry_max_seconds: 60
			)
		);

		// 1. Throwing handler redacts secret canary in both jobs.error and diagnostic_log.
		$canary = 'sk-canary9876543210abcd';
		$queue->register(
			'demo.throw',
			$this->handler(
				static function () use ( $canary ): JobOutcome {
					throw new RuntimeException( esc_html( 'Gateway failed with ' . $canary ) );
				}
			)
		);

		$throw_uuid = $queue->dispatch( 'demo.throw', array( 'item_id' => 1 ), null );
		$this->execute_scheduled_job( $queue, $driver_name, $throw_uuid );
		$this->assertSame( JobState::Queued, $queue->find( $throw_uuid )?->state );
		$this->assertSame( 1, $queue->find( $throw_uuid )?->attempts );

		$this->now += 10;
		$this->execute_scheduled_job( $queue, $driver_name, $throw_uuid );
		$failed = $queue->find( $throw_uuid );
		$this->assertSame( JobState::Failed, $failed?->state );
		$this->assertSame( 2, $failed?->attempts );
		$this->assertStringNotContainsString( $canary, (string) $failed?->error );
		$this->assertStringContainsString( '[redacted]', (string) $failed?->error );

		$leaked_logs = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE message LIKE %s OR context LIKE %s',
				$wpdb->prefix . 'aiw_diagnostic_log',
				'%' . $wpdb->esc_like( $canary ) . '%',
				'%' . $wpdb->esc_like( $canary ) . '%'
			)
		);
		$this->assertSame( 0, $leaked_logs );

		// 2. Defer past 24h (86400s) fails with max wait reason without consuming attempts.
		$queue->register(
			'demo.busy',
			$this->handler( static fn (): JobOutcome => JobOutcome::deferFor( 15 ) )
		);

		$busy_uuid = $queue->dispatch( 'demo.busy', array( 'item_id' => 2 ), null );
		$this->execute_scheduled_job( $queue, $driver_name, $busy_uuid );
		$this->assertSame( JobState::Queued, $queue->find( $busy_uuid )?->state );
		$this->assertSame( 0, $queue->find( $busy_uuid )?->attempts );

		$this->now += 86400;
		$this->execute_scheduled_job( $queue, $driver_name, $busy_uuid );
		$busy_status = $queue->find( $busy_uuid );
		$this->assertSame( JobState::Failed, $busy_status?->state );
		$this->assertSame( 0, $busy_status?->attempts );
		$this->assertSame( 'Job exceeded maximum wait time.', $busy_status?->error );

		// 3. Configurable max wait via aiw_job_max_wait_seconds filter.
		$short_wait = static fn (): int => 45;
		add_filter( 'aiw_job_max_wait_seconds', $short_wait );

		try {
			$filtered_uuid = $queue->dispatch( 'demo.busy', array( 'item_id' => 3 ), null );
			$this->execute_scheduled_job( $queue, $driver_name, $filtered_uuid );
			$this->assertSame( JobState::Queued, $queue->find( $filtered_uuid )?->state );

			$this->now += 45;
			$this->execute_scheduled_job( $queue, $driver_name, $filtered_uuid );
			$this->assertSame( JobState::Failed, $queue->find( $filtered_uuid )?->state );
			$this->assertSame( 'Job exceeded maximum wait time.', $queue->find( $filtered_uuid )?->error );
		} finally {
			remove_filter( 'aiw_job_max_wait_seconds', $short_wait );
		}
	}

	/**
	 * Lease expiry, stale-job sweep and stalled worker fencing against real InnoDB rows on both drivers.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_lease_expiry_sweep_and_stalled_worker_fencing_on_both_drivers( string $driver_name ): void {
		$queue = $this->make_queue( $driver_name, new JobQueueConfig( max_attempts: 2, lease_seconds: 60 ) );
		$runs  = 0;

		$queue->register(
			'demo.lease',
			$this->handler(
				function ( JobContext $job ) use ( &$runs, $queue, $driver_name ): JobOutcome {
					++$runs;

					if ( 1 === $runs ) {
						// Stall past the 60s lease.
						$this->now += 61;

						$summary = $queue->sweep();
						$this->assertSame( 1, $summary['requeued_stale'] );

						// Second worker runs via the newly scheduled action and succeeds.
						$this->execute_scheduled_job( $queue, $driver_name, $job->uuid );
						$this->assertSame( JobState::Succeeded, $queue->find( $job->uuid )?->state );

						// Stalled worker finishes late and tries to fail the job: must be fenced out.
						return JobOutcome::fail( 'stale worker overwrite' );
					}

					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'demo.lease', array( 'item_id' => 9 ), null );
		$this->execute_scheduled_job( $queue, $driver_name, $uuid );

		$this->assertSame( 2, $runs );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
		$this->assertSame( '', $queue->find( $uuid )?->error );
	}

	/**
	 * Failed scheduling calls (returning 0 in Action Scheduler or false in WP-Cron) leave the job queued
	 * and periodic sweep schedules it later on both drivers.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_failed_scheduling_call_recovered_by_sweep_on_both_drivers( string $driver_name ): void {
		$queue = $this->make_queue( $driver_name );
		$ran   = 0;
		$queue->register(
			'demo.recover',
			$this->handler(
				static function () use ( &$ran ): JobOutcome {
					++$ran;
					return JobOutcome::done();
				}
			)
		);

		$fail_as   = static fn (): int => 0;
		$fail_cron = static fn (): bool => false;

		if ( ActionSchedulerDriver::NAME === $driver_name ) {
			add_filter( 'pre_as_enqueue_async_action', $fail_as );
		} else {
			add_filter( 'pre_schedule_event', $fail_cron );
		}

		try {
			$uuid = $queue->dispatch( 'demo.recover', array( 'post_id' => 3 ), null );
		} finally {
			remove_filter( 'pre_as_enqueue_async_action', $fail_as );
			remove_filter( 'pre_schedule_event', $fail_cron );
		}

		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		if ( ActionSchedulerDriver::NAME === $driver_name ) {
			$this->assertFalse( as_has_scheduled_action( JobDriver::JOB_HOOK, array( $uuid ), ActionSchedulerDriver::GROUP ) );
		} else {
			$this->assertFalse( wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) ) );
		}

		// Sweep finds the unscheduled queued job and schedules it cleanly.
		$summary = $queue->sweep();
		$this->assertSame( 1, $summary['scheduled_queued'] );

		$this->execute_scheduled_job( $queue, $driver_name, $uuid );
		$this->assertSame( 1, $ran );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
	}

	/**
	 * Cancel unschedules pending actions on both drivers and prevents execution.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_cancel_unschedules_and_stops_job_on_both_drivers( string $driver_name ): void {
		$queue = $this->make_queue( $driver_name );
		$ran   = false;

		$queue->register(
			'demo.cancel',
			$this->handler(
				static function () use ( &$ran ): JobOutcome {
					$ran = true;
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'demo.cancel', array( 'post_id' => 4 ), null, 60 );
		$queue->cancel( $uuid );

		$this->assertSame( JobState::Cancelled, $queue->find( $uuid )?->state );
		if ( ActionSchedulerDriver::NAME === $driver_name ) {
			$this->assertFalse( as_has_scheduled_action( JobDriver::JOB_HOOK, array( $uuid ), ActionSchedulerDriver::GROUP ) );
		} else {
			$this->assertFalse( wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) ) );
		}

		$this->now += 120;
		$this->assertFalse( $queue->run_job( $uuid ) );
		$this->assertFalse( $ran );
	}

	/**
	 * Recurring maintenance schedules once (unique / no duplicates) and executes without overlap on both drivers.
	 *
	 * @dataProvider drivers
	 *
	 * @param string $driver_name Driver under test.
	 */
	public function test_recurring_registration_and_execution_on_both_drivers( string $driver_name ): void {
		$queue = $this->make_queue( $driver_name );
		$runs  = 0;

		$queue->register(
			'core.housekeeping',
			$this->handler(
				function ( JobContext $job ) use ( &$runs ): JobOutcome {
					$this->assertNull( $job->userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$this->assertSame( 0, get_current_user_id() );
					++$runs;
					return JobOutcome::done();
				}
			)
		);

		// Calling recurring() repeatedly must not create duplicate schedules.
		$queue->recurring( 'core.housekeeping', 600 );
		$queue->recurring( 'core.housekeeping', 600 );

		if ( ActionSchedulerDriver::NAME === $driver_name ) {
			$ids = as_get_scheduled_actions(
				array(
					'hook'   => JobDriver::RECURRING_HOOK,
					'args'   => array( 'core.housekeeping' ),
					'group'  => ActionSchedulerDriver::GROUP,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			);
			$this->assertCount( 1, $ids );
		} else {
			$this->assertIsInt( wp_next_scheduled( JobDriver::RECURRING_HOOK, array( 'core.housekeeping' ) ) );
			$schedules = wp_get_schedules();
			$this->assertArrayHasKey( 'aiw_every_600_seconds', $schedules );
		}

		$uuid = $queue->run_recurring( 'core.housekeeping' );
		$this->assertNotNull( $uuid );
		$this->assertSame( 1, $runs );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
	}

	/**
	 * Early dispatch writes the row immediately, waits for Action Scheduler readiness,
	 * and never calls Action Scheduler or WP-Cron prematurely.
	 */
	public function test_early_dispatch_waits_for_action_scheduler_init(): void {
		$primary_ready = false;
		$queue         = $this->make_queue( 'deferred', null, $primary_ready );
		$ran           = 0;

		$queue->register(
			'demo.early',
			$this->handler(
				static function () use ( &$ran ): JobOutcome {
					++$ran;
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'demo.early', array( 'post_id' => 12 ), null );
		$queue->recurring( 'core.early_maint', 900 );

		// Persisted in DB, but nothing scheduled in either backend yet.
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertNull( $queue->active_driver_name() );
		$this->assertFalse( as_has_scheduled_action( JobDriver::JOB_HOOK, array( $uuid ), ActionSchedulerDriver::GROUP ) );
		$this->assertFalse( wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) ) );

		// Now Action Scheduler initialises.
		$primary_ready = true;
		$queue->on_scheduler_ready();

		$this->assertSame( ActionSchedulerDriver::NAME, $queue->active_driver_name() );
		$this->assertTrue( as_has_scheduled_action( JobDriver::JOB_HOOK, array( $uuid ), ActionSchedulerDriver::GROUP ) );
		$this->assertTrue( as_has_scheduled_action( JobDriver::RECURRING_HOOK, array( 'core.early_maint' ), ActionSchedulerDriver::GROUP ) );
		$this->assertTrue( as_has_scheduled_action( JobDriver::SWEEP_HOOK, array(), ActionSchedulerDriver::GROUP ) );
		$this->assertFalse( wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) ) );

		$this->execute_scheduled_job( $queue, ActionSchedulerDriver::NAME, $uuid );
		$this->assertSame( 1, $ran );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
	}

	/**
	 * When Action Scheduler fails to start by init priority 2, early dispatches flush to WP-Cron.
	 */
	public function test_early_dispatch_falls_back_to_wp_cron_when_action_scheduler_cannot_start(): void {
		$primary_ready = false;
		$queue         = $this->make_queue( 'deferred', null, $primary_ready );
		$ran           = 0;

		$queue->register(
			'demo.fallback',
			$this->handler(
				static function () use ( &$ran ): JobOutcome {
					++$ran;
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'demo.fallback', array( 'post_id' => 13 ), null );
		$queue->recurring( 'core.fallback_maint', 1200 );

		// Action Scheduler still not ready at init priority 2.
		$queue->on_init_fallback_check();

		$this->assertSame( WpCronDriver::NAME, $queue->active_driver_name() );
		$this->assertFalse( as_has_scheduled_action( JobDriver::JOB_HOOK, array( $uuid ), ActionSchedulerDriver::GROUP ) );
		$this->assertIsInt( wp_next_scheduled( JobDriver::JOB_HOOK, array( $uuid ) ) );
		$this->assertIsInt( wp_next_scheduled( JobDriver::RECURRING_HOOK, array( 'core.fallback_maint' ) ) );
		$this->assertIsInt( wp_next_scheduled( JobDriver::SWEEP_HOOK ) );

		$this->execute_scheduled_job( $queue, WpCronDriver::NAME, $uuid );
		$this->assertSame( 1, $ran );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
	}

	/**
	 * A deadlock aborts one statement; the job's state change must still happen, or it would run twice.
	 */
	public function test_a_deadlocked_state_change_is_retried(): void {
		$store = new WpJobStore();
		$uuid  = wp_generate_uuid4();
		$store->insert( $uuid, 'core', 'core.deadlock', array(), null, 3, null, time() );
		$claimed = $store->claim( $uuid, 60, time() );

		$deadlocks = 1;
		$fail_once = static function ( $query ) use ( &$deadlocks ) {
			if ( $deadlocks > 0 && str_starts_with( ltrim( $query ), 'UPDATE' ) ) {
				--$deadlocks;

				return "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Deadlock found when trying to get lock'";
			}

			return $query;
		};
		add_filter( 'query', $fail_once );

		$finished = $store->finish_succeeded( $claimed, time() );

		remove_filter( 'query', $fail_once );

		$this->assertTrue( $finished );
		$this->assertSame( 0, $deadlocks );
		$this->assertSame( JobState::Succeeded, $store->find( $uuid )->status );
	}

	/**
	 * Handlers never run with current user set, removed users fail without running,
	 * and explicit capability re-checks via Permissions stop jobs when a user loses permission.
	 */
	public function test_identity_isolation_removed_user_and_capability_recheck(): void {
		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$removed_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		$queue = $this->make_queue( ActionSchedulerDriver::NAME );

		// 1. Current user is cleared to 0 inside handler even when an admin is logged in.
		wp_set_current_user( $admin_id );
		$seen_current = -1;
		$seen_job_uid = null;

		$queue->register(
			'demo.identity',
			$this->handler(
				static function ( JobContext $job ) use ( &$seen_current, &$seen_job_uid ): JobOutcome {
					$seen_current = get_current_user_id();
					$seen_job_uid = $job->userId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					return JobOutcome::done();
				}
			)
		);

		$id_uuid = $queue->dispatch( 'demo.identity', array( 'post_id' => 1 ), $author_id );
		$this->execute_scheduled_job( $queue, ActionSchedulerDriver::NAME, $id_uuid );

		$this->assertSame( 0, $seen_current );
		$this->assertSame( $author_id, $seen_job_uid );
		$this->assertSame( $admin_id, get_current_user_id() );

		// 2. Removed user stops the job without invoking the handler.
		$removed_ran = false;
		$queue->register(
			'demo.removed',
			$this->handler(
				static function () use ( &$removed_ran ): JobOutcome {
					$removed_ran = true;
					return JobOutcome::done();
				}
			)
		);

		$removed_uuid = $queue->dispatch( 'demo.removed', array( 'post_id' => 2 ), $removed_id );
		// Detach the AIW-505 user-deletion hook (which cancels user jobs) to exercise the queue's own guard.
		remove_action( 'delete_user', array( Kernel::class, 'on_delete_user' ), 10 );
		try {
			wp_delete_user( $removed_id );
		} finally {
			add_action( 'delete_user', array( Kernel::class, 'on_delete_user' ), 10, 1 );
		}

		$this->execute_scheduled_job( $queue, ActionSchedulerDriver::NAME, $removed_uuid );
		$this->assertFalse( $removed_ran );
		$this->assertSame( JobState::Failed, $queue->find( $removed_uuid )?->state );
		$this->assertSame( 'Initiating user no longer exists.', $queue->find( $removed_uuid )?->error );

		// 3. Explicit capability re-check inside handler fails immediately when capability was revoked.
		$permissions = Kernel::container()?->get( Permissions::class );
		$this->assertInstanceOf( Permissions::class, $permissions );

		$queue->register(
			'demo.perm',
			$this->handler(
				static function ( JobContext $job ) use ( $permissions ): JobOutcome {
					$permissions->require( (int) $job->userId, 'aiw_manage' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					return JobOutcome::done();
				}
			)
		);

		$perm_uuid = $queue->dispatch( 'demo.perm', array( 'post_id' => 3 ), $author_id );
		$this->execute_scheduled_job( $queue, ActionSchedulerDriver::NAME, $perm_uuid );

		$status = $queue->find( $perm_uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 1, $status?->attempts );
	}
}
