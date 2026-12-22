<?php
/**
 * What a module receives when it boots.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

use Aiw\Contracts\Container;

/**
 * What a module receives when it boots.
 */
final class Context {

	/**
	 * Creates a context.
	 *
	 * @param Container $services The container.
	 */
	public function __construct(
		public readonly Container $services,
	) {
	}
}
