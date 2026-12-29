<?php
/**
 * Personal data export, erasure and retention purge for the audit log table (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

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
 * Exports a user's audit actions, removes user identifiers and personal payloads while keeping
 * anonymised audit actions on erasure, and purges old audit rows past retention.
 */
final class AuditLogPrivacy implements PersonalDataHandler, PurgeTarget {

	/**
	 * Creates the audit log privacy handler.
	 *
	 * @param wpdb|null $wpdb Database handle; defaults to global $wpdb.
	 */
	public function __construct( private readonly ?wpdb $wpdb = null ) {
	}

	/**
	 * Exporter and eraser slug.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aiw-audit-log';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Audit Log', 'aiw-platform' );
	}

	/**
	 * Retention setting key.
	 *
	 * @return string
	 */
	public function setting_key(): string {
		return RetentionSettings::AUDIT_LOG_DAYS;
	}

	/**
	 * Exports one page of the user's own audit log records.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum rows per page.
	 * @return ExportPage
	 * @throws RuntimeException When the audit log table cannot be read.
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
				'SELECT id, created_at, actor_id, action, object_type, object_id, %i, %i
				FROM %i
				WHERE actor_id = %d
					OR (object_type = %s AND object_id = %s)
				ORDER BY id ASC
				LIMIT %d OFFSET %d',
				'before',
				'after',
				$this->table( $db ),
				$user_id,
				'user',
				(string) $user_id,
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
					'name'  => __( 'Time (UTC)', 'aiw-platform' ),
					'value' => (string) $row->created_at,
				),
				array(
					'name'  => __( 'Action', 'aiw-platform' ),
					'value' => (string) $row->action,
				),
				array(
					'name'  => __( 'Object Type', 'aiw-platform' ),
					'value' => (string) $row->object_type,
				),
				array(
					'name'  => __( 'Object ID', 'aiw-platform' ),
					'value' => (string) $row->object_id,
				),
			);

			// Only export before/after payloads for actions performed by this user, never another actor's.
			if ( (int) $row->actor_id === $user_id ) {
				if ( isset( $row->before ) && '' !== (string) $row->before ) {
					$data[] = array(
						'name'  => __( 'Before', 'aiw-platform' ),
						'value' => (string) $row->before,
					);
				}

				if ( isset( $row->after ) && '' !== (string) $row->after ) {
					$data[] = array(
						'name'  => __( 'After', 'aiw-platform' ),
						'value' => (string) $row->after,
					);
				}
			}

			$items[] = array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'Audited actions performed by or targeting this user.', 'aiw-platform' ),
				'item_id'           => 'aiw-audit-' . (int) $row->id,
				'data'              => $data,
			);
		}

		return new ExportPage( $items, $done );
	}

	/**
	 * Removes user identifiers and personal values from audit rows while keeping the audit action.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number (unused for offset because anonymised rows no longer match).
	 * @param int $per_page Maximum rows per page.
	 * @return ErasePage
	 * @throws RuntimeException When the audit log table cannot be read or updated.
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		if ( $user_id <= 0 ) {
			return new ErasePage( false, false, array(), true );
		}

		$per_page    = max( 1, $per_page );
		$db          = $this->db();
		$table       = $this->table( $db );
		$user_id_str = (string) $user_id;

		$rows = $this->read_rows(
			$db,
			$db->prepare(
				'SELECT id
				FROM %i
				WHERE actor_id = %d
					OR (object_type = %s AND object_id = %s)
				ORDER BY id ASC
				LIMIT %d',
				$table,
				$user_id,
				'user',
				$user_id_str,
				$per_page + 1
			)
		);

		if ( array() === $rows ) {
			return new ErasePage( false, false, array(), true );
		}

		$has_more   = count( $rows ) > $per_page;
		$batch      = array_slice( $rows, 0, $per_page );
		$anonymised = 0;

		foreach ( $batch as $row ) {
			$affected = $this->execute_write(
				$db,
				$db->prepare(
					'UPDATE %i
					SET actor_id = CASE WHEN actor_id = %d THEN 0 ELSE actor_id END,
						object_id = CASE WHEN object_type = %s AND object_id = %s THEN %s ELSE object_id END,
						%i = NULL,
						%i = NULL
					WHERE id = %d
						AND (actor_id = %d OR (object_type = %s AND object_id = %s))',
					$table,
					$user_id,
					'user',
					$user_id_str,
					'0',
					'before',
					'after',
					(int) $row->id,
					$user_id,
					'user',
					$user_id_str
				)
			);

			if ( $affected > 0 ) {
				++$anonymised;
			}
		}

		$messages = $anonymised > 0
			? array( __( 'User identifiers and personal values were removed from audit log records; anonymised audit actions were retained.', 'aiw-platform' ) )
			: array();

		return new ErasePage( $anonymised > 0, $anonymised > 0, $messages, ! $has_more );
	}

	/**
	 * Purges one batch of audit log entries strictly older than the cutoff timestamp.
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
				WHERE created_at < %s
				ORDER BY id ASC
				LIMIT %d',
				$this->table( $db ),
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
			throw new RuntimeException( 'Could not prepare audit log privacy query.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$result = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $result ) {
				throw new RuntimeException( 'Could not read audit log table.' );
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
			throw new RuntimeException( 'Could not prepare audit log privacy write.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$affected = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $affected ) {
				throw new RuntimeException( 'Could not update audit log table.' );
			}

			return (int) $affected;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Prefixed audit log table name.
	 *
	 * @param wpdb $db Database handle.
	 * @return string
	 */
	private function table( wpdb $db ): string {
		return $db->prefix . 'aiw_audit_log';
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
