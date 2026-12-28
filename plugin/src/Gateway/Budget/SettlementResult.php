<?php
/**
 * Result of settling a sent attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\CostSource;

defined( 'ABSPATH' ) || exit;

/**
 * Reports whether settlement applied, the recorded cost and source, and any spending lock or warning.
 */
final class SettlementResult {

	/**
	 * Creates a settlement result.
	 *
	 * @param bool        $applied           True when this call transitioned the attempt from sent to settled.
	 * @param int|null    $cost_micros       Recorded cost in micro-dollars, or null when unknown/unrecorded.
	 * @param CostSource  $cost_source       Where the cost came from.
	 * @param bool        $blocking          True when this attempt now blocks real AI requests.
	 * @param string|null $block_reason      'over_reservation', 'unrecorded_outcome', or null.
	 * @param bool        $settlement_failed True when the settlement transaction failed after retries.
	 * @param string|null $warning           Safe warning to attach to AiResult::$warnings when non-null.
	 */
	public function __construct(
		public readonly bool $applied,
		public readonly ?int $cost_micros,
		public readonly CostSource $cost_source,
		public readonly bool $blocking = false,
		public readonly ?string $block_reason = null,
		public readonly bool $settlement_failed = false,
		public readonly ?string $warning = null,
	) {
	}
}
