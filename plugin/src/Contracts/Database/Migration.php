<?php
/**
 * One additive, forward-only schema step.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Database;

defined( 'ABSPATH' ) || exit;

/**
 * One additive, forward-only schema step.
 */
interface Migration {

	/**
	 * Owner of the step: "core", "gateway" or a module id.
	 *
	 * @return string The component.
	 */
	public function component(): string;

	/**
	 * Version this step brings the component to.
	 *
	 * @return int The version.
	 */
	public function version(): int;

	/**
	 * Applies the step. Safe to run again.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void;

	/**
	 * Checks columns, indexes and engine.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool True when the schema is as expected.
	 */
	public function verify( SchemaBuilder $schema ): bool;
}
