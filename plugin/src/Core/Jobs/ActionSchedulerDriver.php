<?php
/**
 * Action Scheduler driver (primary).
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules jobs through documented Action Scheduler functions, never calling any before ready.
 */
final class ActionSchedulerDriver implements JobDriver {

	public const NAME  = 'action_scheduler';
	public const GROUP = 'aiw';

	/**
	 * Readiness check.
	 *
	 * @var Closure(): bool
	 */
	private readonly Closure $is_ready;

	/**
	 * Creates the Action Scheduler driver.
	 *
	 * @param Closure(): bool|null $is_ready Readiness callback; defaults to ActionSchedulerReadiness::is_ready().
	 */
	public function __construct( ?Closure $is_ready = null ) {
		if ( null === $is_ready ) {
			$readiness = new ActionSchedulerReadiness();
			$is_ready  = static function () use ( $readiness ): bool {
				return $readiness->is_ready();
			};
		}

		$this->is_ready = $is_ready;
	}

	/**
	 * Driver identifier.
	 *
	 * @return string
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Schedules one job run with the uuid as the only hook argument.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $delay_seconds Delay in seconds (>= 0).
	 * @param int    $now           Current UTC unix timestamp.
	 * @return bool True if an action id > 0 was returned.
	 */
	public function schedule_job( string $uuid, int $delay_seconds, int $now ): bool {
		if ( ! ( $this->is_ready )() ) {
			return false;
		}

		if ( $delay_seconds <= 0 ) {
			$action_id = function_exists( 'as_enqueue_async_action' )
				? as_enqueue_async_action( self::JOB_HOOK, array( $uuid ), self::GROUP )
				: 0;
		} else {
			$action_id = function_exists( 'as_schedule_single_action' )
				? as_schedule_single_action( $now + $delay_seconds, self::JOB_HOOK, array( $uuid ), self::GROUP )
				: 0;
		}

		return $action_id > 0;
	}

	/**
	 * Whether a pending or running action exists for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return bool
	 */
	public function has_scheduled_job( string $uuid ): bool {
		if ( ! ( $this->is_ready )() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		return as_has_scheduled_action( self::JOB_HOOK, array( $uuid ), self::GROUP );
	}

	/**
	 * Removes any pending action for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return void
	 */
	public function unschedule_job( string $uuid ): void {
		if ( ! ( $this->is_ready )() || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( self::JOB_HOOK, array( $uuid ), self::GROUP );
	}

	/**
	 * Ensures a recurring system maintenance action is scheduled with the unique flag.
	 *
	 * @param string $type             Job type.
	 * @param int    $interval_seconds Interval in seconds (>= 1).
	 * @param int    $now              Current UTC unix timestamp.
	 * @return bool
	 */
	public function schedule_recurring( string $type, int $interval_seconds, int $now ): bool {
		if (
			! ( $this->is_ready )()
			|| ! function_exists( 'as_has_scheduled_action' )
			|| ! function_exists( 'as_schedule_recurring_action' )
		) {
			return false;
		}

		if ( as_has_scheduled_action( self::RECURRING_HOOK, array( $type ), self::GROUP ) ) {
			return true;
		}

		$action_id = as_schedule_recurring_action(
			$now + $interval_seconds,
			$interval_seconds,
			self::RECURRING_HOOK,
			array( $type ),
			self::GROUP,
			true
		);

		return $action_id > 0;
	}

	/**
	 * Ensures the periodic stale-job and unscheduled-job sweep is scheduled with the unique flag.
	 *
	 * @param int $interval_seconds Interval in seconds (>= 1).
	 * @param int $now              Current UTC unix timestamp.
	 * @return bool
	 */
	public function schedule_sweep( int $interval_seconds, int $now ): bool {
		if (
			! ( $this->is_ready )()
			|| ! function_exists( 'as_has_scheduled_action' )
			|| ! function_exists( 'as_schedule_recurring_action' )
		) {
			return false;
		}

		if ( as_has_scheduled_action( self::SWEEP_HOOK, array(), self::GROUP ) ) {
			return true;
		}

		$action_id = as_schedule_recurring_action(
			$now + $interval_seconds,
			$interval_seconds,
			self::SWEEP_HOOK,
			array(),
			self::GROUP,
			true
		);

		return $action_id > 0;
	}
}
