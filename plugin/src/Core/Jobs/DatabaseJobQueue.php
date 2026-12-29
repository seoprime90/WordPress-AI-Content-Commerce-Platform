<?php
/**
 * Database-backed job queue with Action Scheduler and WP-Cron drivers (AIW-502).
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Contracts\Jobs\JobOutcomeType;
use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Jobs\JobStatus;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Closure;
use InvalidArgumentException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates job persistence, atomic claim, retries, deferrals, leases, cancellation,
 * recurring maintenance, stale-job sweeps and deferred Action Scheduler / WP-Cron fallback.
 */
final class DatabaseJobQueue implements JobQueue {

	private const MAX_ERROR_BYTES = 2000;

	/**
	 * Registered handlers keyed by job type.
	 *
	 * @var array<string, JobHandler>
	 */
	private array $handlers = array();

	/**
	 * Registered recurring maintenance schedules keyed by job type.
	 *
	 * @var array<string, int>
	 */
	private array $recurring = array();

	/**
	 * Dispatches waiting for Action Scheduler readiness or WP-Cron fallback.
	 *
	 * @var array<string, int> Map of uuid => target UTC timestamp (0 for immediate).
	 */
	private array $pending_jobs = array();

	/**
	 * Active driver once resolved, or null while waiting for Action Scheduler / init priority 2.
	 *
	 * @var JobDriver|null
	 */
	private ?JobDriver $active_driver = null;

	/**
	 * Argument and type validator.
	 *
	 * @var JobArgsValidator
	 */
	private readonly JobArgsValidator $validator;

	/**
	 * Configuration.
	 *
	 * @var JobQueueConfig
	 */
	private readonly JobQueueConfig $config;

	/**
	 * Current UTC unix timestamp provider.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * User existence check.
	 *
	 * @var Closure(int): bool
	 */
	private readonly Closure $user_exists;

	/**
	 * UUID v4 generator.
	 *
	 * @var Closure(): string
	 */
	private readonly Closure $uuid_generator;

	/**
	 * Reads the current WordPress user id.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $current_user_getter;

	/**
	 * Sets the current WordPress user id.
	 *
	 * @var Closure(int): void
	 */
	private readonly Closure $current_user_setter;

	/**
	 * Whether init priority 1 has already finished in this request.
	 *
	 * @var Closure(): bool
	 */
	private readonly Closure $has_init_passed;

	/**
	 * Creates the job queue.
	 *
	 * @param JobStore            $store               Job persistence store.
	 * @param JobDriver           $primary_driver      Action Scheduler driver.
	 * @param JobDriver           $fallback_driver     WP-Cron fallback driver.
	 * @param Logger              $logger              Diagnostic logger.
	 * @param Redactor            $redactor            Secret redactor.
	 * @param Closure             $is_primary_ready    Whether Action Scheduler is initialised.
	 * @param JobQueueConfig|null $config              Tunable limits.
	 * @param Closure|null        $clock               UTC unix timestamp clock.
	 * @param Closure|null        $user_exists         Returns true when a user id still exists.
	 * @param Closure|null        $uuid_generator      UUID v4 generator.
	 * @param Closure|null        $current_user_getter Reads current user id.
	 * @param Closure|null        $current_user_setter Sets current user id.
	 * @param Closure|null        $has_init_passed     Whether init priority 1 has already passed.
	 * @phpstan-param Closure(): bool         $is_primary_ready
	 * @phpstan-param Closure(): int|null     $clock
	 * @phpstan-param Closure(int): bool|null $user_exists
	 * @phpstan-param Closure(): string|null  $uuid_generator
	 * @phpstan-param Closure(): int|null     $current_user_getter
	 * @phpstan-param Closure(int): void|null $current_user_setter
	 * @phpstan-param Closure(): bool|null    $has_init_passed
	 */
	public function __construct(
		private readonly JobStore $store,
		private readonly JobDriver $primary_driver,
		private readonly JobDriver $fallback_driver,
		private readonly Logger $logger,
		private readonly Redactor $redactor,
		private readonly Closure $is_primary_ready,
		?JobQueueConfig $config = null,
		?Closure $clock = null,
		?Closure $user_exists = null,
		?Closure $uuid_generator = null,
		?Closure $current_user_getter = null,
		?Closure $current_user_setter = null,
		?Closure $has_init_passed = null,
	) {
		$this->validator           = new JobArgsValidator( $this->redactor );
		$this->config              = $config ?? new JobQueueConfig();
		$this->clock               = $clock ?? static fn (): int => time();
		$this->user_exists         = $user_exists ?? static fn ( int $id ): bool => function_exists( 'get_userdata' ) && false !== get_userdata( $id );
		$this->uuid_generator      = $uuid_generator ?? static fn (): string => self::generate_uuid4();
		$this->current_user_getter = $current_user_getter ?? static fn (): int => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$this->current_user_setter = $current_user_setter ?? static function ( int $id ): void {
			if ( function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $id );
			}
		};
		$this->has_init_passed     = $has_init_passed ?? static fn (): bool => function_exists( 'did_action' ) && did_action( 'init' ) > 0 && ( ! function_exists( 'doing_action' ) || ! doing_action( 'init' ) );
	}

	/**
	 * The scheduler in use.
	 *
	 * @return string|null Null before one was chosen.
	 */
	public function driver_name(): ?string {
		return $this->active_driver?->name();
	}

	/**
	 * Sets the handler for a job type.
	 *
	 * @param string     $type    Job type.
	 * @param JobHandler $handler The handler.
	 * @return void
	 * @throws InvalidArgumentException When the job type is invalid.
	 */
	public function register( string $type, JobHandler $handler ): void {
		$this->validator->assert_valid_type( $type );
		$this->handlers[ $type ] = $handler;
	}

	/**
	 * Queues a job: writes the jobs row first, then schedules only the uuid.
	 *
	 * @param string               $type          Job type.
	 * @param array<string, mixed> $args          Ids only.
	 * @param int|null             $user_id       Initiating user; null only for system maintenance.
	 * @param int                  $delay_seconds Delay in seconds (>= 0).
	 * @return string Job uuid.
	 * @throws InvalidArgumentException When any argument violates queue rules.
	 */
	public function dispatch( string $type, array $args, ?int $user_id, int $delay_seconds = 0 ): string {
		$this->validator->assert_valid_type( $type );

		if ( null !== $user_id && $user_id <= 0 ) {
			throw new InvalidArgumentException( 'Job user id must be a positive integer or null.' );
		}

		if ( $delay_seconds < 0 ) {
			throw new InvalidArgumentException( 'Job delay cannot be negative.' );
		}

		$validated_args = $this->validator->validate_args( $args );
		$now            = $this->now();
		$uuid           = ( $this->uuid_generator )();
		$available_at   = $delay_seconds > 0 ? $now + $delay_seconds : null;

		$this->store->insert(
			$uuid,
			$this->validator->module_for_type( $type ),
			$type,
			$validated_args,
			$user_id,
			$this->effective_max_attempts(),
			$available_at,
			$now
		);

		$this->schedule_or_buffer( $uuid, $delay_seconds );

		return $uuid;
	}

	/**
	 * Schedules system maintenance.
	 *
	 * @param string $type             Job type.
	 * @param int    $interval_seconds Interval in seconds (>= 1).
	 * @return void
	 * @throws InvalidArgumentException When type or interval is invalid.
	 */
	public function recurring( string $type, int $interval_seconds ): void {
		$this->validator->assert_valid_type( $type );

		if ( $interval_seconds < 1 ) {
			throw new InvalidArgumentException( 'Recurring interval must be at least 1 second.' );
		}

		$this->recurring[ $type ] = $interval_seconds;

		if ( $this->fallback_driver instanceof WpCronDriver ) {
			$this->fallback_driver->register_interval( $interval_seconds );
		}

		$driver = $this->resolve_driver();

		if ( null === $driver ) {
			return;
		}

		if ( ! $driver->schedule_recurring( $type, $interval_seconds, $this->now() ) ) {
			$this->logger->log(
				'warning',
				'jobs',
				'Failed to schedule recurring job.',
				array(
					'driver'   => $driver->name(),
					'type'     => $type,
					'interval' => $interval_seconds,
				)
			);
		}
	}

	/**
	 * Cancels a job that has not finished.
	 *
	 * @param string $uuid Job id.
	 * @return void
	 */
	public function cancel( string $uuid ): void {
		if ( '' === $uuid ) {
			return;
		}

		unset( $this->pending_jobs[ $uuid ] );
		$cancelled = $this->store->cancel( $uuid, $this->now() );

		$driver = $this->resolve_driver();

		if ( null !== $driver ) {
			$driver->unschedule_job( $uuid );
		}

		if ( $cancelled ) {
			$this->logger->log(
				'info',
				'jobs',
				'Cancelled job.',
				array( 'uuid' => $uuid )
			);
		}
	}

	/**
	 * Looks a job up.
	 *
	 * @param string $uuid Job id.
	 * @return JobStatus|null The job, or null.
	 */
	public function find( string $uuid ): ?JobStatus {
		if ( '' === $uuid ) {
			return null;
		}

		$record = $this->store->find( $uuid );

		return null === $record ? null : $record->to_status();
	}

	/**
	 * Called from action_scheduler_init when Action Scheduler has initialised.
	 *
	 * @return void
	 */
	public function on_scheduler_ready(): void {
		if ( null !== $this->active_driver || ! ( $this->is_primary_ready )() ) {
			return;
		}

		$this->activate_driver( $this->primary_driver );
	}

	/**
	 * Called at init priority 2 (after Action Scheduler's init priority 1).
	 * Switches to WP-Cron only if Action Scheduler still has not initialised.
	 *
	 * @return void
	 */
	public function on_init_fallback_check(): void {
		if ( null !== $this->active_driver ) {
			return;
		}

		if ( ( $this->is_primary_ready )() ) {
			$this->activate_driver( $this->primary_driver );
			return;
		}

		$this->logger->log(
			'warning',
			'jobs',
			'Action Scheduler did not initialise; falling back to WP-Cron.',
			array()
		);
		$this->activate_driver( $this->fallback_driver );
	}

	/**
	 * Claims and runs a single job by uuid. Safe against duplicate triggers and interrupted execution.
	 *
	 * @param string $uuid Job uuid.
	 * @return bool True when this invocation claimed and processed the job; false when skipped.
	 */
	public function run_job( string $uuid ): bool {
		if ( '' === $uuid ) {
			return false;
		}

		$claimed = $this->store->claim( $uuid, $this->effective_lease_seconds(), $this->now() );

		if ( null === $claimed ) {
			return false;
		}

		$type = $claimed->record->type;

		if ( ! isset( $this->handlers[ $type ] ) ) {
			$reason = $this->sanitize_error( sprintf( 'Unknown job type: %s', $type ) );

			if ( $this->store->finish_failed( $claimed, $reason, $this->now() ) ) {
				$this->logger->log(
					'error',
					'jobs',
					'Failed job because no handler is registered for its type.',
					array(
						'uuid' => $uuid,
						'type' => $type,
					)
				);
			}

			return true;
		}

		if ( null !== $claimed->record->user_id && ! ( $this->user_exists )( $claimed->record->user_id ) ) {
			if ( $this->store->finish_failed( $claimed, 'Initiating user no longer exists.', $this->now() ) ) {
				$this->logger->log(
					'warning',
					'jobs',
					'Stopped job because the initiating user no longer exists.',
					array(
						'uuid'    => $uuid,
						'type'    => $type,
						'user_id' => $claimed->record->user_id,
					)
				);
			}

			return true;
		}

		$context = new JobContext(
			$claimed->record->uuid,
			$type,
			$claimed->record->args,
			$claimed->record->user_id,
			$claimed->attempts,
			$claimed->record->cursor
		);

		$handler       = $this->handlers[ $type ];
		$previous_user = ( $this->current_user_getter )();

		// Handlers never run with a current user set.
		if ( 0 !== $previous_user ) {
			( $this->current_user_setter )( 0 );
		}

		try {
			$outcome = $handler->handle( $context );
		} catch ( Forbidden $error ) {
			$this->handle_forbidden( $claimed, $error );
			return true;
		} catch ( Throwable $error ) {
			$this->handle_exception( $claimed, $error );
			return true;
		} finally {
			if ( ( $this->current_user_getter )() !== $previous_user ) {
				( $this->current_user_setter )( $previous_user );
			}
		}

		$this->apply_outcome( $claimed, $outcome );

		return true;
	}

	/**
	 * Executes one tick of a recurring system maintenance job, preventing overlap.
	 *
	 * @param string $type Job type.
	 * @return string|null Created job uuid, or null if skipped due to an already active run.
	 */
	public function run_recurring( string $type ): ?string {
		try {
			$this->validator->assert_valid_type( $type );
		} catch ( InvalidArgumentException $error ) {
			$this->logger->log(
				'error',
				'jobs',
				'Ignored recurring trigger for invalid job type.',
				array( 'type' => $type )
			);
			return null;
		}

		if ( $this->store->has_active_system_job( $type ) ) {
			return null;
		}

		$now  = $this->now();
		$uuid = ( $this->uuid_generator )();

		$this->store->insert(
			$uuid,
			$this->validator->module_for_type( $type ),
			$type,
			array(),
			null,
			$this->effective_max_attempts(),
			null,
			$now
		);

		$this->run_job( $uuid );

		return $uuid;
	}

	/**
	 * Recovers running jobs whose leases expired and schedules queued jobs with no pending action.
	 *
	 * @return array{requeued_stale: int, failed_stale: int, scheduled_queued: int}
	 */
	public function sweep(): array {
		$now     = $this->now();
		$summary = array(
			'requeued_stale'   => 0,
			'failed_stale'     => 0,
			'scheduled_queued' => 0,
		);

		$stale_jobs = $this->store->find_stale_running( $now, $this->config->sweep_batch_size );

		foreach ( $stale_jobs as $job ) {
			if ( $job->attempts >= $job->max_attempts ) {
				if ( $this->store->fail_stale( $job, 'Job lease expired after maximum attempts.', $now ) ) {
					++$summary['failed_stale'];
					$this->logger->log(
						'error',
						'jobs',
						'Failed job after lease expired at maximum attempts.',
						array(
							'uuid'     => $job->uuid,
							'type'     => $job->type,
							'attempts' => $job->attempts,
						)
					);
				}

				continue;
			}

			if ( $this->store->requeue_stale( $job, $now ) ) {
				++$summary['requeued_stale'];
				$this->logger->log(
					'warning',
					'jobs',
					'Re-queued job whose running lease expired.',
					array(
						'uuid'     => $job->uuid,
						'type'     => $job->type,
						'attempts' => $job->attempts,
					)
				);
				$this->schedule_or_buffer( $job->uuid, 0 );
			}
		}

		$driver = $this->resolve_driver();

		if ( null === $driver ) {
			return $summary;
		}

		$queued_jobs = $this->store->find_queued( $this->config->sweep_batch_size );

		foreach ( $queued_jobs as $job ) {
			if ( $driver->has_scheduled_job( $job->uuid ) ) {
				continue;
			}

			$due   = $job->lease_timestamp();
			$delay = null === $due ? 0 : max( 0, $due - $now );

			if ( $driver->schedule_job( $job->uuid, $delay, $now ) ) {
				++$summary['scheduled_queued'];
			} else {
				$this->logger->log(
					'warning',
					'jobs',
					'Sweep could not schedule queued job; will retry on next sweep.',
					array(
						'driver' => $driver->name(),
						'uuid'   => $job->uuid,
					)
				);
			}
		}

		return $summary;
	}

	/**
	 * Name of the active scheduling driver, or null while scheduling is still deferred.
	 *
	 * @return string|null
	 */
	public function active_driver_name(): ?string {
		return $this->resolve_driver()?->name();
	}

	/**
	 * Applies a returned JobOutcome to the claimed job row.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param JobOutcome $outcome Handler outcome.
	 * @return void
	 */
	private function apply_outcome( ClaimedJob $claimed, JobOutcome $outcome ): void {
		$uuid = $claimed->record->uuid;
		$now  = $this->now();

		if ( JobOutcomeType::Done === $outcome->type ) {
			if ( ! $this->store->finish_succeeded( $claimed, $now ) ) {
				$this->log_lost_ownership( $claimed );
			}

			return;
		}

		if ( JobOutcomeType::Fail === $outcome->type ) {
			$reason = '' !== trim( $outcome->reason ) ? $this->sanitize_error( $outcome->reason ) : 'Job failed.';

			if ( $this->store->finish_failed( $claimed, $reason, $now ) ) {
				$this->logger->log(
					'error',
					'jobs',
					'Job failed.',
					array(
						'uuid'   => $uuid,
						'type'   => $claimed->record->type,
						'reason' => $reason,
					)
				);
			} else {
				$this->log_lost_ownership( $claimed );
			}

			return;
		}

		if ( JobOutcomeType::Continue === $outcome->type ) {
			if ( false === json_encode( $outcome->cursor ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Validates cursor before persistence.
				if ( $this->store->finish_failed( $claimed, 'Job cursor could not be encoded.', $now ) ) {
					$this->logger->log(
						'error',
						'jobs',
						'Failed job because its continuation cursor could not be JSON-encoded.',
						array(
							'uuid' => $uuid,
							'type' => $claimed->record->type,
						)
					);
				}

				return;
			}

			if ( ! $this->store->requeue( $claimed, null, $outcome->cursor, null, $claimed->previous_attempts, $now ) ) {
				$this->log_lost_ownership( $claimed );
				return;
			}

			$this->reschedule( $uuid, 0 );
			return;
		}

		if ( JobOutcomeType::Retry === $outcome->type ) {
			if ( $claimed->attempts >= $claimed->record->max_attempts ) {
				$reason = 'Maximum attempts reached.';

				if ( $this->store->finish_failed( $claimed, $reason, $now ) ) {
					$this->logger->log(
						'error',
						'jobs',
						'Job failed after exhausting maximum attempts.',
						array(
							'uuid'     => $uuid,
							'type'     => $claimed->record->type,
							'attempts' => $claimed->attempts,
						)
					);
				} else {
					$this->log_lost_ownership( $claimed );
				}

				return;
			}

			$delay        = $outcome->delaySeconds; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Contract property name.
			$available_at = $delay > 0 ? $now + $delay : null;

			if ( ! $this->store->requeue( $claimed, $available_at, null, null, $claimed->attempts, $now ) ) {
				$this->log_lost_ownership( $claimed );
				return;
			}

			$this->reschedule( $uuid, $delay );
			return;
		}

		// JobOutcomeType::Defer: does not consume an attempt; fails once maximum wait is exceeded.
		$waited = $now - $claimed->record->created_timestamp();

		if ( $waited >= $this->effective_max_wait_seconds() ) {
			$reason = 'Job exceeded maximum wait time.';

			if ( $this->store->finish_failed( $claimed, $reason, $now, $claimed->previous_attempts ) ) {
				$this->logger->log(
					'error',
					'jobs',
					'Deferred job failed after exceeding maximum wait time.',
					array(
						'uuid'           => $uuid,
						'type'           => $claimed->record->type,
						'waited_seconds' => $waited,
					)
				);
			} else {
				$this->log_lost_ownership( $claimed );
			}

			return;
		}

		$delay        = $outcome->delaySeconds; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Contract property name.
		$available_at = $delay > 0 ? $now + $delay : null;

		if ( ! $this->store->requeue( $claimed, $available_at, null, null, $claimed->previous_attempts, $now ) ) {
			$this->log_lost_ownership( $claimed );
			return;
		}

		$this->reschedule( $uuid, $delay );
	}

	/**
	 * Handles a permission failure raised by a handler (never retried).
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param Forbidden  $error   Permission exception.
	 * @return void
	 */
	private function handle_forbidden( ClaimedJob $claimed, Forbidden $error ): void {
		$message = $this->format_exception_error( $error );

		if ( $this->store->finish_failed( $claimed, $message, $this->now() ) ) {
			$this->logger->log(
				'warning',
				'jobs',
				'Job failed due to missing permissions.',
				array(
					'uuid'  => $claimed->record->uuid,
					'type'  => $claimed->record->type,
					'error' => $message,
				)
			);
		} else {
			$this->log_lost_ownership( $claimed );
		}
	}

	/**
	 * Handles an unexpected handler exception: re-queues up to max attempts, then fails.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param Throwable  $error   Caught exception or error.
	 * @return void
	 */
	private function handle_exception( ClaimedJob $claimed, Throwable $error ): void {
		$message = $this->format_exception_error( $error );
		$now     = $this->now();

		if ( $claimed->attempts >= $claimed->record->max_attempts ) {
			if ( $this->store->finish_failed( $claimed, $message, $now ) ) {
				$this->logger->log(
					'error',
					'jobs',
					'Job failed with unhandled exception after maximum attempts.',
					array(
						'uuid'     => $claimed->record->uuid,
						'type'     => $claimed->record->type,
						'attempts' => $claimed->attempts,
						'error'    => $message,
					)
				);
			} else {
				$this->log_lost_ownership( $claimed );
			}

			return;
		}

		$delay        = $this->config->retry_delay_for( $claimed->attempts );
		$available_at = $delay > 0 ? $now + $delay : null;

		if ( ! $this->store->requeue( $claimed, $available_at, null, $message, $claimed->attempts, $now ) ) {
			$this->log_lost_ownership( $claimed );
			return;
		}

		$this->logger->log(
			'warning',
			'jobs',
			'Re-queued job after handler exception.',
			array(
				'uuid'     => $claimed->record->uuid,
				'type'     => $claimed->record->type,
				'attempts' => $claimed->attempts,
				'delay'    => $delay,
				'error'    => $message,
			)
		);
		$this->reschedule( $claimed->record->uuid, $delay );
	}

	/**
	 * Clears any leftover pending action for a re-queued job before scheduling its next run.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $delay_seconds Delay in seconds (>= 0).
	 * @return void
	 */
	private function reschedule( string $uuid, int $delay_seconds ): void {
		$driver = $this->resolve_driver();

		if ( null !== $driver ) {
			$driver->unschedule_job( $uuid );
		}

		$this->schedule_or_buffer( $uuid, $delay_seconds );
	}

	/**
	 * Schedules a job through the active driver, or buffers it until a driver is ready.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $delay_seconds Delay in seconds (>= 0).
	 * @return void
	 */
	private function schedule_or_buffer( string $uuid, int $delay_seconds ): void {
		$delay  = max( 0, $delay_seconds );
		$driver = $this->resolve_driver();

		if ( null === $driver ) {
			$this->pending_jobs[ $uuid ] = $delay > 0 ? $this->now() + $delay : 0;
			return;
		}

		if ( ! $driver->schedule_job( $uuid, $delay, $this->now() ) ) {
			$this->logger->log(
				'warning',
				'jobs',
				'Scheduling call did not create an action; job remains queued for sweep.',
				array(
					'driver' => $driver->name(),
					'uuid'   => $uuid,
					'delay'  => $delay,
				)
			);
		}
	}

	/**
	 * Resolves the active driver if Action Scheduler is already ready or init has already passed.
	 *
	 * @return JobDriver|null Null while scheduling must remain deferred.
	 */
	private function resolve_driver(): ?JobDriver {
		if ( null !== $this->active_driver ) {
			return $this->active_driver;
		}

		if ( ( $this->is_primary_ready )() ) {
			$this->activate_driver( $this->primary_driver );
			return $this->active_driver;
		}

		if ( ( $this->has_init_passed )() ) {
			$this->activate_driver( $this->fallback_driver );
			return $this->active_driver;
		}

		return null;
	}

	/**
	 * Activates a driver, flushes buffered dispatches and ensures recurring and sweep schedules.
	 *
	 * @param JobDriver $driver Driver to activate.
	 * @return void
	 */
	private function activate_driver( JobDriver $driver ): void {
		$this->active_driver = $driver;
		$now                 = $this->now();

		$pending            = $this->pending_jobs;
		$this->pending_jobs = array();

		foreach ( $pending as $uuid => $target_timestamp ) {
			$delay_seconds = $target_timestamp > 0 ? max( 0, $target_timestamp - $now ) : 0;

			if ( ! $driver->schedule_job( $uuid, $delay_seconds, $now ) ) {
				$this->logger->log(
					'warning',
					'jobs',
					'Deferred scheduling call did not create an action; job remains queued for sweep.',
					array(
						'driver' => $driver->name(),
						'uuid'   => $uuid,
						'delay'  => $delay_seconds,
					)
				);
			}
		}

		foreach ( $this->recurring as $type => $interval_seconds ) {
			if ( ! $driver->schedule_recurring( $type, $interval_seconds, $now ) ) {
				$this->logger->log(
					'warning',
					'jobs',
					'Failed to schedule recurring job on driver activation.',
					array(
						'driver'   => $driver->name(),
						'type'     => $type,
						'interval' => $interval_seconds,
					)
				);
			}
		}

		if ( ! $driver->schedule_sweep( $this->config->sweep_interval, $now ) ) {
			$this->logger->log(
				'warning',
				'jobs',
				'Failed to schedule periodic job sweep.',
				array( 'driver' => $driver->name() )
			);
		}
	}

	/**
	 * Formats an exception into a redacted single-line error message without stack traces.
	 *
	 * @param Throwable $error Caught throwable.
	 * @return string
	 */
	private function format_exception_error( Throwable $error ): string {
		$class   = get_class( $error );
		$message = trim( (string) $this->redactor->redact( $error->getMessage() ) );

		return $this->sanitize_error( '' === $message ? $class : $class . ': ' . $message );
	}

	/**
	 * Redacts, validates UTF-8 and bounds an error string for storage in jobs.error.
	 *
	 * @param string $message Raw error text.
	 * @return string
	 */
	private function sanitize_error( string $message ): string {
		$redacted = (string) $this->redactor->redact( $message );

		if ( strlen( $redacted ) > self::MAX_ERROR_BYTES ) {
			$redacted = substr( $redacted, 0, self::MAX_ERROR_BYTES );
		}

		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$redacted = wp_check_invalid_utf8( $redacted, true );
		}

		return $redacted;
	}

	/**
	 * Logs when a running worker finishes after its lease was superseded or cancelled.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @return void
	 */
	private function log_lost_ownership( ClaimedJob $claimed ): void {
		$this->logger->log(
			'warning',
			'jobs',
			'Ignored job state write because lease ownership was lost or the job was cancelled.',
			array(
				'uuid' => $claimed->record->uuid,
				'type' => $claimed->record->type,
			)
		);
	}

	/**
	 * Effective maximum attempts, filterable in WordPress.
	 *
	 * @return int
	 */
	private function effective_max_attempts(): int {
		$value = $this->config->max_attempts;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the maximum attempt count for newly dispatched jobs.
			 *
			 * @param int $max_attempts Default maximum attempts.
			 */
			$value = (int) apply_filters( 'aiw_job_max_attempts', $value );
		}

		return max( 1, $value );
	}

	/**
	 * Effective running lease duration in seconds, filterable in WordPress.
	 *
	 * @return int
	 */
	private function effective_lease_seconds(): int {
		$value = $this->config->lease_seconds;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the running job lease duration in seconds.
			 *
			 * @param int $lease_seconds Default lease seconds.
			 */
			$value = (int) apply_filters( 'aiw_job_lease_seconds', $value );
		}

		return max( 1, $value );
	}

	/**
	 * Effective maximum wait duration in seconds before a deferred job fails, filterable in WordPress.
	 *
	 * @return int
	 */
	private function effective_max_wait_seconds(): int {
		$value = $this->config->max_wait_seconds;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the maximum wait duration (in seconds) for deferred jobs before they fail.
			 *
			 * @param int $max_wait_seconds Default 86400 (24 hours).
			 */
			$value = (int) apply_filters( 'aiw_job_max_wait_seconds', $value );
		}

		return max( 1, $value );
	}

	/**
	 * Current UTC unix timestamp.
	 *
	 * @return int
	 */
	private function now(): int {
		return ( $this->clock )();
	}

	/**
	 * Generates an RFC 4122 v4 UUID.
	 *
	 * @return string
	 */
	private static function generate_uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}

		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}
