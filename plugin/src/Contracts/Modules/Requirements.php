<?php
/**
 * What a module needs before it can run.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * What a module needs before it can run.
 */
final class Requirements {

	/**
	 * Creates a requirement list.
	 *
	 * @param string[] $modules   Ids of modules that must be active.
	 * @param string[] $plugins   Plugin files that must be active.
	 * @param ?string  $wordpress Minimum WordPress version, or null.
	 */
	public function __construct(
		public readonly array $modules = array(),
		public readonly array $plugins = array(),
		public readonly ?string $wordpress = null,
	) {
	}
}
