<?php
/**
 * Price of a model in micro-dollars per million tokens. US dollars only in V1 (D3).
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * Price of a model in micro-dollars per million tokens. US dollars only in V1 (D3).
 */
final class Price {

	/**
	 * Creates a price.
	 *
	 * @param int    $inputMicrosPerMillion  Input price.
	 * @param int    $outputMicrosPerMillion Output price.
	 * @param string $asOf                   Date of the price, YYYY-MM-DD.
	 * @param string $currency               Always USD.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly int $inputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly int $outputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $asOf, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $currency = 'USD',
	) {
		if ( $inputMicrosPerMillion < 0 || $outputMicrosPerMillion < 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A price cannot be negative.' );
		}

		if ( 'USD' !== $currency ) {
			throw new InvalidArgumentException( 'V1 prices are in US dollars.' );
		}

		if ( 1 !== preg_match( '/\\A(\\d{4})-(\\d{2})-(\\d{2})\\z/', $asOf, $date ) || ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A price needs its date.' );
		}
	}
}
