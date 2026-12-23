<?php
/**
 * A schema operation that was refused or did not complete.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A schema operation that was refused or did not complete. Messages are written by the plugin and
 * name tables and columns, never row values.
 */
final class SchemaRefused extends RuntimeException {
}
