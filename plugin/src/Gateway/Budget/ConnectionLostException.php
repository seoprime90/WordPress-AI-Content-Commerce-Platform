<?php
/**
 * Signals that the database connection was lost or replaced during a ledger transaction.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when wpdb silently reconnects mid-transaction or during commit.
 */
final class ConnectionLostException extends RuntimeException {
}
