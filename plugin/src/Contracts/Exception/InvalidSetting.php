<?php
/**
 * A setting or value was refused.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Exception;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * A setting or value was refused. Never carries the refused value or an undeclared key, either of
 * which could be a secret.
 */
final class InvalidSetting extends InvalidArgumentException {

	/**
	 * Creates the error.
	 *
	 * @param string   $message What was wrong.
	 * @param string[] $fields  Declared names whose values were refused.
	 */
	public function __construct(
		string $message,
		public readonly array $fields = array(),
	) {
		parent::__construct( $message );
	}
}
