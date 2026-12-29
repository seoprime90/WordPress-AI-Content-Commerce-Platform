<?php
/**
 * Scheduling backend contract for the job queue.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Abstracts Action Scheduler and WP-Cron scheduling operations.
 */
interface JobDriver {

	public const JOB_HOOK       = 'aiw_run_job';
	public const RECURRING_HOOK = 'aiw_run_recurring';
	public const SWEEP_HOOK     = 'aiw_job_sweep';

	/**
	 * Driver identifier.
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * Schedules one job run with the uuid as the only hook argument.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $delay_seconds Delay in seconds (>= 0).
	 * @param int    $now           Current UTC unix timestamp.
	 * @return bool True if an action or cron event was created, false otherwise.
	 */
	public function schedule_job( string $uuid, int $delay_seconds, int $now ): bool;

	/**
	 * Whether a pending or running action/event exists for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return bool
	 */
	public function has_scheduled_job( string $uuid ): bool;

	/**
	 * Removes any pending action/event for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return void
	 */
	public function unschedule_job( string $uuid ): void;

	/**
	 * Ensures a recurring system maintenance job is scheduled.
	 *
	 * @param string $type             Job type.
	 * @param int    $interval_seconds Interval in seconds (>= 1).
	 * @param int    $now              Current UTC unix timestamp.
	 * @return bool True if already scheduled or newly scheduled, false on failure.
	 */
	public function schedule_recurring( string $type, int $interval_seconds, int $now ): bool;

	/**
	 * Ensures the periodic stale-job and unscheduled-job sweep is scheduled.
	 *
	 * @param int $interval_seconds Interval in seconds (>= 1).
	 * @param int $now              Current UTC unix timestamp.
	 * @return bool True if already scheduled or newly scheduled, false on failure.
	 */
	public function schedule_sweep( int $interval_seconds, int $now ): bool;
}
