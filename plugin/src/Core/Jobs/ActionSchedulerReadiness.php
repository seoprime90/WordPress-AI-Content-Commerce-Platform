<?php
/**
 * Waits for Action Scheduler before anything calls it.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use ActionScheduler;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * No as_* function may be called before Action Scheduler has initialised its data store (on init
 * priority 1). Code that may run earlier goes through when_ready().
 */
final class ActionSchedulerReadiness {

	/**
	 * Whether the Action Scheduler functions may be called now.
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return class_exists( 'ActionScheduler', false ) && ActionScheduler::is_initialized();
	}

	/**
	 * Runs the work now if Action Scheduler is ready, otherwise when it says it is.
	 *
	 * If it never initialises, the work does not run in this request. The WP-Cron fallback belongs
	 * to the job queue (AIW-502).
	 *
	 * @param Closure $work Work that calls Action Scheduler.
	 * @return void
	 */
	public function when_ready( Closure $work ): void {
		if ( $this->is_ready() ) {
			$work();
			return;
		}

		add_action( 'action_scheduler_init', $work, 10, 0 );
	}
}
