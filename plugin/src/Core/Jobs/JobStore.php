<?php
/**
 * Persistence interface for the jobs table.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Internal storage abstraction for atomic job creation, claim, state transitions and sweeps.
 */
interface JobStore {

	/**
	 * Inserts a new queued job row.
	 *
	 * @param string               $uuid         Job uuid.
	 * @param string               $module       Module name.
	 * @param string               $type         Job type.
	 * @param array<string, mixed> $args         Validated id-only arguments.
	 * @param int|null             $user_id      Initiating user id or null for system maintenance.
	 * @param int                  $max_attempts Maximum attempts.
	 * @param int|null             $available_at Earliest UTC unix timestamp to run, or null for immediate.
	 * @param int                  $now          Current UTC unix timestamp.
	 * @return void
	 */
	public function insert(
		string $uuid,
		string $module,
		string $type,
		array $args,
		?int $user_id,
		int $max_attempts,
		?int $available_at,
		int $now
	): void;

	/**
	 * Looks up a job by uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return JobRecord|null
	 */
	public function find( string $uuid ): ?JobRecord;

	/**
	 * Atomically claims a due queued job by conditional update.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $lease_seconds Lease duration in seconds.
	 * @param int    $now           Current UTC unix timestamp.
	 * @return ClaimedJob|null Claimed handle, or null if not claimable.
	 */
	public function claim( string $uuid, int $lease_seconds, int $now ): ?ClaimedJob;

	/**
	 * Marks a claimed running job as succeeded.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param int        $now     Current UTC unix timestamp.
	 * @return bool True if the row still belonged to this claim and was updated.
	 */
	public function finish_succeeded( ClaimedJob $claimed, int $now ): bool;

	/**
	 * Marks a claimed running job as failed.
	 *
	 * @param ClaimedJob $claimed           Claimed handle.
	 * @param string     $error             Redacted error message.
	 * @param int        $now               Current UTC unix timestamp.
	 * @param int|null   $attempts_override Optional attempts value (e.g. when a defer hits max wait without consuming an attempt).
	 * @return bool True if the row still belonged to this claim and was updated.
	 */
	public function finish_failed( ClaimedJob $claimed, string $error, int $now, ?int $attempts_override = null ): bool;

	/**
	 * Returns a claimed running job back to queued (for continue, retry or defer).
	 *
	 * @param ClaimedJob                $claimed      Claimed handle.
	 * @param int|null                  $available_at Earliest UTC unix timestamp for next run, or null for immediate.
	 * @param array<string, mixed>|null $cursor       New cursor to persist, or null to preserve existing cursor.
	 * @param string|null               $error        Redacted error message to store, or null to clear/keep empty.
	 * @param int                       $attempts     Attempts value to write.
	 * @param int                       $now          Current UTC unix timestamp.
	 * @return bool True if the row still belonged to this claim and was updated.
	 */
	public function requeue(
		ClaimedJob $claimed,
		?int $available_at,
		?array $cursor,
		?string $error,
		int $attempts,
		int $now
	): bool;

	/**
	 * Cancels a job that is still queued or running.
	 *
	 * @param string $uuid Job uuid.
	 * @param int    $now  Current UTC unix timestamp.
	 * @return bool True if a non-final row was cancelled.
	 */
	public function cancel( string $uuid, int $now ): bool;

	/**
	 * Whether an unfinished system maintenance job of the given type already exists.
	 *
	 * @param string $type Job type.
	 * @return bool
	 */
	public function has_active_system_job( string $type ): bool;

	/**
	 * Lists running jobs whose lease has expired at or before $now.
	 *
	 * @param int $now   Current UTC unix timestamp.
	 * @param int $limit Maximum rows to return.
	 * @return JobRecord[]
	 */
	public function find_stale_running( int $now, int $limit ): array;

	/**
	 * Re-queues a stale running job if its lease coordinates still match.
	 *
	 * @param JobRecord $record Stale running record.
	 * @param int       $now    Current UTC unix timestamp.
	 * @return bool True if updated.
	 */
	public function requeue_stale( JobRecord $record, int $now ): bool;

	/**
	 * Fails a stale running job that has exhausted max attempts, if its lease coordinates still match.
	 *
	 * @param JobRecord $record Stale running record.
	 * @param string    $error  Redacted error message.
	 * @param int       $now    Current UTC unix timestamp.
	 * @return bool True if updated.
	 */
	public function fail_stale( JobRecord $record, string $error, int $now ): bool;

	/**
	 * Lists queued jobs for unscheduled-action sweeping.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return JobRecord[]
	 */
	public function find_queued( int $limit ): array;
}
