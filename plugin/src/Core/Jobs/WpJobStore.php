<?php
/**
 * WordPress database persistence for the jobs table.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use Aiw\Contracts\Jobs\JobState;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Persists job rows in {prefix}aiw_jobs using atomic conditional updates.
 */
final class WpJobStore implements JobStore {

	/**
	 * Full prefixed table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'aiw_jobs';
	}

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
	 * @throws RuntimeException When the row cannot be inserted.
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
		global $wpdb;

		$encoded_args = wp_json_encode( $args );

		if ( false === $encoded_args ) {
			throw new RuntimeException( 'Could not encode job arguments.' );
		}

		$now_str       = gmdate( 'Y-m-d H:i:s', $now );
		$available_str = null === $available_at ? null : gmdate( 'Y-m-d H:i:s', $available_at );

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom jobs table.
			$this->table(),
			array(
				'uuid'         => $uuid,
				'module'       => $module,
				'type'         => $type,
				'args'         => $encoded_args,
				'user_id'      => $user_id,
				'status'       => JobState::Queued->value,
				'attempts'     => 0,
				'max_attempts' => $max_attempts,
				'lease_until'  => $available_str,
				'cursor'       => null,
				'progress'     => 0,
				'error'        => null,
				'created_at'   => $now_str,
				'updated_at'   => $now_str,
				'finished_at'  => null,
			),
			array(
				'%s',
				'%s',
				'%s',
				'%s',
				null === $user_id ? null : '%d',
				'%s',
				'%d',
				'%d',
				null === $available_str ? null : '%s',
				null,
				'%d',
				null,
				'%s',
				'%s',
				null,
			)
		);

		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'Could not persist job row.' );
		}
	}

	/**
	 * Number of jobs in each state that has any.
	 *
	 * @return array<string, int>
	 * @throws RuntimeException When the table could not be read.
	 */
	public function counts(): array {
		global $wpdb;

		// A printed database error would corrupt the JSON reply.
		$quiet  = $wpdb->suppress_errors( true );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $this->table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live status.
		$failed = '' !== $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );

		if ( $failed ) {
			throw new RuntimeException( 'Could not count jobs.' );
		}

		return array_map( 'intval', array_column( (array) $rows, 'total', 'status' ) );
	}

	/**
	 * Looks up a job by uuid.
	 *
	 * @param string $uuid Job uuid.
	 * @return JobRecord|null
	 */
	public function find( string $uuid ): ?JobRecord {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Job state must be read live.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT uuid, module, type, args, user_id, status, attempts, max_attempts, lease_until, %i, progress, error, created_at, updated_at, finished_at
				FROM %i
				WHERE uuid = %s',
				'cursor',
				$this->table(),
				$uuid
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->hydrate( $row );
	}

	/**
	 * Atomically claims a due queued job by conditional update.
	 *
	 * @param string $uuid          Job uuid.
	 * @param int    $lease_seconds Lease duration in seconds.
	 * @param int    $now           Current UTC unix timestamp.
	 * @return ClaimedJob|null
	 */
	public function claim( string $uuid, int $lease_seconds, int $now ): ?ClaimedJob {
		global $wpdb;

		$now_str   = gmdate( 'Y-m-d H:i:s', $now );
		$lease_str = gmdate( 'Y-m-d H:i:s', $now + $lease_seconds );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic conditional claim.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					attempts = attempts + 1,
					lease_until = %s,
					updated_at = %s
				WHERE uuid = %s
					AND status = %s
					AND ( lease_until IS NULL OR lease_until <= %s )',
				$this->table(),
				JobState::Running->value,
				$lease_str,
				$now_str,
				$uuid,
				JobState::Queued->value,
				$now_str
			)
		);

		if ( 1 !== $affected ) {
			return null;
		}

		$record = $this->find( $uuid );

		if (
			null === $record
			|| JobState::Running !== $record->status
			|| $lease_str !== $record->lease_until
			|| $now_str !== $record->updated_at
			|| $record->attempts < 1
		) {
			return null;
		}

		return new ClaimedJob(
			$record,
			$lease_str,
			$now_str,
			$record->attempts,
			$record->attempts - 1
		);
	}

	/**
	 * Marks a claimed running job as succeeded.
	 *
	 * @param ClaimedJob $claimed Claimed handle.
	 * @param int        $now     Current UTC unix timestamp.
	 * @return bool
	 */
	public function finish_succeeded( ClaimedJob $claimed, int $now ): bool {
		global $wpdb;

		$now_str = gmdate( 'Y-m-d H:i:s', $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease-fenced transition.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					lease_until = NULL,
					progress = 100,
					error = NULL,
					updated_at = %s,
					finished_at = %s
				WHERE uuid = %s
					AND status = %s
					AND lease_until = %s
					AND updated_at = %s
					AND attempts = %d',
				$this->table(),
				JobState::Succeeded->value,
				$now_str,
				$now_str,
				$claimed->record->uuid,
				JobState::Running->value,
				$claimed->lease_until,
				$claimed->updated_at,
				$claimed->attempts
			)
		);

		return 1 === $affected;
	}

	/**
	 * Marks a claimed running job as failed.
	 *
	 * @param ClaimedJob $claimed           Claimed handle.
	 * @param string     $error             Redacted error message.
	 * @param int        $now               Current UTC unix timestamp.
	 * @param int|null   $attempts_override Optional attempts value.
	 * @return bool
	 */
	public function finish_failed( ClaimedJob $claimed, string $error, int $now, ?int $attempts_override = null ): bool {
		global $wpdb;

		$now_str        = gmdate( 'Y-m-d H:i:s', $now );
		$final_attempts = null === $attempts_override ? $claimed->attempts : max( 0, $attempts_override );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease-fenced transition.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					attempts = %d,
					lease_until = NULL,
					error = %s,
					updated_at = %s,
					finished_at = %s
				WHERE uuid = %s
					AND status = %s
					AND lease_until = %s
					AND updated_at = %s
					AND attempts = %d',
				$this->table(),
				JobState::Failed->value,
				$final_attempts,
				$error,
				$now_str,
				$now_str,
				$claimed->record->uuid,
				JobState::Running->value,
				$claimed->lease_until,
				$claimed->updated_at,
				$claimed->attempts
			)
		);

		return 1 === $affected;
	}

	/**
	 * Returns a claimed running job back to queued.
	 *
	 * @param ClaimedJob                $claimed      Claimed handle.
	 * @param int|null                  $available_at Earliest UTC unix timestamp for next run, or null for immediate.
	 * @param array<string, mixed>|null $cursor       New cursor to persist, or null to preserve existing cursor.
	 * @param string|null               $error        Redacted error message to store, or null to clear.
	 * @param int                       $attempts     Attempts value to write.
	 * @param int                       $now          Current UTC unix timestamp.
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
		global $wpdb;

		$now_str        = gmdate( 'Y-m-d H:i:s', $now );
		$has_available  = null !== $available_at;
		$available_str  = $has_available ? gmdate( 'Y-m-d H:i:s', $available_at ) : '1970-01-01 00:00:00';
		$has_cursor     = null !== $cursor;
		$encoded_cursor = '';

		if ( $has_cursor ) {
			$json = wp_json_encode( $cursor );

			if ( false === $json ) {
				return false;
			}

			$encoded_cursor = $json;
		}

		$has_error = null !== $error && '' !== $error;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease-fenced transition.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					attempts = %d,
					lease_until = IF( %d = 1, %s, NULL ),
					%i = IF( %d = 1, %s, %i ),
					error = IF( %d = 1, %s, NULL ),
					updated_at = %s
				WHERE uuid = %s
					AND status = %s
					AND lease_until = %s
					AND updated_at = %s
					AND attempts = %d',
				$this->table(),
				JobState::Queued->value,
				max( 0, $attempts ),
				$has_available ? 1 : 0,
				$available_str,
				'cursor',
				$has_cursor ? 1 : 0,
				$encoded_cursor,
				'cursor',
				$has_error ? 1 : 0,
				$has_error ? $error : '',
				$now_str,
				$claimed->record->uuid,
				JobState::Running->value,
				$claimed->lease_until,
				$claimed->updated_at,
				$claimed->attempts
			)
		);

		return 1 === $affected;
	}

	/**
	 * Cancels a job that is still queued or running.
	 *
	 * @param string $uuid Job uuid.
	 * @param int    $now  Current UTC unix timestamp.
	 * @return bool
	 */
	public function cancel( string $uuid, int $now ): bool {
		global $wpdb;

		$now_str = gmdate( 'Y-m-d H:i:s', $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional cancel.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					lease_until = NULL,
					updated_at = %s,
					finished_at = %s
				WHERE uuid = %s
					AND status IN ( %s, %s )',
				$this->table(),
				JobState::Cancelled->value,
				$now_str,
				$now_str,
				$uuid,
				JobState::Queued->value,
				JobState::Running->value
			)
		);

		return 1 === $affected;
	}

	/**
	 * Whether an unfinished system maintenance job of the given type already exists.
	 *
	 * @param string $type Job type.
	 * @return bool
	 */
	public function has_active_system_job( string $type ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live overlap check.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1
				FROM %i
				WHERE type = %s
					AND user_id IS NULL
					AND status IN ( %s, %s )
				LIMIT 1',
				$this->table(),
				$type,
				JobState::Queued->value,
				JobState::Running->value
			)
		);

		return null !== $found;
	}

	/**
	 * Lists running jobs whose lease has expired at or before $now.
	 *
	 * @param int $now   Current UTC unix timestamp.
	 * @param int $limit Maximum rows to return.
	 * @return JobRecord[]
	 */
	public function find_stale_running( int $now, int $limit ): array {
		global $wpdb;

		$now_str = gmdate( 'Y-m-d H:i:s', $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sweep reads live state.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT uuid, module, type, args, user_id, status, attempts, max_attempts, lease_until, %i, progress, error, created_at, updated_at, finished_at
				FROM %i
				WHERE status = %s
					AND lease_until IS NOT NULL
					AND lease_until <= %s
				ORDER BY lease_until ASC, id ASC
				LIMIT %d',
				'cursor',
				$this->table(),
				JobState::Running->value,
				$now_str,
				$limit
			),
			ARRAY_A
		);

		return $this->hydrate_many( $rows );
	}

	/**
	 * Re-queues a stale running job if its lease coordinates still match.
	 *
	 * @param JobRecord $record Stale running record.
	 * @param int       $now    Current UTC unix timestamp.
	 * @return bool
	 */
	public function requeue_stale( JobRecord $record, int $now ): bool {
		global $wpdb;

		if ( null === $record->lease_until ) {
			return false;
		}

		$now_str = gmdate( 'Y-m-d H:i:s', $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fenced lease recovery.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					lease_until = NULL,
					updated_at = %s
				WHERE uuid = %s
					AND status = %s
					AND lease_until = %s
					AND updated_at = %s
					AND attempts = %d',
				$this->table(),
				JobState::Queued->value,
				$now_str,
				$record->uuid,
				JobState::Running->value,
				$record->lease_until,
				$record->updated_at,
				$record->attempts
			)
		);

		return 1 === $affected;
	}

	/**
	 * Fails a stale running job that has exhausted max attempts, if its lease coordinates still match.
	 *
	 * @param JobRecord $record Stale running record.
	 * @param string    $error  Redacted error message.
	 * @param int       $now    Current UTC unix timestamp.
	 * @return bool
	 */
	public function fail_stale( JobRecord $record, string $error, int $now ): bool {
		global $wpdb;

		if ( null === $record->lease_until ) {
			return false;
		}

		$now_str = gmdate( 'Y-m-d H:i:s', $now );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fenced lease expiry failure.
		$affected = $this->change(
			$wpdb->prepare(
				'UPDATE %i
				SET status = %s,
					lease_until = NULL,
					error = %s,
					updated_at = %s,
					finished_at = %s
				WHERE uuid = %s
					AND status = %s
					AND lease_until = %s
					AND updated_at = %s
					AND attempts = %d',
				$this->table(),
				JobState::Failed->value,
				$error,
				$now_str,
				$now_str,
				$record->uuid,
				JobState::Running->value,
				$record->lease_until,
				$record->updated_at,
				$record->attempts
			)
		);

		return 1 === $affected;
	}

	/**
	 * Lists queued jobs for unscheduled-action sweeping.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return JobRecord[]
	 */
	public function find_queued( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sweep reads live state.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT uuid, module, type, args, user_id, status, attempts, max_attempts, lease_until, %i, progress, error, created_at, updated_at, finished_at
				FROM %i
				WHERE status = %s
				ORDER BY id ASC
				LIMIT %d',
				'cursor',
				$this->table(),
				JobState::Queued->value,
				$limit
			),
			ARRAY_A
		);

		return $this->hydrate_many( $rows );
	}

	/**
	 * One conditional update. The database may abort it as a deadlock when processes race; that says
	 * nothing about who owns the job, so it is tried again rather than reported as lost.
	 *
	 * @param string $query Prepared statement.
	 * @return int|false Rows changed.
	 */
	private function change( string $query ): int|false {
		global $wpdb;

		$quiet = $wpdb->suppress_errors( true );

		try {
			$tries = 0;

			do {
				$affected = $wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by every caller.
			} while ( false === $affected && ++$tries < 3 && 1 === preg_match( '/Deadlock found|Lock wait timeout/i', $wpdb->last_error ) );
		} finally {
			$wpdb->suppress_errors( $quiet );
		}

		return false === $affected ? false : (int) $affected;
	}

	/**
	 * Hydrates a list of database rows into JobRecord objects.
	 *
	 * @param mixed $rows Result from $wpdb->get_results().
	 * @return JobRecord[]
	 */
	private function hydrate_many( mixed $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$records = array();

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$record = $this->hydrate( $row );

				if ( null !== $record ) {
					$records[] = $record;
				}
			}
		}

		return $records;
	}

	/**
	 * Hydrates one database row into a JobRecord.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return JobRecord|null
	 */
	private function hydrate( array $row ): ?JobRecord {
		$state = JobState::tryFrom( (string) ( $row['status'] ?? '' ) );

		if ( null === $state ) {
			return null;
		}

		$decoded_args   = json_decode( (string) ( $row['args'] ?? '[]' ), true );
		$args           = is_array( $decoded_args ) ? $decoded_args : array();
		$decoded_cursor = isset( $row['cursor'] ) && is_string( $row['cursor'] ) ? json_decode( $row['cursor'], true ) : null;
		$cursor         = is_array( $decoded_cursor ) ? $decoded_cursor : array();
		$user_id        = isset( $row['user_id'] ) && '' !== (string) $row['user_id'] ? (int) $row['user_id'] : null;
		$lease_until    = isset( $row['lease_until'] ) && is_string( $row['lease_until'] ) ? $row['lease_until'] : null;
		$finished_at    = isset( $row['finished_at'] ) && is_string( $row['finished_at'] ) ? $row['finished_at'] : null;

		return new JobRecord(
			(string) ( $row['uuid'] ?? '' ),
			(string) ( $row['module'] ?? 'core' ),
			(string) ( $row['type'] ?? '' ),
			$args,
			$user_id,
			$state,
			max( 0, (int) ( $row['attempts'] ?? 0 ) ),
			max( 1, (int) ( $row['max_attempts'] ?? 1 ) ),
			$lease_until,
			$cursor,
			max( 0, min( 100, (int) ( $row['progress'] ?? 0 ) ) ),
			isset( $row['error'] ) && is_string( $row['error'] ) ? $row['error'] : '',
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			$finished_at
		);
	}
}
