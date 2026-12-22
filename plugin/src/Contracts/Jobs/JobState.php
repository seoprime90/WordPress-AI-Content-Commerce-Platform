<?php
/**
 * Job statuses approved by the Product Owner (D2). There are no others.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Contract names are camelCase.

/**
 * Job statuses approved by the Product Owner (D2). There are no others.
 */
enum JobState: string {

	/**
	 * Waiting.
	 */
	case Queued = 'queued';

	/**
	 * Claimed by a runner.
	 */
	case Running = 'running';

	/**
	 * Finished.
	 */
	case Succeeded = 'succeeded';

	/**
	 * Will not run again.
	 */
	case Failed = 'failed';

	/**
	 * Stopped on request.
	 */
	case Cancelled = 'cancelled';

	/**
	 * Whether the job will not change again.
	 *
	 * @return bool True for final states.
	 */
	public function isFinal(): bool {
		return self::Queued !== $this && self::Running !== $this;
	}
}
