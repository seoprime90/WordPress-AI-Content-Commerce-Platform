<?php
/**
 * In-memory JobStore fixture with exact conditional-update semantics.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Jobs;

use Aiw\Contracts\Jobs\JobState;
use Aiw\Core\Jobs\ClaimedJob;
use Aiw\Core\Jobs\JobRecord;
use Aiw\Core\Jobs\JobStore;

/**
 * Simulates the aiw_jobs table in memory for deterministic unit tests.
 */
final class InMemoryJobStore implements JobStore {

	/**
	 * Rows keyed by uuid.
	 *
	 * @var array<string, JobRecord>
	 */
	private array $rows = array();

	/**
	 * Inserts a queued row.
	 *
	 * @param string               $uuid         Job uuid.
	 * @param string               $module       Module.
	 * @param string               $type         Type.
	 * @param array<string, mixed> $args         Args.
	 * @param int|null             $user_id      User id.
	 * @param int                  $max_attempts Max attempts.
	 * @param int|null             $available_at Available at timestamp.
	 * @param int                  $now          Now timestamp.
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
	): void {
		$now_str             = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $uuid ] = new JobRecord(
			$uuid,
			$module,
			$type,
			$args,
			$user_id,
			JobState::Queued,
			0,
			$max_attempts,
			null === $available_at ? null : gmdate( 'Y-m-d H:i:s', $available_at ),
			array(),
			0,
			'',
			$now_str,
			$now_str,
			null
		);
	}

	/**
	 * Finds a row.
	 *
	 * @param string $uuid Job uuid.
	 * @return JobRecord|null
	 */
	public function find( string $uuid ): ?JobRecord {
		return $this->rows[ $uuid ] ?? null;
	}

	/**
	 * Claims a due queued row.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $lease_seconds Lease duration.
	 * @param int    $now           Now timestamp.
	 * @return ClaimedJob|null
	 */
	public function claim( string $uuid, int $lease_seconds, int $now ): ?ClaimedJob {
		$row = $this->rows[ $uuid ] ?? null;

		if ( null === $row || JobState::Queued !== $row->status ) {
			return null;
		}

		$due = $row->lease_timestamp();

		if ( null !== $due && $due > $now ) {
			return null;
		}

		$now_str   = gmdate( 'Y-m-d H:i:s', $now );
		$lease_str = gmdate( 'Y-m-d H:i:s', $now + $lease_seconds );
		$attempts  = $row->attempts + 1;
		$updated   = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Running,
			$attempts,
			$row->max_attempts,
			$lease_str,
			$row->cursor,
			$row->progress,
			$row->error,
			$row->created_at,
			$now_str,
			null
		);

		$this->rows[ $uuid ] = $updated;

		return new ClaimedJob( $updated, $lease_str, $now_str, $attempts, $row->attempts );
	}

	/**
	 * Marks succeeded when claim still owns the row.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param int        $now     Now timestamp.
	 * @return bool
	 */
	public function finish_succeeded( ClaimedJob $claimed, int $now ): bool {
		if ( ! $this->matches_claim( $claimed ) ) {
			return false;
		}

		$row                      = $this->rows[ $claimed->record->uuid ];
		$now_str                  = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $row->uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Succeeded,
			$row->attempts,
			$row->max_attempts,
			null,
			$row->cursor,
			100,
			'',
			$row->created_at,
			$now_str,
			$now_str
		);

		return true;
	}

	/**
	 * Marks failed when claim still owns the row.
	 *
	 * @param ClaimedJob $claimed           Claimed handle.
	 * @param string     $error             Error.
	 * @param int        $now               Now timestamp.
	 * @param int|null   $attempts_override Optional attempts override.
	 * @return bool
	 */
	public function finish_failed( ClaimedJob $claimed, string $error, int $now, ?int $attempts_override = null ): bool {
		if ( ! $this->matches_claim( $claimed ) ) {
			return false;
		}

		$row                      = $this->rows[ $claimed->record->uuid ];
		$now_str                  = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $row->uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Failed,
			null === $attempts_override ? $row->attempts : max( 0, $attempts_override ),
			$row->max_attempts,
			null,
			$row->cursor,
			$row->progress,
			$error,
			$row->created_at,
			$now_str,
			$now_str
		);

		return true;
	}

	/**
	 * Re-queues when claim still owns the row.
	 *
	 * @param ClaimedJob                $claimed      Claimed handle.
	 * @param int|null                  $available_at Available at.
	 * @param array<string, mixed>|null $cursor       Optional cursor.
	 * @param string|null               $error        Optional error.
	 * @param int                       $attempts     Attempts.
	 * @param int                       $now          Now timestamp.
	 * @return bool
	 */
	public function requeue(
		ClaimedJob $claimed,
		?int $available_at,
		?array $cursor,
		?string $error,
		int $attempts,
		int $now
	): bool {
		if ( ! $this->matches_claim( $claimed ) ) {
			return false;
		}

		$row                      = $this->rows[ $claimed->record->uuid ];
		$now_str                  = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $row->uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Queued,
			max( 0, $attempts ),
			$row->max_attempts,
			null === $available_at ? null : gmdate( 'Y-m-d H:i:s', $available_at ),
			null === $cursor ? $row->cursor : $cursor,
			$row->progress,
			null === $error ? '' : $error,
			$row->created_at,
			$now_str,
			null
		);

		return true;
	}

	/**
	 * Cancels a queued or running row.
	 *
	 * @param string $uuid Job uuid.
	 * @param int    $now  Now timestamp.
	 * @return bool
	 */
	public function cancel( string $uuid, int $now ): bool {
		$row = $this->rows[ $uuid ] ?? null;

		if ( null === $row || $row->status->isFinal() ) {
			return false;
		}

		$now_str             = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Cancelled,
			$row->attempts,
			$row->max_attempts,
			null,
			$row->cursor,
			$row->progress,
			$row->error,
			$row->created_at,
			$now_str,
			$now_str
		);

		return true;
	}

	/**
	 * Checks for active system jobs of a type.
	 *
	 * @param string $type Job type.
	 * @return bool
	 */
	public function has_active_system_job( string $type ): bool {
		foreach ( $this->rows as $row ) {
			if ( $row->type === $type && null === $row->user_id && ! $row->status->isFinal() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Finds stale running jobs.
	 *
	 * @param int $now   Now timestamp.
	 * @param int $limit Max count.
	 * @return JobRecord[]
	 */
	public function find_stale_running( int $now, int $limit ): array {
		$out = array();

		foreach ( $this->rows as $row ) {
			$lease = $row->lease_timestamp();

			if ( JobState::Running === $row->status && null !== $lease && $lease <= $now ) {
				$out[] = $row;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Re-queues a stale running job if coordinates still match.
	 *
	 * @param JobRecord $record Stale row.
	 * @param int       $now    Now timestamp.
	 * @return bool
	 */
	public function requeue_stale( JobRecord $record, int $now ): bool {
		$row = $this->rows[ $record->uuid ] ?? null;

		if (
			null === $row
			|| JobState::Running !== $row->status
			|| $row->lease_until !== $record->lease_until
			|| $row->updated_at !== $record->updated_at
			|| $row->attempts !== $record->attempts
		) {
			return false;
		}

		$now_str                  = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $row->uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Queued,
			$row->attempts,
			$row->max_attempts,
			null,
			$row->cursor,
			$row->progress,
			$row->error,
			$row->created_at,
			$now_str,
			null
		);

		return true;
	}

	/**
	 * Fails a stale running job if coordinates still match.
	 *
	 * @param JobRecord $record Stale row.
	 * @param string    $error  Error.
	 * @param int       $now    Now timestamp.
	 * @return bool
	 */
	public function fail_stale( JobRecord $record, string $error, int $now ): bool {
		$row = $this->rows[ $record->uuid ] ?? null;

		if (
			null === $row
			|| JobState::Running !== $row->status
			|| $row->lease_until !== $record->lease_until
			|| $row->updated_at !== $record->updated_at
			|| $row->attempts !== $record->attempts
		) {
			return false;
		}

		$now_str                  = gmdate( 'Y-m-d H:i:s', $now );
		$this->rows[ $row->uuid ] = new JobRecord(
			$row->uuid,
			$row->module,
			$row->type,
			$row->args,
			$row->user_id,
			JobState::Failed,
			$row->attempts,
			$row->max_attempts,
			null,
			$row->cursor,
			$row->progress,
			$error,
			$row->created_at,
			$now_str,
			$now_str
		);

		return true;
	}

	/**
	 * Finds queued jobs.
	 *
	 * @param int $limit Max count.
	 * @return JobRecord[]
	 */
	public function find_queued( int $limit ): array {
		$out = array();

		foreach ( $this->rows as $row ) {
			if ( JobState::Queued === $row->status ) {
				$out[] = $row;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Checks lease fencing coordinates.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @return bool
	 */
	private function matches_claim( ClaimedJob $claimed ): bool {
		$row = $this->rows[ $claimed->record->uuid ] ?? null;

		return null !== $row
			&& JobState::Running === $row->status
			&& $row->lease_until === $claimed->lease_until
			&& $row->updated_at === $claimed->updated_at
			&& $row->attempts === $claimed->attempts;
	}
}
