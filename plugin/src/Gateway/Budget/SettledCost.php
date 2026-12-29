<?php
/**
 * Computed settlement cost and its source.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\CostSource;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Computed settlement cost in micro-dollars and how it was determined.
 */
final class SettledCost {

	/**
	 * Creates a settled cost value.
	 *
	 * @param int|null   $cost_micros Cost in micro-dollars, or null when no price is known.
	 * @param CostSource $cost_source How the cost was determined.
	 * @throws InvalidArgumentException When cost is negative.
	 */
	public function __construct(
		public readonly ?int $cost_micros,
		public readonly CostSource $cost_source,
	) {
		if ( null !== $cost_micros && $cost_micros < 0 ) {
			throw new InvalidArgumentException( 'A cost cannot be negative.' );
		}
	}
}
