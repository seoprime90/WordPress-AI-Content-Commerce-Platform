<?php
/**
 * What a provider returned.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * What a provider returned.
 */
final class ProviderResult {

	/**
	 * Creates a result.
	 *
	 * @param string      $output            Output.
	 * @param ?TokenUsage $usage             Usage, or null when unknown.
	 * @param ?string     $reportedModel     Model name the provider returned.
	 * @param ?string     $providerRequestId Provider's request id.
	 */
	public function __construct(
		public readonly string $output,
		public readonly ?TokenUsage $usage,
		public readonly ?string $reportedModel = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?string $providerRequestId = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	) {
	}
}
