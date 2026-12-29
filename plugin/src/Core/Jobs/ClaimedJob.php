<?php
/**
 * Handle for a claimed running job with lease fencing metadata.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the claimed record and the exact row coordinates that prove lease ownership.
 */
final class ClaimedJob {

	/**
	 * Creates a claimed job handle.
	 *
	 * @param JobRecord $record            Claimed job snapshot (status is running).
	 * @param string    $lease_until       Exact UTC lease_until written by this claim.
	 * @param string    $updated_at        Exact UTC updated_at written by this claim.
	 * @param int       $attempts          Exact attempts value written by this claim (>= 1).
	 * @param int       $previous_attempts Attempts count before this claim (>= 0).
	 */
	public function __construct(
		public readonly JobRecord $record,
		public readonly string $lease_until,
		public readonly string $updated_at,
		public readonly int $attempts,
		public readonly int $previous_attempts,
	) {
	}
}
