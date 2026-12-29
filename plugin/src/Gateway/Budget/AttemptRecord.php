<?php
/**
 * Snapshot of one row from ai_requests.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use stdClass;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of an attempt row, used for idempotency checks and status/reconciliation queries.
 */
final class AttemptRecord {

	/**
	 * Creates a record.
	 *
	 * @param int         $id              Attempt id.
	 * @param string      $request_uuid    Logical request UUID.
	 * @param int         $attempt_no      1-based attempt number.
	 * @param int         $user_id         User id (0 for system/erased).
	 * @param string      $state           reserved, sent, unresolved, settled, or released.
	 * @param bool        $costed          Whether the attempt incurred real cost.
	 * @param int         $reserved_micros Reserved micro-dollars.
	 * @param int|null    $cost_micros     Recorded cost in micro-dollars, or null.
	 * @param string|null $cost_source     reported, estimated, unknown, provisional, or null.
	 * @param bool        $blocking        Whether this attempt blocks real requests.
	 * @param string|null $block_reason    over_reservation, unrecorded_outcome, or null.
	 * @param string      $site_period     Site monthly period key.
	 * @param string      $user_period     User daily period key.
	 * @param string      $created_at      UTC creation time.
	 * @param string|null $sent_at         UTC sent time.
	 * @param string|null $settled_at      UTC settled time.
	 * @param string|null $expires_at      UTC expiry/deadline time.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $request_uuid,
		public readonly int $attempt_no,
		public readonly int $user_id,
		public readonly string $state,
		public readonly bool $costed,
		public readonly int $reserved_micros,
		public readonly ?int $cost_micros,
		public readonly ?string $cost_source,
		public readonly bool $blocking,
		public readonly ?string $block_reason,
		public readonly string $site_period,
		public readonly string $user_period,
		public readonly string $created_at,
		public readonly ?string $sent_at,
		public readonly ?string $settled_at,
		public readonly ?string $expires_at,
	) {
	}

	/**
	 * Maps a database row object into an AttemptRecord.
	 *
	 * @param stdClass $row Row returned from ai_requests.
	 * @return self
	 */
	public static function from_row( stdClass $row ): self {
		return new self(
			(int) ( $row->id ?? 0 ),
			(string) ( $row->request_uuid ?? '' ),
			(int) ( $row->attempt_no ?? 0 ),
			(int) ( $row->user_id ?? 0 ),
			(string) ( $row->state ?? '' ),
			1 === (int) ( $row->costed ?? 1 ),
			(int) ( $row->reserved_micros ?? 0 ),
			isset( $row->cost_micros ) ? (int) $row->cost_micros : null,
			isset( $row->cost_source ) ? (string) $row->cost_source : null,
			1 === (int) ( $row->blocking ?? 0 ),
			isset( $row->block_reason ) ? (string) $row->block_reason : null,
			(string) ( $row->site_period ?? '' ),
			(string) ( $row->user_period ?? '' ),
			(string) ( $row->created_at ?? '' ),
			isset( $row->sent_at ) ? (string) $row->sent_at : null,
			isset( $row->settled_at ) ? (string) $row->settled_at : null,
			isset( $row->expires_at ) ? (string) $row->expires_at : null,
		);
	}
}
