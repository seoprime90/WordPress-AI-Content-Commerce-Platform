<?php
/**
 * The declared settings of one module.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * The declared settings of one module.
 *
 * PROVISIONAL (risk R23): this shape is a proposal, not approved architecture. AIW-302 must
 * confirm or replace it before building on it.
 */
final class Schema {

	/**
	 * Fields by name.
	 *
	 * @var array<string, SettingField>
	 */
	private array $fields = array();

	/**
	 * Creates a schema.
	 *
	 * @param SettingField ...$fields The fields.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct( SettingField ...$fields ) {
		foreach ( $fields as $field ) {
			if ( isset( $this->fields[ $field->name ] ) ) {
				throw new InvalidArgumentException( 'A setting is declared twice.' );
			}
			$this->fields[ $field->name ] = $field;
		}
	}

	/**
	 * A field by name.
	 *
	 * @param string $name Key.
	 * @return SettingField|null The field, or null.
	 */
	public function field( string $name ): ?SettingField {
		return $this->fields[ $name ] ?? null;
	}
}
