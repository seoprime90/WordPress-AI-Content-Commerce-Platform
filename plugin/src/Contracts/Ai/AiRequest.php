<?php
/**
 * One request to the gateway.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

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
		public readonly string $taskId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly int $userId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $instructions,
		public readonly string $input,
		public readonly int $maxOutputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly OutputKind $outputKind = OutputKind::Text, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?array $jsonSchema = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?float $temperature = null,
		public readonly string $language = '',
		public readonly ?string $idempotencyKey = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly array $context = array(),
	) {
		if ( '' === $taskId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A request needs a task.' );
		}

		if ( $userId < 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A user id cannot be negative.' );
		}

		if ( $maxOutputTokens < 1 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'The output limit must be positive.' );
		}

		if ( OutputKind::Json === $outputKind && null === $jsonSchema ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'JSON output needs a schema.' );
		}

		if ( '' === $idempotencyKey ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'An idempotency key cannot be empty.' );
		}
	}
}
