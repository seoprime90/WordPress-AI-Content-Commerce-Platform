<?php
/**
 * WP-Cron driver (fallback when Action Scheduler cannot initialise).
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules jobs through WordPress' built-in cron API, using the same hooks and uuid argument.
 */
final class WpCronDriver implements JobDriver {

	public const NAME = 'wp_cron';

	/**
	 * Registered custom cron intervals in seconds, keyed by schedule slug.
	 *
	 * @var array<string, int>
	 */
	private array $intervals = array();

	/**
	 * Creates the WP-Cron driver.
	 *
	 * @param int $default_sweep_interval Default sweep interval to pre-register for cron_schedules.
	 */
	public function __construct( int $default_sweep_interval = JobQueueConfig::DEFAULT_SWEEP_INTERVAL ) {
		if ( $default_sweep_interval >= 1 ) {
			$this->register_interval( $default_sweep_interval );
		}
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
	 * Registers an interval slug for WP-Cron recurring events.
	 *
	 * @param int $interval_seconds Interval in seconds (>= 1).
	 * @return string Schedule slug.
	 */
	public function register_interval( int $interval_seconds ): string {
		$seconds                  = max( 1, $interval_seconds );
		$slug                     = 'aiw_every_' . $seconds . '_seconds';
		$this->intervals[ $slug ] = $seconds;

		return $slug;
	}

	/**
	 * Filter callback for WordPress' cron_schedules filter.
	 *
	 * @param array<string, array<string, mixed>> $schedules Existing WP-Cron schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function filter_cron_schedules( array $schedules ): array {
		$can_translate = function_exists( 'did_action' ) && did_action( 'init' ) > 0;

		foreach ( $this->intervals as $slug => $seconds ) {
			if ( ! isset( $schedules[ $slug ] ) ) {
				$display = $can_translate
					/* translators: %d: interval in seconds. */
					? sprintf( __( 'Every %d seconds (AI Platform)', 'aiw-platform' ), $seconds )
					: sprintf( 'Every %d seconds (AI Platform)', $seconds );
				$schedules[ $slug ] = array(
					'interval' => $seconds,
					'display'  => $display,
				);
			}
		}

		return $schedules;
	}

	/**
	 * Schedules one job run with the uuid as the only hook argument.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $delay_seconds Delay in seconds (>= 0).
	 * @param int    $now           Current UTC unix timestamp.
	 * @return bool True if WP-Cron accepted the event.
	 */
	public function schedule_job( string $uuid, int $delay_seconds, int $now ): bool {
		$timestamp = $now + max( 0, $delay_seconds );

		return true === wp_schedule_single_event( $timestamp, self::JOB_HOOK, array( $uuid ) );
	}

	/**
	 * Whether a pending event exists for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return bool
	 */
	public function has_scheduled_job( string $uuid ): bool {
		return false !== wp_next_scheduled( self::JOB_HOOK, array( $uuid ) );
	}

	/**
	 * Removes any pending event for the job uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return void
	 */
	public function unschedule_job( string $uuid ): void {
		wp_clear_scheduled_hook( self::JOB_HOOK, array( $uuid ) );
	}

	/**
	 * Ensures a recurring system maintenance event is scheduled.
	 *
	 * @param string $type             Job type.
	 * @param int    $interval_seconds Interval in seconds (>= 1).
	 * @param int    $now              Current UTC unix timestamp.
	 * @return bool
	 */
	public function schedule_recurring( string $type, int $interval_seconds, int $now ): bool {
		$schedule = $this->register_interval( $interval_seconds );

		if ( false !== wp_next_scheduled( self::RECURRING_HOOK, array( $type ) ) ) {
			return true;
		}

		return true === wp_schedule_event( $now + $interval_seconds, $schedule, self::RECURRING_HOOK, array( $type ) );
	}

	/**
	 * Ensures the periodic stale-job and unscheduled-job sweep is scheduled.
	 *
	 * @param int $interval_seconds Interval in seconds (>= 1).
	 * @param int $now              Current UTC unix timestamp.
	 * @return bool
	 */
	public function schedule_sweep( int $interval_seconds, int $now ): bool {
		$schedule = $this->register_interval( $interval_seconds );

		if ( false !== wp_next_scheduled( self::SWEEP_HOOK ) ) {
			return true;
		}

		return true === wp_schedule_event( $now + $interval_seconds, $schedule, self::SWEEP_HOOK );
	}
}
