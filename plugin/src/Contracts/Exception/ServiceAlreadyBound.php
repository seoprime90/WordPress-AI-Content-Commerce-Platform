<?php
/**
 * A service id can be bound only once.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Exception;

defined( 'ABSPATH' ) || exit;

/**
 * A service id can be bound only once.
 */
final class ServiceAlreadyBound extends ContainerError {
}
