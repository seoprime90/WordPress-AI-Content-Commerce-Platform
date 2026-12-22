<?php
/**
 * Runs one type of job. Must be safe to run twice.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one type of job. Must be safe to run twice.
 */
interface JobHandler {

	/**
	 * Runs the job.
	 *
	 * @param JobContext $job The job.
	 * @return JobOutcome What to do next.
	 */
	public function handle( JobContext $job ): JobOutcome;
}
