<?php
/**
 * The user may not do this.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Exception;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/**
 * The user may not do this.
 */
final class Forbidden extends RuntimeException {
}
