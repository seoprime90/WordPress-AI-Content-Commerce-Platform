<?php
/**
 * Connects the gateway to providers.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Contract names are camelCase.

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
	public function isConfigured(): bool;

	/**
	 * Whether calls cost money. False only for the fake test adapter.
	 *
	 * @return bool True for real providers.
	 */
	public function incursCost(): bool;

	/**
	 * Warning users must acknowledge first.
	 *
	 * @return string|null Its id, or null.
	 */
	public function disclosureId(): ?string;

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
	 * @return ProviderResult The answer.
	 * @throws ProviderError When the call fails.
	 */
	public function execute( ModelInfo $model, AiRequest $request ): ProviderResult;
}
