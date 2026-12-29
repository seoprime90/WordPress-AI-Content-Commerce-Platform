<?php
/**
 * Snapshot of one row in the jobs table.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use Aiw\Contracts\Jobs\JobState;
use Aiw\Contracts\Jobs\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Internal representation of a persisted job row.
 */
final class JobRecord {

	/**
	 * Creates a job record.
	 *
	 * @param string               $uuid         Job uuid.
	 * @param string               $module       Owning module name.
	 * @param string               $type         Job type.
	 * @param array<string, mixed> $args         Validated id-only arguments.
	 * @param int|null             $user_id      Initiating user id, or null for system maintenance.
	 * @param JobState             $status       Current state.
	 * @param int                  $attempts     Attempts used so far.
	 * @param int                  $max_attempts Maximum attempts allowed.
	 * @param string|null          $lease_until  UTC datetime: lease expiry when running, earliest run time when queued.
	 * @param array<string, mixed> $cursor       Continuation cursor.
	 * @param int                  $progress     Percentage 0..100.
	 * @param string               $error        Redacted error message, or empty string.
	 * @param string               $created_at   UTC datetime created.
	 * @param string               $updated_at   UTC datetime last updated.
	 * @param string|null          $finished_at  UTC datetime finished, or null.
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly string $module,
		public readonly string $type,
		public readonly array $args,
		public readonly ?int $user_id,
		public readonly JobState $status,
		public readonly int $attempts,
		public readonly int $max_attempts,
		public readonly ?string $lease_until,
		public readonly array $cursor,
		public readonly int $progress,
		public readonly string $error,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $finished_at,
	) {
	}

	/**
	 * Projects this row to the public JobStatus contract.
	 *
	 * @return JobStatus
	 */
	public function to_status(): JobStatus {
		return new JobStatus(
			$this->uuid,
			$this->type,
			$this->status,
			$this->user_id,
			$this->attempts,
			max( 0, min( 100, $this->progress ) ),
			$this->error
		);
	}

	/**
	 * Creation timestamp as UTC unix seconds.
	 *
	 * @return int
	 */
	public function created_timestamp(): int {
		$ts = strtotime( $this->created_at . ' UTC' );

		return false === $ts ? 0 : $ts;
	}

	/**
	 * Lease/availability timestamp as UTC unix seconds, or null if unset.
	 *
	 * @return int|null
	 */
	public function lease_timestamp(): ?int {
		if ( null === $this->lease_until || '' === $this->lease_until ) {
			return null;
		}

		$ts = strtotime( $this->lease_until . ' UTC' );

		return false === $ts ? null : $ts;
	}
}
