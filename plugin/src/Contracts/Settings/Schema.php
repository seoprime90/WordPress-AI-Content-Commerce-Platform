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
 * The declared settings of one module, who may change them and whether they load on every request
 * (ADR-023).
 */
final class Schema {

	/**
	 * Capabilities that may guard settings.
	 */
	public const CAPABILITIES = array( 'aiw_manage', 'aiw_manage_ai' );

	/**
	 * Fields by name.
	 *
	 * @var array<string, SettingField>
	 */
	private array $fields = array();

	/**
	 * Creates a schema.
	 *
	 * @param mixed[]        $fields     SettingField instances; anything else is refused.
	 * @param string         $capability Needed to change them.
	 * @param bool           $autoload   False for large or rarely used settings.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		array $fields,
		public readonly string $capability = 'aiw_manage',
		public readonly bool $autoload = true,
	) {
		if ( ! in_array( $capability, self::CAPABILITIES, true ) ) {
			throw new InvalidArgumentException( 'Settings are guarded by aiw_manage or aiw_manage_ai.' );
		}

		foreach ( $fields as $field ) {
			if ( ! $field instanceof SettingField || isset( $this->fields[ $field->name ] ) ) {
				throw new InvalidArgumentException( 'A schema holds settings, each declared once.' );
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

	/**
	 * All fields, in declaration order.
	 *
	 * @return array<string, SettingField>
	 */
	public function fields(): array {
		return $this->fields;
	}
}
