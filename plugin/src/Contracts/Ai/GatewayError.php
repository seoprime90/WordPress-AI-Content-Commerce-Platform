<?php
/**
 * A request the gateway did not complete.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/**
 * A request the gateway did not complete.
 */
final class GatewayError extends RuntimeException {

	/**
	 * Creates an error.
	 *
	 * @param GatewayErrorCode $error             Why.
	 * @param string           $message           Safe to show.
	 * @param ?int             $retryAfterSeconds When to try again, or null.
	 */
	public function __construct(
		public readonly GatewayErrorCode $error,
		string $message,
		public readonly ?int $retryAfterSeconds = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	) {
		parent::__construct( $message );
	}
}
