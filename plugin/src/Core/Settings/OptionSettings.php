<?php
/**
 * Settings kept in WordPress options.
 *
 * @package Aiw
 */

namespace Aiw\Core\Settings;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Exception\InvalidSetting;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\Settings;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * One option per module, `aiw_<module>_settings`. Values are checked when written and again when
 * read, so what another route put into the option is never served.
 */
final class OptionSettings implements Settings {

	/**
	 * Declared schemas by module.
	 *
	 * @var array<string, Schema>
	 */
	private $schemas = array();

	/**
	 * Creates the service.
	 *
	 * @param Permissions   $permissions Guards writes.
	 * @param Redactor      $redactor    Cleans what is audited.
	 * @param Logger        $logger      Reports unusable stored values.
	 * @param AuditLog|null $audit       Null leaves changes unrecorded; the kernel always passes one.
	 */
	public function __construct(
		private readonly Permissions $permissions,
		private readonly Redactor $redactor,
		private readonly Logger $logger,
		private readonly ?AuditLog $audit = null
	) {
	}

	/**
	 * Declares a module's settings. The first declaration stands.
	 *
	 * @param string $module Module id.
	 * @param Schema $schema The schema.
	 * @return void
	 * @throws InvalidSetting When the id is not valid or already has settings.
	 */
	public function declare( string $module, Schema $schema ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}\z/', $module ) || isset( $this->schemas[ $module ] ) ) {
			throw new InvalidSetting( 'Settings can be declared once, for a valid module id.' );
		}

		$this->schemas[ $module ] = $schema;
	}

	/**
	 * A stored value, or the default when unset or unusable.
	 *
	 * @param string $module Module id.
	 * @param string $key    Key.
	 * @return mixed
	 * @throws InvalidSetting When the setting is not declared.
	 */
	public function get( string $module, string $key ): mixed {
		$field = $this->schema( $module )->field( $key );

		if ( null === $field ) {
			throw new InvalidSetting( 'Unknown setting.' );
		}

		$stored = get_option( self::option( $module ), array() );

		if ( ! is_array( $stored ) ) {
			$this->report( $module, $field );
			return $field->defaultValue; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! array_key_exists( $key, $stored ) ) {
			return $field->defaultValue; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! $field->accepts( $stored[ $key ] ) ) {
			$this->report( $module, $field );
			return $field->defaultValue; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return $stored[ $key ];
	}

	/**
	 * Saves values. Everything is checked before anything is written.
	 *
	 * @param string               $module  Module id.
	 * @param array<string, mixed> $values  New values.
	 * @param int                  $actorId User making the change.
	 * @return void
	 * @throws InvalidSetting   When any key or value is refused.
	 * @throws RuntimeException When the option could not be saved.
	 */
	public function update( string $module, array $values, int $actorId ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		$schema = $this->schema( $module );

		// Before looking at the values, so a refused user learns nothing about them.
		$this->permissions->require( $actorId, $schema->capability ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

		$refused = array();

		foreach ( $values as $key => $value ) {
			$field = $schema->field( (string) $key );

			if ( null === $field ) {
				throw new InvalidSetting( 'Unknown setting.' );
			}

			if ( ! $field->accepts( $value ) ) {
				$refused[] = $field->name;
			}
		}

		if ( array() !== $refused ) {
			throw new InvalidSetting( 'Invalid value.', $refused ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; declared names from code.
		}

		$option = self::option( $module );
		$stored = get_option( $option, array() );
		$stored = is_array( $stored ) ? $stored : array();

		// Keys this version does not declare are kept; unusable declared values are dropped.
		foreach ( $schema->fields() as $name => $field ) {
			if ( array_key_exists( $name, $stored ) && ! $field->accepts( $stored[ $name ] ) ) {
				unset( $stored[ $name ] );
			}
		}

		$before = array();
		$after  = array();

		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, $stored ) || $stored[ $key ] !== $value ) {
				$before[ $key ] = array_key_exists( $key, $stored ) ? $stored[ $key ] : $schema->field( $key )?->defaultValue;
				$after[ $key ]  = $value;
			}
		}

		if ( array() === $after ) {
			return;
		}

		// First, so that a change that cannot be recorded does not happen.
		$this->audit?->record(
			$actorId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			'settings.updated',
			new ObjectRef( 'settings', $module ),
			(array) $this->redactor->redact( $before ),
			(array) $this->redactor->redact( $after )
		);

		$next = array_merge( $stored, $after );

		if ( ! update_option( $option, $next, $schema->autoload ) && get_option( $option ) !== $next ) {
			throw new RuntimeException( 'Settings could not be saved.' );
		}
	}

	/**
	 * The schema of a module.
	 *
	 * @param string $module Module id.
	 * @return Schema
	 * @throws InvalidSetting When the module declared none.
	 */
	private function schema( string $module ): Schema {
		if ( ! isset( $this->schemas[ $module ] ) ) {
			throw new InvalidSetting( 'No settings are declared for this module.' );
		}

		return $this->schemas[ $module ];
	}

	/**
	 * Says which stored value is unusable, never what it holds.
	 *
	 * @param string       $module Module id.
	 * @param SettingField $field  The field.
	 * @return void
	 */
	private function report( string $module, SettingField $field ): void {
		$this->logger->log(
			'warning',
			'settings',
			'A stored value is invalid; the default is used.',
			array(
				'module'  => $module,
				'setting' => $field->name,
			)
		);
	}

	/**
	 * Option name of a module.
	 *
	 * @param string $module Module id.
	 * @return string
	 */
	private static function option( string $module ): string {
		return 'aiw_' . $module . '_settings';
	}
}
