<?php
/**
 * Base class for container failures.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Exception;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/**
 * Base class for container failures.
 */
abstract class ContainerError extends RuntimeException {
}
