<?php
/**
 * Verified execution lock lease for a sent attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Represents an attempt committed to state 'sent' whose execution lock ownership has been verified.
 */
final class ExecutionLease {

	/**
	 * Creates a verified lease.
	 *
	 * @param Reservation $reservation       Underlying reservation.
	 * @param string|null $token             Random holder token (non-null for costed attempts, null for non-costed).
	 * @param string      $sent_at           UTC timestamp when marked sent.
	 * @param string      $expires_at        UTC deadline (request timeout + 60 s).
	 * @param int         $send_by_timestamp Unix timestamp deadline to start the provider call (acquired + 10 s).
	 * @param int         $connection_id     MySQL/MariaDB CONNECTION_ID() that committed and verified the lock.
	 */
	public function __construct(
		public readonly Reservation $reservation,
		public readonly ?string $token,
		public readonly string $sent_at,
		public readonly string $expires_at,
		public readonly int $send_by_timestamp,
		public readonly int $connection_id,
	) {
	}

	/**
	 * Attempt id in ai_requests.
	 *
	 * @return int
	 */
	public function attempt_id(): int {
		return $this->reservation->attempt_id;
	}
}
