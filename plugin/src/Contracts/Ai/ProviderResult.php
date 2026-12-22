<?php
/**
 * What a provider returned.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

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
		public readonly ?string $reportedModel = null,
		public readonly ?string $providerRequestId = null,
	) {
	}
}
