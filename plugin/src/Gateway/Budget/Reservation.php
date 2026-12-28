<?php
/**
 * Committed budget reservation for one gateway attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\Price;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable handle for a committed row in ai_requests in state 'reserved'.
 */
final class Reservation {

	/**
	 * Creates a reservation handle.
	 *
	 * @param int        $attempt_id      Primary key in ai_requests.
	 * @param string     $request_uuid    Logical request UUID.
	 * @param int        $attempt_no      1-based attempt number.
	 * @param int        $user_id         User id (0 for system requests).
	 * @param bool       $costed          Whether this attempt incurs real cost.
	 * @param int        $reserved_micros Reserved micro-dollars held in counters.
	 * @param string     $site_period     Site monthly period key (YYYY-MM).
	 * @param string     $user_period     User daily period key (YYYY-MM-DD).
	 * @param Price|null $price           Price snapshot in force at reservation time.
	 * @param string     $created_at      UTC creation timestamp.
	 * @param string     $expires_at      UTC reservation expiry timestamp.
	 */
	public function __construct(
		public readonly int $attempt_id,
		public readonly string $request_uuid,
		public readonly int $attempt_no,
		public readonly int $user_id,
		public readonly bool $costed,
		public readonly int $reserved_micros,
		public readonly string $site_period,
		public readonly string $user_period,
		public readonly ?Price $price,
		public readonly string $created_at,
		public readonly string $expires_at,
	) {
	}
}
