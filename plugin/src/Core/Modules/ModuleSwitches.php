<?php
/**
 * Which modules the site owner switched off.
 *
 * @package Aiw
 */

namespace Aiw\Core\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Stores switched-off module ids in one option. A change applies from the next request. Callers check
 * the user's permission; no screen or route changes this yet.
 */
final class ModuleSwitches {

	public const OPTION = 'aiw_disabled_modules';

	/**
	 * Switched-off ids. A damaged value counts as none.
	 *
	 * @return string[]
	 */
	public function disabled(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * Switches a module off.
	 *
	 * @param string $id Module id.
	 * @return void
	 */
	public function disable( string $id ): void {
		update_option( self::OPTION, array_values( array_unique( array_merge( $this->disabled(), array( $id ) ) ) ) );
	}

	/**
	 * Switches a module on again.
	 *
	 * @param string $id Module id.
	 * @return void
	 */
	public function enable( string $id ): void {
		update_option( self::OPTION, array_values( array_diff( $this->disabled(), array( $id ) ) ) );
	}
}
