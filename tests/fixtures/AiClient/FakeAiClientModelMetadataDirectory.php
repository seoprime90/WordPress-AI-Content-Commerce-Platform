<?php
/**
 * Fake OpenAI-compatible model metadata directory for AI Client proof tests. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\AiClient;

use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;

/**
 * Lists fake models from an intercepted OpenAI-compatible /models endpoint.
 */
final class FakeAiClientModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory {

	/**
	 * Base URL builder for the owning provider.
	 *
	 * @var string
	 */
	private string $provider_id;

	/**
	 * Creates a directory for the given fake provider id.
	 *
	 * @param string $provider_id Fake provider id.
	 */
	public function __construct( string $provider_id = FakeAiClientProvider::PROVIDER_ID ) {
		$this->provider_id = $provider_id;
	}

	/**
	 * Separates cache keys per fake provider id.
	 *
	 * @return string
	 */
	protected function getBaseCacheKey(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return parent::getBaseCacheKey() . '_' . md5( $this->provider_id );
	}

	/**
	 * Creates the GET /models request.
	 *
	 * @param HttpMethodEnum                     $method  HTTP method.
	 * @param string                             $path    Relative API path.
	 * @param array<string, string|list<string>> $headers Request headers.
	 * @param string|array<string, mixed>|null   $data    Request data.
	 * @return Request
	 */
	protected function createRequest( HttpMethodEnum $method, string $path, array $headers = array(), $data = null ): Request { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$url = PaidCheckFakeAiClientProvider::PROVIDER_ID === $this->provider_id
			? PaidCheckFakeAiClientProvider::url( $path )
			: FakeAiClientProvider::url( $path );

		return new Request( $method, $url, $headers, $data );
	}

	/**
	 * Parses OpenAI-style {"data": [{"id": "...", ...}]} model listings.
	 *
	 * @param Response $response HTTP response.
	 * @return list<ModelMetadata>
	 */
	protected function parseResponseToModelMetadataList( Response $response ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$data   = $response->getData();
		$items  = is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		$models = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_string( $item['id'] ) ) {
				continue;
			}

			$id            = $item['id'];
			$name          = isset( $item['name'] ) && is_string( $item['name'] ) ? $item['name'] : $id;
			$supports_json = ! isset( $item['supports_json'] ) || (bool) $item['supports_json'];

			$options = array(
				new SupportedOption( OptionEnum::systemInstruction() ),
				new SupportedOption( OptionEnum::maxTokens() ),
				new SupportedOption( OptionEnum::temperature() ),
				new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
			);

			if ( $supports_json ) {
				$options[] = new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain', 'application/json' ) );
				$options[] = new SupportedOption( OptionEnum::outputSchema() );
			} else {
				$options[] = new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain' ) );
			}

			$models[] = new ModelMetadata(
				$id,
				$name,
				array( CapabilityEnum::textGeneration() ),
				$options
			);
		}

		return $models;
	}
}
