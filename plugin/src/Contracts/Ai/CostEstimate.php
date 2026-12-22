<?php
/**
 * Worst-case cost before a call, in micro-dollars.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * Worst-case cost before a call, in micro-dollars.
 */
final class CostEstimate {

	/**
	 * Creates an estimate.
	 *
	 * @param ?int $costMicros Cost, or null when no price is known.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly ?int $costMicros,
	) {
		if ( null !== $costMicros && $costMicros < 0 ) {
			throw new InvalidArgumentException( 'A cost cannot be negative.' );
		}
	}
}
