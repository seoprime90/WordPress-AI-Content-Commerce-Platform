<?php
/**
 * Capability checks by explicit user id. Never reads the current user.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Permissions;

defined( 'ABSPATH' ) || exit;

use Aiw\Contracts\Exception\Forbidden;

/**
 * Capability checks by explicit user id. Never reads the current user.
 */
interface Permissions {

	/**
	 * Whether the user has the capability.
	 *
	 * @param int      $userId     User id.
	 * @param string   $capability Capability.
	 * @param int|null $objectId   Object the check is about.
	 * @return bool False for unknown users and capabilities.
	 */
	public function allows( int $userId, string $capability, ?int $objectId = null ): bool; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

	/**
	 * Fails unless the user has the capability.
	 *
	 * @param int      $userId     User id.
	 * @param string   $capability Capability.
	 * @param int|null $objectId   Object the check is about.
	 * @return void
	 * @throws Forbidden When the user may not.
	 */
	public function require( int $userId, string $capability, ?int $objectId = null ): void; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
}
