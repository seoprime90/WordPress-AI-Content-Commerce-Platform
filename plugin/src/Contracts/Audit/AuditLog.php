<?php
/**
 * Records who changed what. A failed write stops a consequential change.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Audit;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * Records who changed what. A failed write stops a consequential change.
 */
interface AuditLog {

	/**
	 * Writes one record.
	 *
	 * @param int                  $actorId Acting user.
	 * @param string               $action  What happened.
	 * @param ObjectRef            $target  The object.
	 * @param array<string, mixed> $before  Safe values before.
	 * @param array<string, mixed> $after   Safe values after.
	 * @return void
	 */
	public function record(
		int $actorId,
		string $action,
		ObjectRef $target,
		array $before = array(),
		array $after = array(),
	): void;
}
