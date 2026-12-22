<?php
/**
 * Schema-checked settings, one option per module. Never holds secrets.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * Schema-checked settings, one option per module. Never holds secrets.
 */
interface Settings {

	/**
	 * A value, or its declared default.
	 *
	 * @param string $module Module id.
	 * @param string $key    Key.
	 * @return mixed The value.
	 */
	public function get( string $module, string $key ): mixed;

	/**
	 * Validates and saves values. Invalid input is rejected whole.
	 *
	 * @param string               $module  Module id.
	 * @param array<string, mixed> $values  New values.
	 * @param int                  $actorId User making the change.
	 * @return void
	 */
	public function update( string $module, array $values, int $actorId ): void;

	/**
	 * Declares a module's settings.
	 *
	 * @param string $module Module id.
	 * @param Schema $schema The schema.
	 * @return void
	 */
	public function declare( string $module, Schema $schema ): void;
}
