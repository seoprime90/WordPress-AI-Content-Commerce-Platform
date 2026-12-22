<?php
/**
 * A completed request. AI output is never marked as verified.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * A completed request. AI output is never marked as verified.
 */
final class AiResult {

	/**
	 * Always false.
	 *
	 * @var bool
	 */
	public readonly bool $verified;

	/**
	 * Creates a result.
	 *
	 * @param string      $requestUuid Request id.
	 * @param string      $output      Output.
	 * @param string      $provider    Provider used.
	 * @param string      $model       Model requested.
	 * @param ?TokenUsage $usage       Usage, or null when unknown.
	 * @param ?int        $costMicros  Cost, or null when unknown.
	 * @param CostSource  $costSource  Where the cost comes from.
	 * @param int         $attempts    Provider attempts.
	 * @param string[]    $warnings    Warnings.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $requestUuid, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $output,
		public readonly string $provider,
		public readonly string $model,
		public readonly ?TokenUsage $usage,
		public readonly ?int $costMicros, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly CostSource $costSource, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly int $attempts,
		public readonly array $warnings = array(),
	) {
		if ( null !== $costMicros && $costMicros < 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A cost cannot be negative.' );
		}

		if ( $attempts < 1 ) {
			throw new InvalidArgumentException( 'A result has at least one attempt.' );
		}

		$this->verified = false;
	}
}
