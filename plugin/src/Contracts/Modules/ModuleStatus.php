<?php
/**
 * A module's state and why.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * A module's state and why.
 */
final class ModuleStatus {

	/**
	 * Creates a status.
	 *
	 * @param ModuleState $state  State.
	 * @param string      $reason Why, empty when active.
	 */
	public function __construct(
		public readonly ModuleState $state,
		public readonly string $reason = '',
	) {
	}
}
