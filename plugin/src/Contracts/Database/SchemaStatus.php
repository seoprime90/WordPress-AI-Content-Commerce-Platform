<?php
/**
 * Read access to schema state.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Read access to schema state (ADR-024). AI requests need both "core" and "gateway" to be Ready;
 * any other answer, or an error while asking, refuses.
 */
interface SchemaStatus {

	/**
	 * State of one component.
	 *
	 * @param string $component "core", "gateway" or a module id.
	 * @return SchemaState
	 */
	public function state( string $component ): SchemaState;
}
