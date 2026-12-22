<?php
/**
 * A service needs itself to be built.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Exception;

defined( 'ABSPATH' ) || exit;

/**
 * A service needs itself to be built.
 */
final class CircularDependency extends ContainerError {
}
