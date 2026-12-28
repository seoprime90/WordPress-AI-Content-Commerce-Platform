<?php
/**
 * Result of resolving one blocking attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the cost adjustment and whether the spending lock is now completely cleared.
 */
final class ResolutionResult {

	/**
	 * Creates a resolution result.
	 *
	 * @param int            $attempt_id         Resolved attempt id.
	 * @param int|null       $old_cost_micros    Cost recorded before resolution.
	 * @param int            $new_cost_micros    Final cost recorded after resolution.
	 * @param ResolutionKind $resolution         Reconciled or override.
	 * @param int            $remaining_blocking Number of blocking attempts still open.
	 * @param bool           $unlocked           True only when remaining_blocking is 0 and execution lock is free.
	 */
	public function __construct(
		public readonly int $attempt_id,
		public readonly ?int $old_cost_micros,
		public readonly int $new_cost_micros,
		public readonly ResolutionKind $resolution,
		public readonly int $remaining_blocking,
		public readonly bool $unlocked,
	) {
	}
}
