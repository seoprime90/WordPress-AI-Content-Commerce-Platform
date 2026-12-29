<?php
/**
 * Daily scheduled retention purge job (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;

defined( 'ABSPATH' ) || exit;

/**
 * Runs retention purges in bounded batches on a daily schedule.
 * Failures propagate so the job queue retries safely.
 */
final class PurgeJob implements JobHandler {

	public const TYPE = 'core.privacy_purge';

	public const INTERVAL_SECONDS = 86400;

	/**
	 * Maximum continuation passes within a single daily job run.
	 */
	private const MAX_CONTINUATIONS = 100;

	/**
	 * Creates the purge job handler.
	 *
	 * @param PurgeRunner             $runner      Retention purge runner.
	 * @param PrivacyCoordinator|null $coordinator Finishes erasures that open records held back.
	 */
	public function __construct( private readonly PurgeRunner $runner, private readonly ?PrivacyCoordinator $coordinator = null ) {
	}

	/**
	 * Runs one purge batch and continues if more expired rows remain.
	 *
	 * @param JobContext $job Job context.
	 * @return JobOutcome
	 */
	public function handle( JobContext $job ): JobOutcome {
		$this->coordinator?->retry_pending();

		$summary = $this->runner->run_batch();
		$pass    = isset( $job->cursor['pass'] ) && is_int( $job->cursor['pass'] ) ? $job->cursor['pass'] : 0;

		if ( $summary['has_more'] && $pass < self::MAX_CONTINUATIONS ) {
			return JobOutcome::continueFrom( array( 'pass' => $pass + 1 ) );
		}

		return JobOutcome::done();
	}
}
