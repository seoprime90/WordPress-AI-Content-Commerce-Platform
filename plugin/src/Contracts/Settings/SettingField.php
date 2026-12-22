<?php
/**
 * One declared setting.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * One declared setting.
 *
 * PROVISIONAL (risk R23): this shape is a proposal, not approved architecture. AIW-302 must
 * confirm or replace it before building on it.
 */
final class SettingField {

	/**
	 * Creates a field.
	 *
	 * @param string      $name         Key.
	 * @param SettingType $type         Type.
	 * @param mixed       $defaultValue Value used when unset.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $name,
		public readonly SettingType $type,
		public readonly mixed $defaultValue,
	) {
		if ( '' === $name ) {
			throw new InvalidArgumentException( 'A setting needs a name.' );
		}
	}
}
