<?php
/**
 * Tokens a call used. Thought tokens are part of output.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * Tokens a call used. Thought tokens are part of output.
 */
final class TokenUsage {

	/**
	 * Creates a usage record.
	 *
	 * @param int $inputTokens   Input.
	 * @param int $outputTokens  Output.
	 * @param int $thoughtTokens Reasoning, within output.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly int $inputTokens,
		public readonly int $outputTokens,
		public readonly int $thoughtTokens = 0,
	) {
		if ( $inputTokens < 0 || $outputTokens < 0 || $thoughtTokens < 0 ) {
			throw new InvalidArgumentException( 'Token counts cannot be negative.' );
		}

		if ( $thoughtTokens > $outputTokens ) {
			throw new InvalidArgumentException( 'Thought tokens are part of output.' );
		}
	}
}
