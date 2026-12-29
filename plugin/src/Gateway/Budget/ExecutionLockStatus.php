<?php
/**
 * Snapshot of the site-wide execution lock and spending lock state.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Describes whether the execution lock exists, who holds it, its age, and how many attempts are blocking.
 */
final class ExecutionLockStatus {

	/**
	 * Creates a lock status snapshot.
	 *
	 * @param bool        $exists            Whether the execution lock row exists in ai_counters.
	 * @param bool        $held              Whether a costed attempt currently holds the execution lock.
	 * @param int         $holder_attempt_id Holding attempt id, or 0 when free/missing.
	 * @param string|null $held_since        UTC timestamp when acquired, or null.
	 * @param int|null    $age_seconds       Seconds the lock has been held, or null.
	 * @param int         $blocking_count    Number of rows in ai_requests with blocking = 1.
	 */
	public function __construct(
		public readonly bool $exists,
		public readonly bool $held,
		public readonly int $holder_attempt_id,
		public readonly ?string $held_since,
		public readonly ?int $age_seconds,
		public readonly int $blocking_count,
	) {
	}
}
