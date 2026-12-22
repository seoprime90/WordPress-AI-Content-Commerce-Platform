<?php
/**
 * A failed provider call.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use RuntimeException;

/**
 * A failed provider call.
 */
final class ProviderError extends RuntimeException {

	/**
	 * Creates an error.
	 *
	 * @param ErrorClass $errorClass        Kind of failure.
	 * @param bool       $mayHaveBeenBilled False only when it certainly was not billed.
	 * @param string     $message           Already redacted.
	 * @param ?int       $httpStatus        HTTP status, or null.
	 */
	public function __construct(
		public readonly ErrorClass $errorClass,
		public readonly bool $mayHaveBeenBilled,
		string $message,
		public readonly ?int $httpStatus = null,
	) {
		parent::__construct( $message );
	}
}
