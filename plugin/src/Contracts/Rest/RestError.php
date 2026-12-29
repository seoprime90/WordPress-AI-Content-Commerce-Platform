<?php
/**
 * An expected REST failure.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Rest;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by a route handler. The message is sent to the caller, so it must not hold anything internal.
 */
final class RestError extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $error   Stable aiw_* code.
	 * @param string $message Safe message.
	 * @param int    $status  HTTP status.
	 */
	public function __construct( public readonly string $error, string $message, public readonly int $status ) {
		parent::__construct( $message );
	}
}
