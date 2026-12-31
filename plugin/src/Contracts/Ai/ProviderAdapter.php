<?php
/**
 * Connects the gateway to providers.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the gateway to providers.
 */
interface ProviderAdapter {

	/**
	 * Adapter id.
	 *
	 * @return string The id.
	 */
	public function id(): string;

	/**
	 * Whether any provider is usable.
	 *
	 * @return bool True when usable.
	 */
	public function isConfigured(): bool; // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

	/**
	 * Whether calls cost money. False only for the fake test adapter.
	 *
	 * @return bool True for real providers.
	 */
	public function incursCost(): bool; // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

	/**
	 * Warning users must acknowledge before content goes to this provider.
	 *
	 * @param string $provider Provider id.
	 * @return ProviderWarning|null The warning, or none.
	 */
	public function warning( string $provider ): ?ProviderWarning;

	/**
	 * Models on offer.
	 *
	 * @return ModelInfo[] The models.
	 */
	public function models(): array;

	/**
	 * Makes one call.
	 *
	 * @param ModelInfo $model   Exact model.
	 * @param AiRequest $request The request.
	 * @param int       $timeoutSeconds Seconds this call may take, lookups included. Never exceed it.
	 * @return ProviderResult The answer.
	 * @throws ProviderError When the call fails.
	 */
	public function execute( ModelInfo $model, AiRequest $request, int $timeoutSeconds ): ProviderResult; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
}
