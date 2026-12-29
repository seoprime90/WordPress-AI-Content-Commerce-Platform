<?php
/**
 * Personal data export, erasure and retention purge for the jobs table (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Jobs\JobState;
use Aiw\Contracts\Privacy\ErasePage;
use Aiw\Contracts\Privacy\ExportPage;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Privacy\PurgeResult;
use Aiw\Contracts\Privacy\PurgeTarget;
use RuntimeException;
use stdClass;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's jobs, cancels unfinished jobs before clearing user_id on erasure,
 * and purges finished jobs past retention.
 */
final class JobsPrivacy implements PersonalDataHandler, PurgeTarget {

	/**
	 * Creates the jobs privacy handler.
	 *
	 * @param JobQueue  $jobs Job queue used to cancel unfinished jobs cleanly.
	 * @param wpdb|null $wpdb Database handle; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly JobQueue $jobs,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Exporter and eraser slug.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aiw-jobs';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Jobs', 'aiw-platform' );
	}

	/**
	 * Retention setting key.
	 *
	 * @return string
	 */
	public function setting_key(): string {
		return RetentionSettings::JOBS_DAYS;
	}

	/**
	 * Exports one page of the user's jobs.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum rows per page.
	 * @return ExportPage
	 * @throws RuntimeException When the jobs table cannot be read.
	 */
	public function export_page( int $user_id, int $page, int $per_page ): ExportPage {
		if ( $user_id <= 0 ) {
			return new ExportPage( array(), true );
		}

		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );
		$offset   = ( $page - 1 ) * $per_page;
		$db       = $this->db();

		$rows = $this->read_rows(
			$db,
			$db->prepare(
				'SELECT uuid, module, type, status, attempts, progress, error, created_at, updated_at, finished_at
				FROM %i
				WHERE user_id = %d
				ORDER BY id ASC
				LIMIT %d OFFSET %d',
				$this->table( $db ),
				$user_id,
				$per_page + 1,
				$offset
			)
		);

		$done  = count( $rows ) <= $per_page;
		$batch = array_slice( $rows, 0, $per_page );
		$items = array();

		foreach ( $batch as $row ) {
			$data = array(
				array(
					'name'  => __( 'Job UUID', 'aiw-platform' ),
					'value' => (string) $row->uuid,
				),
				array(
					'name'  => __( 'Module', 'aiw-platform' ),
					'value' => (string) $row->module,
				),
				array(
					'name'  => __( 'Type', 'aiw-platform' ),
					'value' => (string) $row->type,
				),
				array(
					'name'  => __( 'Status', 'aiw-platform' ),
					'value' => (string) $row->status,
				),
				array(
					'name'  => __( 'Attempts', 'aiw-platform' ),
					'value' => (string) (int) $row->attempts,
				),
				array(
					'name'  => __( 'Progress', 'aiw-platform' ),
					'value' => sprintf( '%d%%', (int) $row->progress ),
				),
				array(
					'name'  => __( 'Created (UTC)', 'aiw-platform' ),
					'value' => (string) $row->created_at,
				),
				array(
					'name'  => __( 'Updated (UTC)', 'aiw-platform' ),
					'value' => (string) $row->updated_at,
				),
			);

			if ( isset( $row->finished_at ) && '' !== (string) $row->finished_at ) {
				$data[] = array(
					'name'  => __( 'Finished (UTC)', 'aiw-platform' ),
					'value' => (string) $row->finished_at,
				);
			}

			if ( isset( $row->error ) && '' !== (string) $row->error ) {
				$data[] = array(
					'name'  => __( 'Error', 'aiw-platform' ),
					'value' => (string) $row->error,
				);
			}

			$items[] = array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'Background jobs started by this user.', 'aiw-platform' ),
				'item_id'           => 'aiw-job-' . (string) $row->uuid,
				'data'              => $data,
			);
		}

		return new ExportPage( $items, $done );
	}

	/**
	 * Cancels unfinished jobs for the user, then removes user_id from finished/cancelled jobs.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number (unused for offset because cleared rows no longer match).
	 * @param int $per_page Maximum rows per page.
	 * @return ErasePage
	 * @throws RuntimeException When the jobs table cannot be read or updated.
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		if ( $user_id <= 0 ) {
			return new ErasePage( false, false, array(), true );
		}

		$per_page = max( 1, $per_page );
		$db       = $this->db();
		$table    = $this->table( $db );

		$rows = $this->read_rows(
			$db,
			$db->prepare(
				'SELECT id, uuid, status
				FROM %i
				WHERE user_id = %d
				ORDER BY id ASC
				LIMIT %d',
				$table,
				$user_id,
				$per_page + 1
			)
		);

		if ( array() === $rows ) {
			return new ErasePage( false, false, array(), true );
		}

		$has_more         = count( $rows ) > $per_page;
		$batch            = array_slice( $rows, 0, $per_page );
		$cleared          = 0;
		$still_unfinished = 0;

		foreach ( $batch as $row ) {
			$state = JobState::tryFrom( (string) $row->status );

			if ( null === $state || ! $state->isFinal() ) {
				$this->jobs->cancel( (string) $row->uuid );
			}
		}

		foreach ( $batch as $row ) {
			$affected = $this->execute_write(
				$db,
				$db->prepare(
					'UPDATE %i
					SET user_id = NULL
					WHERE id = %d
						AND user_id = %d
						AND status IN (%s, %s, %s)',
					$table,
					(int) $row->id,
					$user_id,
					JobState::Succeeded->value,
					JobState::Failed->value,
					JobState::Cancelled->value
				)
			);

			if ( $affected > 0 ) {
				++$cleared;
				continue;
			}

			$remaining = $this->read_rows(
				$db,
				$db->prepare(
					'SELECT status FROM %i WHERE id = %d AND user_id = %d LIMIT 1',
					$table,
					(int) $row->id,
					$user_id
				)
			);

			if ( isset( $remaining[0] ) ) {
				++$still_unfinished;
			}
		}

		$messages = array();

		if ( $cleared > 0 ) {
			$messages[] = __( 'Unfinished jobs were cancelled and the user ID was removed from job records; anonymised job status records were retained.', 'aiw-platform' );
		}

		if ( $still_unfinished > 0 ) {
			$messages[] = __( 'One or more unfinished jobs could not be cancelled yet and were retained; re-run erasure to finish.', 'aiw-platform' );
		}

		return new ErasePage(
			$cleared > 0,
			$cleared > 0 || $still_unfinished > 0,
			$messages,
			! $has_more && 0 === $still_unfinished
		);
	}

	/**
	 * Purges one batch of finished jobs strictly older than the cutoff timestamp.
	 * Queued and running jobs are never purged.
	 *
	 * @param int $cutoff_timestamp UTC unix timestamp cutoff.
	 * @param int $now_timestamp    Current UTC unix timestamp.
	 * @param int $batch_size       Maximum rows to delete.
	 * @return PurgeResult
	 * @throws RuntimeException When the delete fails.
	 */
	public function purge_batch( int $cutoff_timestamp, int $now_timestamp, int $batch_size ): PurgeResult {
		$batch_size = max( 1, $batch_size );
		$cutoff     = gmdate( 'Y-m-d H:i:s', $cutoff_timestamp );
		$db         = $this->db();

		$deleted = $this->execute_write(
			$db,
			$db->prepare(
				'DELETE FROM %i
				WHERE status IN (%s, %s, %s)
					AND COALESCE(finished_at, updated_at) < %s
				ORDER BY id ASC
				LIMIT %d',
				$this->table( $db ),
				JobState::Succeeded->value,
				JobState::Failed->value,
				JobState::Cancelled->value,
				$cutoff,
				$batch_size
			)
		);

		return new PurgeResult( $deleted, $deleted >= $batch_size );
	}

	/**
	 * Executes a prepared SELECT query and throws on database failure.
	 *
	 * @param wpdb        $db  Database handle.
	 * @param string|null $sql Prepared SQL statement.
	 * @return array<int, stdClass>
	 * @throws RuntimeException When the query fails.
	 */
	private function read_rows( wpdb $db, ?string $sql ): array {
		if ( null === $sql || '' === $sql ) {
			throw new RuntimeException( 'Could not prepare jobs privacy query.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$result = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $result ) {
				throw new RuntimeException( 'Could not read jobs table.' );
			}

			return array_values( $db->last_result ?? array() );
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Executes a prepared UPDATE/DELETE query and throws on database failure.
	 *
	 * @param wpdb        $db  Database handle.
	 * @param string|null $sql Prepared SQL statement.
	 * @return int Affected rows.
	 * @throws RuntimeException When the query fails.
	 */
	private function execute_write( wpdb $db, ?string $sql ): int {
		if ( null === $sql || '' === $sql ) {
			throw new RuntimeException( 'Could not prepare jobs privacy write.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$affected = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $affected ) {
				throw new RuntimeException( 'Could not update jobs table.' );
			}

			return (int) $affected;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Prefixed jobs table name.
	 *
	 * @param wpdb $db Database handle.
	 * @return string
	 */
	private function table( wpdb $db ): string {
		return $db->prefix . 'aiw_jobs';
	}

	/**
	 * Active database handle.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		global $wpdb;

		return $this->wpdb ?? $wpdb;
	}
}
