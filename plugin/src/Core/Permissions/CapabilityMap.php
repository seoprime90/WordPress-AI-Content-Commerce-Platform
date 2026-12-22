<?php
/**
 * The role matrix.
 *
 * @package Aiw
 */

namespace Aiw\Core\Permissions;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Every capability the plugin knows, with the roles that get it by default: the core matrix from
 * the architecture, plus what running modules declare.
 */
final class CapabilityMap {

	/**
	 * Core capabilities and default roles (docs/architecture.md, section 3).
	 */
	public const CORE = array(
		'aiw_manage'                  => array( 'administrator' ),
		'aiw_manage_ai'               => array( 'administrator' ),
		'aiw_view_usage'              => array( 'administrator' ),
		'aiw_use_ai'                  => array( 'administrator', 'editor', 'shop_manager' ),
		'aiw_manage_skills'           => array( 'administrator' ),
		'aiw_import_products'         => array( 'administrator', 'shop_manager' ),
		'aiw_approve_product_changes' => array( 'administrator', 'shop_manager' ),
		'aiw_debug_capture'           => array( 'administrator' ),
	);

	/**
	 * Creates the matrix.
	 *
	 * @param Closure $declared Returns a list of what running modules declare.
	 */
	public function __construct( private readonly Closure $declared ) {
	}

	/**
	 * The whole matrix. A module can add `aiw_` capabilities but cannot change a core one.
	 *
	 * @return array<string, string[]> Capability mapped to default roles.
	 */
	public function all(): array {
		$added = array();

		foreach ( (array) ( $this->declared )() as $declaration ) {
			foreach ( (array) $declaration as $capability => $roles ) {
				if ( isset( self::CORE[ $capability ] ) || 1 !== preg_match( '/^aiw_[a-z0-9_]+$/', (string) $capability ) ) {
					continue;
				}

				$roles = array_filter( (array) $roles, static fn( $role ): bool => is_string( $role ) && '' !== $role );

				$added[ $capability ] = array_values( array_unique( array_merge( $added[ $capability ] ?? array(), $roles ) ) );
			}
		}

		return self::CORE + $added;
	}
}
