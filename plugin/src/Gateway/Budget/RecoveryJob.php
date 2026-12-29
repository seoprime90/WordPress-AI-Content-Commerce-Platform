<?php
/**
 * Scheduled recovery.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;

defined( 'ABSPATH' ) || exit;

/**
 * Runs Recovery on a schedule. A failure propagates, so the queue retries it.
 */
final class RecoveryJob implements JobHandler {

	public const TYPE = 'gateway.recovery';

	public const INTERVAL_SECONDS = 300;

	/**
	 * Constructor.
	 *
	 * @param Recovery $recovery Recovery.
	 */
	public function __construct( private readonly Recovery $recovery ) {
	}

	/**
	 * Recovers.
	 *
	 * @param JobContext $job Job.
	 * @return JobOutcome
	 */
	public function handle( JobContext $job ): JobOutcome {
		$this->recovery->run();

		return JobOutcome::done();
	}
}
