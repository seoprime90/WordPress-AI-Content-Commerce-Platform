<?php
/**
 * Signals an unrecoverable database error inside a ledger transaction.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a guarded database statement or commit fails.
 */
final class TransactionFailedException extends RuntimeException {
}
