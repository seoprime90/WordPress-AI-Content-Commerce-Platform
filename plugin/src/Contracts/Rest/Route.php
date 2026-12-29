<?php
/**
 * REST route definition.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Rest;

use Closure;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One route under aiw/v1. It cannot be built without a capability.
 */
final class Route {

	/**
	 * Constructor.
	 *
	 * @param string                              $method       HTTP method.
	 * @param string                              $path         Path below aiw/v1, starting with a slash; may hold named groups.
	 * @param array<string, array<string, mixed>> $args         Argument schema by name, as register_rest_route() takes it. Others are rejected.
	 * @param string[]                            $capabilities Every one is required.
	 * @param Closure                             $handler      Given the validated arguments and the user id; returns the response data.
	 * @param Closure|null                        $owner        Given the arguments, the user id that owns the object or null. The owner
	 *                                                          needs no capability.
	 * @throws InvalidArgumentException When no capability, or one that is not ours, is named.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $path,
		public readonly array $args,
		public readonly array $capabilities,
		public readonly Closure $handler,
		public readonly ?Closure $owner = null,
	) {
		if ( ! $capabilities || preg_grep( '/^aiw_[a-z0-9_]+$/', $capabilities ) !== $capabilities ) {
			throw new InvalidArgumentException( 'A route needs at least one platform capability.' );
		}
	}
}
