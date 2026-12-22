<?php
/**
 * One request to the gateway.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * One request to the gateway.
 */
final class AiRequest {

	/**
	 * Creates a request.
	 *
	 * @param string                    $taskId          Task.
	 * @param int                       $userId          User, or 0 for system maintenance.
	 * @param string                    $instructions    Instructions.
	 * @param string                    $input           Input text.
	 * @param int                       $maxOutputTokens Output limit; required.
	 * @param OutputKind                $outputKind      Output.
	 * @param array<string, mixed>|null $jsonSchema      Schema for JSON output.
	 * @param ?float                    $temperature     Temperature.
	 * @param string                    $language        Language code.
	 * @param ?string                   $idempotencyKey  Stops a repeat from calling the provider again.
	 * @param array<string, mixed>      $context         What went into the request, for the record.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $taskId,
		public readonly int $userId,
		public readonly string $instructions,
		public readonly string $input,
		public readonly int $maxOutputTokens,
		public readonly OutputKind $outputKind = OutputKind::Text,
		public readonly ?array $jsonSchema = null,
		public readonly ?float $temperature = null,
		public readonly string $language = '',
		public readonly ?string $idempotencyKey = null,
		public readonly array $context = array(),
	) {
		if ( '' === $taskId ) {
			throw new InvalidArgumentException( 'A request needs a task.' );
		}

		if ( $userId < 0 ) {
			throw new InvalidArgumentException( 'A user id cannot be negative.' );
		}

		if ( $maxOutputTokens < 1 ) {
			throw new InvalidArgumentException( 'The output limit must be positive.' );
		}

		if ( OutputKind::Json === $outputKind && null === $jsonSchema ) {
			throw new InvalidArgumentException( 'JSON output needs a schema.' );
		}

		if ( '' === $idempotencyKey ) {
			throw new InvalidArgumentException( 'An idempotency key cannot be empty.' );
		}
	}
}
