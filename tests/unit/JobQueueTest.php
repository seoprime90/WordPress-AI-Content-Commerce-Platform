<?php
/**
 * Deterministic unit tests for every job queue state transition, driver coordination and edge case (AIW-502).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Contracts\Jobs\JobState;
use Aiw\Contracts\Logging\Logger;
use Aiw\Core\Jobs\DatabaseJobQueue;
use Aiw\Core\Jobs\JobQueueConfig;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Tests\Fixtures\Jobs\FakeJobDriver;
use Aiw\Tests\Fixtures\Jobs\InMemoryJobStore;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers DatabaseJobQueue with in-memory store, fake drivers and a controllable clock.
 */
final class JobQueueTest extends TestCase {

	/**
	 * Simulated UTC clock.
	 *
	 * @var int
	 */
	private int $now = 1767000000;

	/**
	 * Simulated current WordPress user id.
	 *
	 * @var int
	 */
	private int $current_user = 0;

	/**
	 * Existing user ids.
	 *
	 * @var array<int, bool>
	 */
	private array $existing_users = array(
		1  => true,
		42 => true,
	);

	/**
	 * Whether primary (Action Scheduler) driver reports ready.
	 *
	 * @var bool
	 */
	private bool $primary_ready = true;

	/**
	 * Whether init priority 1 has passed.
	 *
	 * @var bool
	 */
	private bool $init_passed = false;

	/**
	 * Monotonic uuid counter for deterministic ids.
	 *
	 * @var int
	 */
	private int $uuid_counter = 0;

	/**
	 * Captured log entries.
	 *
	 * @var array<int, array{level: string, channel: string, message: string, context: array<string, mixed>}>
	 */
	private array $logs = array();

	/**
	 * In-memory job store.
	 *
	 * @var InMemoryJobStore
	 */
	private InMemoryJobStore $store;

	/**
	 * Fake Action Scheduler driver.
	 *
	 * @var FakeJobDriver
	 */
	private FakeJobDriver $primary_driver;

	/**
	 * Fake WP-Cron driver.
	 *
	 * @var FakeJobDriver
	 */
	private FakeJobDriver $fallback_driver;

	/**
	 * Resets test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->now             = 1767000000;
		$this->current_user    = 0;
		$this->existing_users  = array(
			1  => true,
			42 => true,
		);
		$this->primary_ready   = true;
		$this->init_passed     = false;
		$this->uuid_counter    = 0;
		$this->logs            = array();
		$this->store           = new InMemoryJobStore();
		$this->primary_driver  = new FakeJobDriver( 'action_scheduler' );
		$this->fallback_driver = new FakeJobDriver( 'wp_cron' );
	}

	/**
	 * Builds a queue wired to the test doubles.
	 *
	 * @param JobQueueConfig|null $config Optional config.
	 * @return DatabaseJobQueue
	 */
	private function make_queue( ?JobQueueConfig $config = null ): DatabaseJobQueue {
		$logs   = &$this->logs;
		$logger = new class( $logs ) implements Logger {
			/**
			 * Captured log list reference.
			 *
			 * @var array<int, array{level: string, channel: string, message: string, context: array<string, mixed>}>
			 */
			private array $entries;

			/**
			 * Binds log capture array.
			 *
			 * @param array<int, array{level: string, channel: string, message: string, context: array<string, mixed>}> $entries Target array.
			 */
			public function __construct( array &$entries ) {
				$this->entries = &$entries;
			}

			/**
			 * Records one log entry.
			 *
			 * @param string               $level   Level.
			 * @param string               $channel Channel.
			 * @param string               $message Message.
			 * @param array<string, mixed> $context Context.
			 * @return void
			 */
			public function log( string $level, string $channel, string $message, array $context = array() ): void {
				$this->entries[] = array(
					'level'   => $level,
					'channel' => $channel,
					'message' => $message,
					'context' => $context,
				);
			}
		};

		return new DatabaseJobQueue(
			$this->store,
			$this->primary_driver,
			$this->fallback_driver,
			$logger,
			new SecretRedactor(),
			fn (): bool => $this->primary_ready,
			$config ?? new JobQueueConfig(),
			fn (): int => $this->now,
			fn ( int $id ): bool => ! empty( $this->existing_users[ $id ] ),
			function (): string {
				++$this->uuid_counter;
				return sprintf( '00000000-0000-4000-8000-%012d', $this->uuid_counter );
			},
			fn (): int => $this->current_user,
			function ( int $id ): void {
				$this->current_user = $id;
			},
			fn (): bool => $this->init_passed
		);
	}

	/**
	 * Helper to build a JobHandler from a closure.
	 *
	 * @param callable(JobContext): JobOutcome $callback Handler closure.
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
			 * Executes callback.
			 *
			 * @param JobContext $job Context.
			 * @return JobOutcome
			 */
			public function handle( JobContext $job ): JobOutcome {
				return ( $this->callback )( $job );
			}
		};
	}

	/**
	 * Queued -> running -> succeeded transition and duplicate trigger safety.
	 */
	public function test_dispatch_claim_succeed_and_ignore_duplicate_trigger(): void {
		$queue = $this->make_queue();
		$runs  = 0;

		$queue->register(
			'content.draft',
			$this->handler(
				function ( JobContext $job ) use ( &$runs, $queue ): JobOutcome {
					++$runs;
					$this->assertSame( array( 'post_id' => 99 ), $job->args );
					$this->assertSame( 42, $job->userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$this->assertSame( 1, $job->attempt );
					$this->assertSame( JobState::Running, $queue->find( $job->uuid )?->state );

					// Duplicate trigger while running must do nothing.
					$this->assertFalse( $queue->run_job( $job->uuid ) );

					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 99 ), 42 );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 0, $queue->find( $uuid )?->attempts );
		$this->assertTrue( $this->primary_driver->has_scheduled_job( $uuid ) );

		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( 1, $runs );

		$status = $queue->find( $uuid );
		$this->assertNotNull( $status );
		$this->assertSame( JobState::Succeeded, $status->state );
		$this->assertSame( 1, $status->attempts );
		$this->assertSame( 100, $status->progress );
		$this->assertSame( '', $status->error );

		// Duplicate trigger after completion has no effect.
		$this->assertFalse( $queue->run_job( $uuid ) );
		$this->assertSame( 1, $runs );
	}

	/**
	 * Fail outcome stores a redacted message and never leaks secrets.
	 */
	public function test_fail_outcome_redacts_secret_and_is_final(): void {
		$queue = $this->make_queue();

		$queue->register(
			'content.draft',
			$this->handler(
				static fn (): JobOutcome => JobOutcome::fail( 'Upstream rejected key sk-secretcanary123456' )
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 5 ), 1 );
		$this->assertTrue( $queue->run_job( $uuid ) );

		$status = $queue->find( $uuid );
		$this->assertNotNull( $status );
		$this->assertSame( JobState::Failed, $status->state );
		$this->assertStringNotContainsString( 'sk-secretcanary123456', $status->error );
		$this->assertStringContainsString( '[redacted]', $status->error );

		// Cancelling an already failed job preserves failed.
		$queue->cancel( $uuid );
		$this->assertSame( JobState::Failed, $queue->find( $uuid )?->state );
	}

	/**
	 * Continue saves cursor across batches without consuming attempts.
	 */
	public function test_continue_preserves_cursor_without_consuming_attempts(): void {
		$queue   = $this->make_queue( new JobQueueConfig( max_attempts: 2 ) );
		$cursors = array();

		$queue->register(
			'products.import',
			$this->handler(
				static function ( JobContext $job ) use ( &$cursors ): JobOutcome {
					$cursors[] = $job->cursor;
					$page      = isset( $job->cursor['page'] ) ? (int) $job->cursor['page'] : 0;

					if ( $page < 4 ) {
						return JobOutcome::continueFrom( array( 'page' => $page + 1 ) );
					}

					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'products.import', array( 'batch_id' => 3 ), 1 );

		for ( $i = 0; $i < 4; ++$i ) {
			$this->assertTrue( $queue->run_job( $uuid ) );
			$status = $queue->find( $uuid );
			$this->assertSame( JobState::Queued, $status?->state );
			$this->assertSame( 0, $status?->attempts );
		}

		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Succeeded, $queue->find( $uuid )?->state );
		$this->assertSame(
			array(
				array(),
				array( 'page' => 1 ),
				array( 'page' => 2 ),
				array( 'page' => 3 ),
				array( 'page' => 4 ),
			),
			$cursors
		);
	}

	/**
	 * Retry consumes attempts, honours delay, preserves cursor, and fails at max_attempts.
	 */
	public function test_retry_honours_delay_preserves_cursor_and_stops_at_max_attempts(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_attempts: 3 ) );
		$step  = 0;

		$queue->register(
			'content.draft',
			$this->handler(
				function ( JobContext $job ) use ( &$step ): JobOutcome {
					++$step;
					if ( 1 === $step ) {
						return JobOutcome::continueFrom( array( 'offset' => 10 ) );
					}
					$this->assertSame( array( 'offset' => 10 ), $job->cursor );
					return JobOutcome::retryAfter( 30 );
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );

		// Step 1: continue saves cursor.
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( 0, $queue->find( $uuid )?->attempts );

		// Attempt 1 retries after 30s.
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 1, $queue->find( $uuid )?->attempts );

		// Early trigger before delay expires must not claim.
		$this->now += 29;
		$this->assertFalse( $queue->run_job( $uuid ) );

		// At exact delay, attempt 2 runs and retries after 30s.
		$this->now += 1;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 2, $queue->find( $uuid )?->attempts );

		// Attempt 3 hits max_attempts -> fails permanently.
		$this->now += 30;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 3, $status?->attempts );
		$this->assertSame( 'Maximum attempts reached.', $status?->error );
	}

	/**
	 * Defer does not consume attempts, preserves cursor, and fails once max_wait is reached (F16).
	 */
	public function test_defer_does_not_use_attempts_and_fails_after_max_wait(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_attempts: 2, max_wait_seconds: 86400 ) );

		$queue->register(
			'content.draft',
			$this->handler(
				static fn (): JobOutcome => JobOutcome::deferFor( 15 )
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 11 ), 1 );

		// Defer 5 times across 23h59m — exceeds max_attempts (2) yet stays queued with 0 attempts used.
		for ( $i = 0; $i < 5; ++$i ) {
			$this->assertTrue( $queue->run_job( $uuid ) );
			$status = $queue->find( $uuid );
			$this->assertSame( JobState::Queued, $status?->state );
			$this->assertSame( 0, $status?->attempts );

			// Too early (delay is 15s) -> cannot claim.
			$this->now += 10;
			$this->assertFalse( $queue->run_job( $uuid ) );

			$this->now += 5;
		}

		// Jump to 23h59m59s -> still defers.
		$this->now = 1767000000 + 86399;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( 0, $queue->find( $uuid )?->attempts );

		// Jump to >= 24h (and past 15s defer delay) -> fails with max wait reason, still 0 attempts used.
		$this->now = 1767000000 + 86415;
		$this->assertTrue( $queue->run_job( $uuid ) );

		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 0, $status?->attempts );
		$this->assertSame( 'Job exceeded maximum wait time.', $status?->error );
	}

	/**
	 * Configurable max wait (e.g. 60 seconds) is honoured for deferrals.
	 */
	public function test_defer_honours_custom_max_wait(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_wait_seconds: 60 ) );

		$queue->register(
			'content.draft',
			$this->handler( static fn (): JobOutcome => JobOutcome::deferFor( 10 ) )
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );

		$this->now += 30;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );

		$this->now += 30;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertSame( JobState::Failed, $queue->find( $uuid )?->state );
		$this->assertSame( 'Job exceeded maximum wait time.', $queue->find( $uuid )?->error );
	}

	/**
	 * Unhandled exceptions redact secrets, retry with exponential backoff, and fail at max_attempts.
	 */
	public function test_handler_exception_retries_with_backoff_and_redacts(): void {
		$queue = $this->make_queue(
			new JobQueueConfig(
				max_attempts: 2,
				retry_base_seconds: 30,
				retry_max_seconds: 300
			)
		);

		$queue->register(
			'content.draft',
			$this->handler(
				static function (): JobOutcome {
					throw new RuntimeException( 'Bad token ghp_1234567890abcdef123456' );
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );

		// Attempt 1 throws -> re-queued with 30s backoff and redacted error.
		$this->assertTrue( $queue->run_job( $uuid ) );
		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Queued, $status?->state );
		$this->assertSame( 1, $status?->attempts );
		$this->assertStringNotContainsString( 'ghp_1234567890abcdef123456', (string) $status?->error );
		$this->assertStringContainsString( '[redacted]', (string) $status?->error );

		// Before backoff elapsed -> not claimable.
		$this->now += 29;
		$this->assertFalse( $queue->run_job( $uuid ) );

		// Attempt 2 throws -> reaches max_attempts -> failed.
		$this->now += 1;
		$this->assertTrue( $queue->run_job( $uuid ) );
		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 2, $status?->attempts );
		$this->assertStringNotContainsString( 'ghp_1234567890abcdef123456', (string) $status?->error );
	}

	/**
	 * Forbidden exception fails immediately without wasting retries.
	 */
	public function test_forbidden_exception_fails_immediately_without_retry(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_attempts: 3 ) );

		$queue->register(
			'content.draft',
			$this->handler(
				static function (): JobOutcome {
					throw new Forbidden( 'User lost edit_post capability.' );
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );
		$this->assertTrue( $queue->run_job( $uuid ) );

		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 1, $status?->attempts );
		$this->assertStringContainsString( 'User lost edit_post capability.', (string) $status?->error );
	}

	/**
	 * Unknown job types transition cleanly to failed.
	 */
	public function test_unknown_job_type_fails(): void {
		$queue = $this->make_queue();
		$uuid  = $queue->dispatch( 'missing.handler', array( 'post_id' => 1 ), 1 );

		$this->assertTrue( $queue->run_job( $uuid ) );
		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertStringContainsString( 'Unknown job type', (string) $status?->error );
	}

	/**
	 * Handlers never run with a current user set, and the ambient user is restored afterwards.
	 */
	public function test_handler_never_has_current_user_set(): void {
		$this->current_user = 42;
		$queue              = $this->make_queue();
		$seen_current       = -1;

		$queue->register(
			'content.draft',
			$this->handler(
				function ( JobContext $job ) use ( &$seen_current ): JobOutcome {
					$seen_current = $this->current_user;
					$this->assertSame( 1, $job->userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 7 ), 1 );
		$this->assertTrue( $queue->run_job( $uuid ) );

		$this->assertSame( 0, $seen_current );
		$this->assertSame( 42, $this->current_user );
	}

	/**
	 * Removed initiating user stops the job before the handler executes.
	 */
	public function test_removed_user_fails_without_calling_handler(): void {
		$queue  = $this->make_queue();
		$called = false;

		$queue->register(
			'content.draft',
			$this->handler(
				static function () use ( &$called ): JobOutcome {
					$called = true;
					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 7 ), 42 );

		// User 42 is deleted before the job executes.
		unset( $this->existing_users[42] );

		$this->assertTrue( $queue->run_job( $uuid ) );
		$this->assertFalse( $called );

		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Failed, $status?->state );
		$this->assertSame( 'Initiating user no longer exists.', $status?->error );
	}

	/**
	 * Lease expiry re-queues running jobs via sweep and fences out stalled workers.
	 */
	public function test_lease_expiry_sweep_and_stalled_worker_fencing(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_attempts: 2, lease_seconds: 60 ) );
		$runs  = 0;

		$queue->register(
			'content.draft',
			$this->handler(
				function ( JobContext $job ) use ( &$runs, $queue ): JobOutcome {
					++$runs;

					if ( 1 === $runs ) {
						// Worker 1 stalls past its 60s lease while still inside handle().
						$this->now += 61;

						// Sweep re-queues the stale job and Worker 2 claims and completes it.
						$summary = $queue->sweep();
						$this->assertSame( 1, $summary['requeued_stale'] );
						$this->assertTrue( $queue->run_job( $job->uuid ) );
						$this->assertSame( JobState::Succeeded, $queue->find( $job->uuid )?->state );

						// Now stalled Worker 1 returns fail(): must be ignored by lease fencing!
						return JobOutcome::fail( 'stale worker failure' );
					}

					return JobOutcome::done();
				}
			)
		);

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );
		$this->assertTrue( $queue->run_job( $uuid ) );

		$this->assertSame( 2, $runs );
		$status = $queue->find( $uuid );
		$this->assertSame( JobState::Succeeded, $status?->state );
		$this->assertSame( '', $status?->error );
	}

	/**
	 * Stale running job that already used its last attempt fails on sweep instead of looping forever.
	 */
	public function test_stale_running_job_at_max_attempts_fails_on_sweep(): void {
		$queue = $this->make_queue( new JobQueueConfig( max_attempts: 1, lease_seconds: 60 ) );
		$uuid  = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1 );

		// Simulate a worker that claimed the job and crashed before finishing.
		$claimed = $this->store->claim( $uuid, 60, $this->now );
		$this->assertNotNull( $claimed );

		// Before lease expiry, sweep does nothing.
		$this->now += 59;
		$this->assertSame(
			array(
				'requeued_stale'   => 0,
				'failed_stale'     => 0,
				'scheduled_queued' => 0,
			),
			$queue->sweep()
		);
		$this->assertSame( JobState::Running, $queue->find( $uuid )?->state );

		// Past lease expiry, sweep marks it failed.
		$this->now += 1;
		$summary    = $queue->sweep();
		$this->assertSame( 1, $summary['failed_stale'] );
		$this->assertSame( JobState::Failed, $queue->find( $uuid )?->state );
		$this->assertSame( 'Job lease expired after maximum attempts.', $queue->find( $uuid )?->error );
	}

	/**
	 * Cancelling a queued or running job prevents further execution or state overwrites.
	 */
	public function test_cancel_queued_and_running_jobs(): void {
		$queue = $this->make_queue();

		// 1. Cancel while queued.
		$ran_queued = false;
		$queue->register(
			'demo.queued',
			$this->handler(
				static function () use ( &$ran_queued ): JobOutcome {
					$ran_queued = true;
					return JobOutcome::done();
				}
			)
		);
		$queued_uuid = $queue->dispatch( 'demo.queued', array( 'post_id' => 1 ), 1 );
		$queue->cancel( $queued_uuid );
		$this->assertSame( JobState::Cancelled, $queue->find( $queued_uuid )?->state );
		$this->assertFalse( $this->primary_driver->has_scheduled_job( $queued_uuid ) );
		$this->assertFalse( $queue->run_job( $queued_uuid ) );
		$this->assertFalse( $ran_queued );

		// 2. Cancel while running: handler returning done() or retry() cannot overwrite cancelled.
		$queue->register(
			'demo.running',
			$this->handler(
				static function ( JobContext $job ) use ( $queue ): JobOutcome {
					$queue->cancel( $job->uuid );
					return JobOutcome::retryAfter( 10 );
				}
			)
		);
		$running_uuid = $queue->dispatch( 'demo.running', array( 'post_id' => 2 ), 1 );
		$this->primary_driver->unschedule_job( $running_uuid );
		$this->assertTrue( $queue->run_job( $running_uuid ) );
		$this->assertSame( JobState::Cancelled, $queue->find( $running_uuid )?->state );
		$this->assertFalse( $this->primary_driver->has_scheduled_job( $running_uuid ) );
	}

	/**
	 * Early dispatch buffers until Action Scheduler is ready, never calling drivers prematurely.
	 */
	public function test_early_dispatch_waits_for_action_scheduler_init(): void {
		$this->primary_ready = false;
		$this->init_passed   = false;
		$queue               = $this->make_queue();

		$uuid           = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1, 45 );
		$cancelled_uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 2 ), 1 );
		$queue->recurring( 'core.cleanup', 600 );

		// Cancel one before readiness: it must never be scheduled.
		$queue->cancel( $cancelled_uuid );

		$this->assertNull( $queue->active_driver_name() );
		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertSame( array(), $this->primary_driver->calls );
		$this->assertSame( array(), $this->fallback_driver->calls );

		// Action Scheduler becomes ready at init priority 1.
		$this->now          += 5;
		$this->primary_ready = true;
		$queue->on_scheduler_ready();

		$this->assertSame( 'action_scheduler', $queue->active_driver_name() );
		$this->assertTrue( $this->primary_driver->has_scheduled_job( $uuid ) );
		$this->assertSame( 40, $this->primary_driver->scheduled_jobs[ $uuid ] );
		$this->assertFalse( $this->primary_driver->has_scheduled_job( $cancelled_uuid ) );
		$this->assertSame( 600, $this->primary_driver->recurring['core.cleanup'] );
		$this->assertSame( JobQueueConfig::DEFAULT_SWEEP_INTERVAL, $this->primary_driver->sweep_interval );
		$this->assertSame( array(), $this->fallback_driver->calls );

		// Init priority 2 check is a no-op once Action Scheduler is active.
		$queue->on_init_fallback_check();
		$this->assertSame( 'action_scheduler', $queue->active_driver_name() );
		$this->assertSame( array(), $this->fallback_driver->calls );
	}

	/**
	 * When Action Scheduler fails to initialise by init priority 2, WP-Cron fallback takes over.
	 */
	public function test_fallback_to_wp_cron_when_action_scheduler_cannot_start(): void {
		$this->primary_ready = false;
		$this->init_passed   = false;
		$queue               = $this->make_queue();

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 10 ), 1 );
		$queue->recurring( 'core.cleanup', 900 );

		// Still deferred before init priority 2.
		$this->assertSame( array(), $this->primary_driver->calls );
		$this->assertSame( array(), $this->fallback_driver->calls );

		// Action Scheduler never initialises; init priority 2 fallback check fires.
		$queue->on_init_fallback_check();

		$this->assertSame( 'wp_cron', $queue->active_driver_name() );
		$this->assertSame( array(), $this->primary_driver->calls );
		$this->assertTrue( $this->fallback_driver->has_scheduled_job( $uuid ) );
		$this->assertSame( 900, $this->fallback_driver->recurring['core.cleanup'] );
		$this->assertSame( JobQueueConfig::DEFAULT_SWEEP_INTERVAL, $this->fallback_driver->sweep_interval );
	}

	/**
	 * A failed scheduling call (returning false/0) leaves the job queued and sweep schedules it later.
	 */
	public function test_failed_scheduling_call_is_recovered_by_sweep(): void {
		$this->primary_driver->fail_next_schedule = true;
		$queue                                    = $this->make_queue();

		$uuid = $queue->dispatch( 'content.draft', array( 'post_id' => 1 ), 1, 120 );

		$this->assertSame( JobState::Queued, $queue->find( $uuid )?->state );
		$this->assertFalse( $this->primary_driver->has_scheduled_job( $uuid ) );

		// Advance 20 seconds and run sweep: remaining delay is 100s.
		$this->now += 20;
		$summary    = $queue->sweep();
		$this->assertSame( 1, $summary['scheduled_queued'] );
		$this->assertTrue( $this->primary_driver->has_scheduled_job( $uuid ) );
		$this->assertSame( 100, $this->primary_driver->scheduled_jobs[ $uuid ] );

		// Running sweep again does not duplicate the already scheduled job.
		$this->assertSame( 0, $queue->sweep()['scheduled_queued'] );
	}

	/**
	 * Recurring maintenance creates a system job (null user) and prevents overlapping runs.
	 */
	public function test_recurring_creates_system_job_and_prevents_overlap(): void {
		$queue = $this->make_queue();
		$step  = 0;

		$queue->register(
			'core.purge',
			$this->handler(
				function ( JobContext $job ) use ( &$step ): JobOutcome {
					$this->assertNull( $job->userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$this->assertSame( array(), $job->args );
					++$step;

					return 1 === $step ? JobOutcome::continueFrom( array( 'batch' => 1 ) ) : JobOutcome::done();
				}
			)
		);

		$queue->recurring( 'core.purge', 3600 );

		// First tick creates a system job that returns continueFrom (still queued).
		$first_uuid = $queue->run_recurring( 'core.purge' );
		$this->assertNotNull( $first_uuid );
		$this->assertSame( JobState::Queued, $queue->find( $first_uuid )?->state );
		$this->assertNull( $queue->find( $first_uuid )?->userId );

		// Overlapping recurring trigger while first job is still queued is skipped.
		$this->assertNull( $queue->run_recurring( 'core.purge' ) );

		// Finishing the first job allows the next recurring tick to spawn a new job.
		$this->assertTrue( $queue->run_job( $first_uuid ) );
		$this->assertSame( JobState::Succeeded, $queue->find( $first_uuid )?->state );

		$second_uuid = $queue->run_recurring( 'core.purge' );
		$this->assertNotNull( $second_uuid );
		$this->assertNotSame( $first_uuid, $second_uuid );
		$this->assertSame( JobState::Succeeded, $queue->find( $second_uuid )?->state );
	}

	/**
	 * Invalid dispatch parameters throw before inserting any row.
	 */
	public function test_dispatch_rejects_invalid_inputs_without_inserting(): void {
		$queue = $this->make_queue();

		$cases = array(
			static fn () => $queue->dispatch( '', array(), 1 ),
			static fn () => $queue->dispatch( 'content.draft', array(), 0 ),
			static fn () => $queue->dispatch( 'content.draft', array(), -5 ),
			static fn () => $queue->dispatch( 'content.draft', array(), 1, -1 ),
			static fn () => $queue->dispatch( 'content.draft', array( 'api_key' => '123' ), 1 ),
			static fn () => $queue->recurring( 'core.purge', 0 ),
		);

		foreach ( $cases as $call ) {
			try {
				$call();
				$this->fail( 'Expected InvalidArgumentException.' );
			} catch ( InvalidArgumentException $error ) {
				$this->assertNotEmpty( $error->getMessage() );
			}
		}

		$this->assertSame( array(), $this->store->find_queued( 10 ) );
	}
}
