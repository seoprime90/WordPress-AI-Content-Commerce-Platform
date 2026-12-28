<?php
/**
 * Second fake AI Client provider whose availability check sends a paid 1-token generation request. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\AiClient;

use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\GenerateTextApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\Contracts\WithHttpTransporterInterface;
use WordPress\AiClient\Providers\Http\Contracts\WithRequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * Fake provider using GenerateTextApiBasedProviderAvailability to prove both the paid-check
 * hazard and that exact-model execution on another provider never triggers it.
 */
final class PaidCheckFakeAiClientProvider extends AbstractApiProvider {

	public const PROVIDER_ID = 'aiw-paid-check';

	public const BASE_URL = 'https://paid-check-ai.example.test/v1';

	/**
	 * Base API URL (always intercepted by pre_http_request in tests).
	 *
	 * @return string
	 */
	protected static function baseUrl(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return self::BASE_URL;
	}

	/**
	 * Creates a fake text model bound to this provider.
	 *
	 * @param ModelMetadata    $model_metadata    Model metadata.
	 * @param ProviderMetadata $provider_metadata Provider metadata.
	 * @return ModelInterface
	 */
	protected static function createModel( ModelMetadata $model_metadata, ProviderMetadata $provider_metadata ): ModelInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new FakeAiClientTextGenerationModel( $model_metadata, $provider_metadata );
	}

	/**
	 * Provider metadata.
	 *
	 * @return ProviderMetadata
	 */
	protected static function createProviderMetadata(): ProviderMetadata { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new ProviderMetadata(
			self::PROVIDER_ID,
			'AIW Paid-Check Fake Provider',
			ProviderTypeEnum::cloud(),
			'https://paid-check-ai.example.test/keys',
			RequestAuthenticationMethod::apiKey(),
			'Fake provider using GenerateTextApiBasedProviderAvailability for tests.'
		);
	}

	/**
	 * Uses the SDK's GenerateTextApiBasedProviderAvailability, forwarding registry transporter and
	 * authentication to the probe model so isConfigured() executes a real 1-token chat/completions POST.
	 *
	 * @return ProviderAvailabilityInterface
	 */
	protected static function createProviderAvailability(): ProviderAvailabilityInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$probe_metadata = new ModelMetadata(
			'paid-probe',
			'Paid Probe Model',
			array( CapabilityEnum::textGeneration() ),
			array(
				new SupportedOption( OptionEnum::maxTokens() ),
				new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
			)
		);
		$probe_model    = new FakeAiClientTextGenerationModel( $probe_metadata, self::metadata() );

		return new class( $probe_model ) extends GenerateTextApiBasedProviderAvailability implements WithHttpTransporterInterface, WithRequestAuthenticationInterface {

			/**
			 * Probe model used by the parent availability class.
			 *
			 * @var FakeAiClientTextGenerationModel
			 */
			private FakeAiClientTextGenerationModel $probe_model;

			/**
			 * Creates the availability checker.
			 *
			 * @param FakeAiClientTextGenerationModel $probe_model Probe model.
			 */
			public function __construct( FakeAiClientTextGenerationModel $probe_model ) {
				$this->probe_model = $probe_model;
				parent::__construct( $probe_model );
			}

			/**
			 * Forwards transporter injection to the probe model.
			 *
			 * @param HttpTransporterInterface $http_transporter HTTP transporter.
			 * @return void
			 */
			public function setHttpTransporter( HttpTransporterInterface $http_transporter ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				$this->probe_model->setHttpTransporter( $http_transporter );
			}

			/**
			 * Returns the probe model's HTTP transporter.
			 *
			 * @return HttpTransporterInterface
			 */
			public function getHttpTransporter(): HttpTransporterInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				return $this->probe_model->getHttpTransporter();
			}

			/**
			 * Forwards authentication injection to the probe model.
			 *
			 * @param RequestAuthenticationInterface $request_authentication Authentication.
			 * @return void
			 */
			public function setRequestAuthentication( RequestAuthenticationInterface $request_authentication ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				$this->probe_model->setRequestAuthentication( $request_authentication );
			}

			/**
			 * Returns the probe model's authentication.
			 *
			 * @return RequestAuthenticationInterface
			 */
			public function getRequestAuthentication(): RequestAuthenticationInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
				return $this->probe_model->getRequestAuthentication();
			}
		};
	}

	/**
	 * Model directory for this fake provider.
	 *
	 * @return ModelMetadataDirectoryInterface
	 */
	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new FakeAiClientModelMetadataDirectory( self::PROVIDER_ID );
	}
}
