<?php
/**
 * Fake OpenAI-compatible text generation model for AI Client proof tests. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\AiClient;

use Error;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleTextGenerationModel;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;

/**
 * Text generation model backed by the SDK's OpenAI-compatible base class.
 */
final class FakeAiClientTextGenerationModel extends AbstractOpenAiCompatibleTextGenerationModel {

	/**
	 * Optional PHP Error to throw on the next generate call (reset automatically).
	 *
	 * @var Error|null
	 */
	public static ?Error $next_php_error = null;

	/**
	 * Optional thought-token count to attach in parseResponseToGenerativeAiResult() for one call.
	 *
	 * @var int|null
	 */
	public static ?int $next_thought_tokens = null;

	/**
	 * Timeout of the last request built.
	 *
	 * @var float|null
	 */
	public static ?float $last_timeout = null;

	/**
	 * Resets per-test hooks.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$next_php_error      = null;
		self::$next_thought_tokens = null;
		self::$last_timeout        = null;
	}

	/**
	 * Creates an API request with the model's configured request options (including timeout).
	 *
	 * @param HttpMethodEnum                     $method  HTTP method.
	 * @param string                             $path    Relative API path.
	 * @param array<string, string|list<string>> $headers Request headers.
	 * @param string|array<string, mixed>|null   $data    Request body or query data.
	 * @return Request
	 * @throws Error When a test requests a simulated PHP Error.
	 */
	protected function createRequest( HttpMethodEnum $method, string $path, array $headers = array(), $data = null ): Request { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		if ( null !== self::$next_php_error ) {
			$error                = self::$next_php_error;
			self::$next_php_error = null;
			throw $error;
		}

		$base_url = PaidCheckFakeAiClientProvider::PROVIDER_ID === $this->providerMetadata()->getId()
			? PaidCheckFakeAiClientProvider::url( $path )
			: FakeAiClientProvider::url( $path );

		self::$last_timeout = $this->getRequestOptions()?->getTimeout();

		return new Request( $method, $base_url, $headers, $data, $this->getRequestOptions() );
	}

	/**
	 * Delegates to the SDK base parser, optionally attaching thought tokens when a test asks to prove DTO support.
	 *
	 * @param Response $response HTTP response.
	 * @return GenerativeAiResult
	 */
	protected function parseResponseToGenerativeAiResult( Response $response ): GenerativeAiResult { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$result = parent::parseResponseToGenerativeAiResult( $response );

		if ( null === self::$next_thought_tokens ) {
			return $result;
		}

		$thought_tokens            = self::$next_thought_tokens;
		self::$next_thought_tokens = null;
		$usage                     = $result->getTokenUsage();

		return new GenerativeAiResult(
			$result->getId(),
			$result->getCandidates(),
			new TokenUsage(
				$usage->getPromptTokens(),
				$usage->getCompletionTokens(),
				$usage->getTotalTokens(),
				$thought_tokens
			),
			$result->getProviderMetadata(),
			$result->getModelMetadata(),
			$result->getAdditionalData()
		);
	}
}
