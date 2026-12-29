<?php
/**
 * Test double for Permissions with explicit user-to-capability grants.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Budget;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Permissions\Permissions;

/**
 * Grants capabilities by explicit user id map.
 */
final class StubPermissions implements Permissions {

	/**
	 * Map of user id => list of capabilities.
	 *
	 * @var array<int, string[]>
	 */
	private array $grants;

	/**
	 * Creates the stub.
	 *
	 * @param array<int, string[]> $grants User id => capability list.
	 */
	public function __construct( array $grants = array() ) {
		$this->grants = $grants;
	}

	/**
	 * Whether the user holds the capability.
	 *
	 * @param int      $userId     User id.
	 * @param string   $capability Capability.
	 * @param int|null $objectId   Unused object id.
	 * @return bool
	 */
	public function allows( int $userId, string $capability, ?int $objectId = null ): bool { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return in_array( $capability, $this->grants[ $userId ] ?? array(), true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	}

	/**
	 * Throws Forbidden when not allowed.
	 *
	 * @param int      $userId     User id.
	 * @param string   $capability Capability.
	 * @param int|null $objectId   Unused object id.
	 * @return void
	 * @throws Forbidden When not allowed.
	 */
	public function require( int $userId, string $capability, ?int $objectId = null ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		if ( ! $this->allows( $userId, $capability, $objectId ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new Forbidden( 'Forbidden.' );
		}
	}
}
