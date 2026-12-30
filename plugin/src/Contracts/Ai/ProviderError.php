<?php
/**
 * A failed provider call.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/**
 * A failed provider call.
 */
final class ProviderError extends RuntimeException {

	/**
	 * Creates an error.
	 *
	 * @param ErrorClass  $errorClass        Kind of failure.
	 * @param bool        $mayHaveBeenBilled False only when it certainly was not billed.
	 * @param string      $message           Already redacted.
	 * @param ?int        $httpStatus        HTTP status, or null.
	 * @param ?TokenUsage $usage            Tokens the unusable reply reported, or null.
	 */
	public function __construct(
		public readonly ErrorClass $errorClass, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly bool $mayHaveBeenBilled, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		string $message,
		public readonly ?int $httpStatus = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?TokenUsage $usage = null,
	) {
		parent::__construct( $message );
	}
}
