<?php
/**
 * Worst-case cost before a call, in micro-dollars.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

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
		public readonly ?int $costMicros, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	) {
		if ( null !== $costMicros && $costMicros < 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A cost cannot be negative.' );
		}
	}
}
