<?php
/**
 * Runs text requests through the WordPress AI Client.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Adapters\WpAiClient;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\ProviderAdapter;
use Aiw\Contracts\Ai\ProviderError;
use Aiw\Contracts\Ai\ProviderResult;
use Aiw\Contracts\Ai\ProviderWarning;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Closure;
use Throwable;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WP_AI_Client_Prompt_Builder;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Runs text requests through the WordPress AI Client.
 *
 * Only the exact model is ever named: every unscoped support or availability call can send a paid
 * request on some providers (AIW-701, E10). Keys and AI Client events are never touched.
 */
final class WpAiClientAdapter implements ProviderAdapter {

	/**
	 * Adapter id, and the id of the warning a user acknowledges.
	 */
	private const ID = 'ai-client';

	/**
	 * Raise when the warning text changes: everyone must then accept it again.
	 */
	private const WARNING_REVISION = '1';

	/**
	 * Transient holding the discovered models.
	 */
	private const SNAPSHOT = 'aiw_ai_models';

	/**
	 * Longest listing every provider's models may take. It runs inside a request's time budget.
	 */
	private const DISCOVERY_SECONDS = 5;

	/**
	 * Creates the adapter.
	 *
	 * @param Redactor $redactor Applied to every error message.
	 * @param Logger   $logger   Receives discovery failures.
	 */
	public function __construct(
		private readonly Redactor $redactor,
		private readonly Logger $logger
	) {
	}

	/**
	 * Adapter id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Whether any provider offers a model. The provider's own availability check can be paid.
	 *
	 * @return bool
	 */
	public function isConfigured(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return wp_supports_ai() && array() !== $this->models();
	}

	/**
	 * Real providers charge.
	 *
	 * @return bool
	 */
	public function incursCost(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return true;
	}

	/**
	 * The warning in the reader's language.
	 *
	 * @return string
	 */
	public static function warning_text(): string {
		return __( 'Other active plugins on this site can read what you send through the WordPress AI Client and what the AI returns. This plugin cannot keep that content confidential from plugins that have the same WordPress access. Do not submit anything you would not want them to see.', 'aiw-platform' );
	}

	/**
	 * The same warning for every provider: other plugins can read prompts and results.
	 *
	 * @param string $provider Provider id.
	 * @return ProviderWarning
	 */
	public function warning( string $provider ): ProviderWarning {
		return new ProviderWarning( self::warning_text(), self::WARNING_REVISION );
	}

	/**
	 * Text models of every provider that lists them. Prices are not known here.
	 *
	 * Shortcut: kept for an hour, so a changed key shows up late; clear on key change once the
	 * settings screen exists. A provider with a fixed model list is listed even without a key.
	 *
	 * @return ModelInfo[]
	 */
	public function models(): array {
		$rows = get_transient( self::SNAPSHOT );

		if ( ! is_array( $rows ) ) {
			$rows = $this->within( self::DISCOVERY_SECONDS, fn() => $this->discover() );

			// An empty list is kept briefly, so a failing provider is not asked on every request.
			set_transient( self::SNAPSHOT, $rows, array() === $rows ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		}

		return array_map(
			static function ( array $row ): ModelInfo {
				return new ModelInfo( self::ID, $row[0], $row[1], $row[2] );
			},
			$rows
		);
	}

	/**
	 * Sends one request to exactly the named model.
	 *
	 * @param ModelInfo $model          Chosen model.
	 * @param AiRequest $request        What to send.
	 * @param int       $timeoutSeconds Seconds for the whole call.
	 * @return ProviderResult
	 * @throws ProviderError On any failure.
	 */
	public function execute( ModelInfo $model, AiRequest $request, int $timeoutSeconds ): ProviderResult { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return $this->within(
			$timeoutSeconds, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			fn() => $this->call( $model, $request, $timeoutSeconds ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		);
	}

	/**
	 * Holds every HTTP request made by some work to one shared time, and to no redirects. A provider
	 * add-on can raise the timeout itself, and each redirect would get its own.
	 *
	 * @param int     $seconds Time for all the requests together; a late one still gets a second.
	 * @param Closure $work    The work.
	 * @return mixed What the work returns.
	 */
	private function within( int $seconds, Closure $work ): mixed {
		$end   = hrtime( true ) + $seconds * 1000000000;
		$clamp = static function ( array $args ) use ( $end ): array {
			$args['timeout']     = max( 1, ( $end - hrtime( true ) ) / 1000000000 );
			$args['redirection'] = 0;

			return $args;
		};
		add_filter( 'http_request_args', $clamp, PHP_INT_MAX );

		try {
			return $work();
		} finally {
			remove_filter( 'http_request_args', $clamp, PHP_INT_MAX );
		}
	}

	/**
	 * Finds the model and asks it.
	 *
	 * @param ModelInfo $model   Chosen model.
	 * @param AiRequest $request What to send.
	 * @param int       $seconds Seconds allowed.
	 * @return ProviderResult
	 * @throws ProviderError On any failure.
	 */
	private function call( ModelInfo $model, AiRequest $request, int $seconds ): ProviderResult {
		$instance = $this->find( $model );

		try {
			$builder = $this->builder( $instance, $request, $seconds );
			$this->assert_can_run( $instance, $builder );
		} catch ( ProviderError $error ) {
			throw $error;
		} catch ( Throwable $thrown ) {
			throw $this->error( ErrorClass::Unknown, false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}

		try {
			$result = $builder->generate_text_result();

			if ( $result instanceof WP_Error ) {
				throw $this->from_wp_error( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
			}

			return $this->result( $result );
		} catch ( ProviderError $error ) {
			throw $error;
		} catch ( Throwable $thrown ) {
			// WordPress 7.0 lets a PHP error escape, possibly after the request was sent.
			throw $this->error( ErrorClass::Unknown, true, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}
	}

	/**
	 * Refuses, before anything is sent, a request the model cannot take or the site blocks.
	 *
	 * @param ModelInterface              $instance Model.
	 * @param WP_AI_Client_Prompt_Builder $builder  Built request.
	 * @return void
	 * @throws ProviderError When it cannot run.
	 */
	private function assert_can_run( ModelInterface $instance, WP_AI_Client_Prompt_Builder $builder ): void {
		$can_write = false;

		foreach ( $instance->metadata()->getSupportedCapabilities() as $capability ) {
			$can_write = $can_write || CapabilityEnum::TEXT_GENERATION === $capability->value;
		}

		// Local for a named model. It is also false when AI is blocked, so ask again without options.
		if ( $can_write && $builder->is_supported_for_text_generation() ) {
			return;
		}

		if ( ! $can_write || wp_ai_client_prompt( 'check' )->using_model( $instance )->is_supported_for_text_generation() ) {
			throw $this->error( ErrorClass::CapabilityNotSupported, false, 'The model does not support this request.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}

		throw $this->error( ErrorClass::SignIn, false, 'AI requests are blocked on this site.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
	}

	/**
	 * Lists models with the free model list call only.
	 *
	 * @return array<int, array{string, string, string[]}>
	 */
	private function discover(): array {
		$rows     = array();
		$registry = AiClient::defaultRegistry();

		foreach ( $registry->getRegisteredProviderIds() as $provider ) {
			try {
				$class = $registry->getProviderClassName( $provider );

				foreach ( $class::modelMetadataDirectory()->listModelMetadata() as $metadata ) {
					if ( '' === $metadata->getId() ) {
						continue;
					}

					$capabilities = array_map(
						static function ( $capability ): string {
							return $capability->value;
						},
						$metadata->getSupportedCapabilities()
					);

					if ( in_array( CapabilityEnum::TEXT_GENERATION, $capabilities, true ) ) {
						$rows[] = array( $provider, $metadata->getId(), $capabilities );
					}
				}
			} catch ( Throwable $thrown ) {
				$this->logger->log(
					'warning',
					'ai-client',
					'A provider did not list its models.',
					array(
						'provider' => $provider,
						'error'    => $thrown->getMessage(),
					)
				);
			}
		}

		return $rows;
	}

	/**
	 * Gets the model. This may fetch the model list, so nothing billable has been sent on failure.
	 *
	 * @param ModelInfo $model Chosen model.
	 * @return ModelInterface
	 * @throws ProviderError When the model cannot be had.
	 */
	private function find( ModelInfo $model ): ModelInterface {
		if ( self::ID !== $model->adapter ) {
			throw $this->error( ErrorClass::InvalidRequest, false, 'The model belongs to another adapter.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}

		try {
			$registry = AiClient::defaultRegistry();

			if ( ! $registry->hasProvider( $model->provider ) ) {
				throw $this->error( ErrorClass::SignIn, false, 'The provider is not installed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
			}

			return $registry->getProviderModel( $model->provider, $model->model );
		} catch ( ProviderError $error ) {
			throw $error;
		} catch ( ClientException $thrown ) {
			// ClientException extends InvalidArgumentException, so it is caught first.
			$status = (int) $thrown->getCode();
			$class  = match ( $status ) {
				401, 403 => ErrorClass::SignIn,
				429      => ErrorClass::RateLimited,
				default  => ErrorClass::InvalidRequest,
			};

			throw $this->error( $class, false, $thrown->getMessage(), $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( ServerException $thrown ) {
			throw $this->error( ErrorClass::ProviderDown, false, $thrown->getMessage(), (int) $thrown->getCode() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( ResponseException $thrown ) {
			throw $this->error( ErrorClass::BadOutput, false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( NetworkException $thrown ) {
			throw $this->error( $this->network_class( $thrown->getMessage() ), false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( \InvalidArgumentException $thrown ) {
			throw $this->error( ErrorClass::InvalidRequest, false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( \RuntimeException $thrown ) {
			// The SDK reports a missing key as "RequestAuthenticationInterface instance not set".
			$class = str_contains( $thrown->getMessage(), 'RequestAuthentication' ) ? ErrorClass::SignIn : ErrorClass::Unknown;

			throw $this->error( $class, false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		} catch ( Throwable $thrown ) {
			throw $this->error( ErrorClass::Unknown, false, $thrown->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}
	}

	/**
	 * Builds the prompt for one model.
	 *
	 * @param ModelInterface $instance Model.
	 * @param AiRequest      $request  What to send.
	 * @param int            $seconds  Seconds allowed.
	 * @return WP_AI_Client_Prompt_Builder
	 */
	private function builder( ModelInterface $instance, AiRequest $request, int $seconds ): WP_AI_Client_Prompt_Builder {
		$builder = wp_ai_client_prompt( $request->input )
			->using_model( $instance )
			->using_max_tokens( $request->maxOutputTokens ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			// The gateway's execution-lock deadline is counted from this, so a site default must not apply.
			->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => $seconds ) ) );

		if ( '' !== $request->instructions ) {
			$builder->using_system_instruction( $request->instructions );
		}

		if ( null !== $request->temperature ) {
			$builder->using_temperature( $request->temperature );
		}

		if ( OutputKind::Json === $request->outputKind ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$builder->as_json_response( $request->jsonSchema ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return $builder;
	}

	/**
	 * Turns the reply into our result.
	 *
	 * @param GenerativeAiResult $result Reply.
	 * @return ProviderResult
	 * @throws ProviderError When the reply cannot be used.
	 */
	private function result( GenerativeAiResult $result ): ProviderResult {
		if ( $result->getCandidates()[0]->getFinishReason()->isContentFilter() ) {
			throw $this->error( ErrorClass::ContentRefused, true, 'The provider refused the content.', usage: $this->usage( $result ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}

		try {
			$output = $result->toText();
		} catch ( \RuntimeException $thrown ) {
			throw $this->error( ErrorClass::BadOutput, true, $thrown->getMessage(), usage: $this->usage( $result ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted, never printed.
		}

		$reported = $result->getAdditionalData()['model'] ?? null;

		return new ProviderResult(
			$output,
			$this->usage( $result ),
			is_string( $reported ) && '' !== $reported ? $reported : $result->getModelMetadata()->getId(),
			'' !== $result->getId() ? $result->getId() : null
		);
	}

	/**
	 * Token counts, or null when both are unknown: providers report a missing count as zero.
	 * One known count is kept, because it may already prove an overage.
	 *
	 * @param GenerativeAiResult $result Reply.
	 * @return TokenUsage|null
	 */
	private function usage( GenerativeAiResult $result ): ?TokenUsage {
		$usage  = $result->getTokenUsage();
		$input  = $usage->getPromptTokens();
		$output = $usage->getCompletionTokens();

		if ( $input <= 0 && $output <= 0 ) {
			return null;
		}

		$input  = max( 0, $input );
		$output = max( 0, $output );

		$thought = $usage->getThoughtTokens() ?? 0;

		return new TokenUsage( $input, $output, $thought >= 0 && $thought <= $output ? $thought : 0 );
	}

	/**
	 * Classifies a failed generation. Anything unclear counts as possibly billed.
	 *
	 * @param WP_Error $error Error from the builder.
	 * @return ProviderError
	 */
	private function from_wp_error( WP_Error $error ): ProviderError {
		$data    = (array) $error->get_error_data();
		$status  = isset( $data['status'] ) ? (int) $data['status'] : null;
		$message = $error->get_error_message();

		switch ( $error->get_error_code() ) {
			case 'prompt_prevented':
				return $this->error( ErrorClass::SignIn, false, $message );

			case 'prompt_client_error':
				if ( 429 === $status ) {
					return $this->error( ErrorClass::RateLimited, true, $message, $status );
				}

				$class = 401 === $status || 403 === $status ? ErrorClass::SignIn : ErrorClass::InvalidRequest;

				return $this->error( $class, false, $message, $status );

			case 'prompt_invalid_argument':
				return $this->error( ErrorClass::InvalidRequest, false, $message );

			case 'prompt_token_limit_reached':
				// Output was generated up to the limit, so it may be charged.
				return $this->error( ErrorClass::InvalidRequest, true, $message );

			case 'prompt_upstream_server_error':
				return $this->error( ErrorClass::ProviderDown, true, $message, $status );

			case 'prompt_network_error':
				$class = $this->network_class( $message );

				return $this->error( $class, ErrorClass::Timeout === $class, $message );
		}

		$bad_reply = ResponseException::class === ( $data['exception_class'] ?? '' );

		return $this->error( $bad_reply ? ErrorClass::BadOutput : ErrorClass::Unknown, true, $message );
	}

	/**
	 * Network only when the message shows nothing was sent; otherwise a timeout.
	 *
	 * @param string $message Transport error.
	 * @return ErrorClass
	 */
	private function network_class( string $message ): ErrorClass {
		return 1 === preg_match( '/Could not resolve|Failed to connect|Connection refused/i', $message ) ? ErrorClass::Network : ErrorClass::Timeout;
	}

	/**
	 * A redacted provider error.
	 *
	 * @param ErrorClass      $error_class Class.
	 * @param bool            $billed      Whether it may have been billed.
	 * @param string          $message     Raw message.
	 * @param int|null        $status      HTTP status from the provider.
	 * @param TokenUsage|null $usage       Tokens the unusable reply reported.
	 * @return ProviderError
	 */
	private function error( ErrorClass $error_class, bool $billed, string $message, ?int $status = null, ?TokenUsage $usage = null ): ProviderError {
		return new ProviderError( $error_class, $billed, (string) $this->redactor->redact( $message ), $status, $usage );
	}
}
