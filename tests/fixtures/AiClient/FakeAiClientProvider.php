<?php
/**
 * Fake AI Client provider for AIW-701 integration proofs. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\AiClient;

use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\ListModelsApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

/**
 * Standard API-based fake provider using list-models availability and OpenAI-compatible text models.
 */
final class FakeAiClientProvider extends AbstractApiProvider {

	public const PROVIDER_ID = 'aiw-fake';

	public const BASE_URL = 'https://fake-ai.example.test/v1';

	/**
	 * Base API URL (always intercepted by pre_http_request in tests).
	 *
	 * @return string
	 */
	protected static function baseUrl(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		// The host-limit proof (tools/host-limit) points this at a local server.
		return getenv( 'AIW_FAKE_AI_BASE_URL' ) ?: self::BASE_URL; // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * Creates the fake text model instance.
	 *
	 * @param ModelMetadata    $model_metadata    Model metadata.
	 * @param ProviderMetadata $provider_metadata Provider metadata.
	 * @return ModelInterface
	 */
	protected static function createModel( ModelMetadata $model_metadata, ProviderMetadata $provider_metadata ): ModelInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new FakeAiClientTextGenerationModel( $model_metadata, $provider_metadata );
	}

	/**
	 * Declares provider metadata with API-key authentication so Connectors auto-discovers it.
	 *
	 * @return ProviderMetadata
	 */
	protected static function createProviderMetadata(): ProviderMetadata { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new ProviderMetadata(
			self::PROVIDER_ID,
			'AIW Fake Provider',
			ProviderTypeEnum::cloud(),
			'https://fake-ai.example.test/keys',
			RequestAuthenticationMethod::apiKey(),
			'Fake provider used only by automated tests.'
		);
	}

	/**
	 * Uses the SDK's list-models availability checker.
	 *
	 * @return ProviderAvailabilityInterface
	 */
	protected static function createProviderAvailability(): ProviderAvailabilityInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new ListModelsApiBasedProviderAvailability( self::modelMetadataDirectory() );
	}

	/**
	 * Uses the fake OpenAI-compatible model directory.
	 *
	 * @return ModelMetadataDirectoryInterface
	 */
	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new FakeAiClientModelMetadataDirectory( self::PROVIDER_ID );
	}
}
