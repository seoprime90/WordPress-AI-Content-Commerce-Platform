<?php
/**
 * Removes secrets from a value.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Removes secrets from a value before it is logged, stored or shown.
 */
interface Redactor {

	/**
	 * A copy that is safe to write down. Never throws.
	 *
	 * @param mixed $value Any value.
	 * @return mixed Scalars, null and arrays of them.
	 */
	public function redact( mixed $value ): mixed;
}
