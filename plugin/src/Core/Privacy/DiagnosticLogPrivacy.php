<?php
/**
 * Personal data export, erasure and retention purge for the diagnostic log table (AIW-505).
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
 * Exports a user's diagnostic log entries, deletes them on erasure, and purges entries past retention.
 */
final class DiagnosticLogPrivacy implements PersonalDataHandler, PurgeTarget {

	/**
	 * Creates the diagnostic log privacy handler.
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
		return 'aiw-diagnostic-log';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Diagnostic Log', 'aiw-platform' );
	}

	/**
	 * Retention setting key.
	 *
	 * @return string
	 */
	public function setting_key(): string {
		return RetentionSettings::DIAGNOSTIC_LOG_DAYS;
	}

	/**
	 * Exports one page of the user's diagnostic log entries.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum rows per page.
	 * @return ExportPage
	 * @throws RuntimeException When the diagnostic log table cannot be read.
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
				'SELECT id, created_at, level, channel, message, context, expires_at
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
					'name'  => __( 'Time (UTC)', 'aiw-platform' ),
					'value' => (string) $row->created_at,
				),
				array(
					'name'  => __( 'Level', 'aiw-platform' ),
					'value' => (string) $row->level,
				),
				array(
					'name'  => __( 'Channel', 'aiw-platform' ),
					'value' => (string) $row->channel,
				),
				array(
					'name'  => __( 'Message', 'aiw-platform' ),
					'value' => (string) $row->message,
				),
			);

			if ( isset( $row->context ) && '' !== (string) $row->context ) {
				$data[] = array(
					'name'  => __( 'Context', 'aiw-platform' ),
					'value' => (string) $row->context,
				);
			}

			$items[] = array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'Diagnostic log entries associated with this user.', 'aiw-platform' ),
				'item_id'           => 'aiw-diagnostic-' . (int) $row->id,
				'data'              => $data,
			);
		}

		return new ExportPage( $items, $done );
	}

	/**
	 * Deletes one page of the user's diagnostic log entries.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number (unused for offset because deleted rows no longer match).
	 * @param int $per_page Maximum rows per page.
	 * @return ErasePage
	 * @throws RuntimeException When the diagnostic log table cannot be updated or read.
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		if ( $user_id <= 0 ) {
			return new ErasePage( false, false, array(), true );
		}

		$per_page = max( 1, $per_page );
		$db       = $this->db();
		$table    = $this->table( $db );

		$deleted = $this->execute_write(
			$db,
			$db->prepare(
				'DELETE FROM %i
				WHERE user_id = %d
				ORDER BY id ASC
				LIMIT %d',
				$table,
				$user_id,
				$per_page
			)
		);

		$has_more = false;

		if ( $deleted >= $per_page ) {
			$remaining = $this->read_rows(
				$db,
				$db->prepare(
					'SELECT 1 AS found FROM %i WHERE user_id = %d LIMIT 1',
					$table,
					$user_id
				)
			);
			$has_more  = array() !== $remaining;
		}

		return new ErasePage( $deleted > 0, false, array(), ! $has_more );
	}

	/**
	 * Purges one batch of diagnostic log rows strictly older than the configured retention cutoff.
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
			throw new RuntimeException( 'Could not prepare diagnostic log privacy query.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$result = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $result ) {
				throw new RuntimeException( 'Could not read diagnostic log table.' );
			}

			return array_values( $db->last_result ?? array() );
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Executes a prepared DELETE query and throws on database failure.
	 *
	 * @param wpdb        $db  Database handle.
	 * @param string|null $sql Prepared SQL statement.
	 * @return int Affected rows.
	 * @throws RuntimeException When the query fails.
	 */
	private function execute_write( wpdb $db, ?string $sql ): int {
		if ( null === $sql || '' === $sql ) {
			throw new RuntimeException( 'Could not prepare diagnostic log privacy write.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$affected = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $affected ) {
				throw new RuntimeException( 'Could not update diagnostic log table.' );
			}

			return (int) $affected;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Prefixed diagnostic log table name.
	 *
	 * @param wpdb $db Database handle.
	 * @return string
	 */
	private function table( wpdb $db ): string {
		return $db->prefix . 'aiw_diagnostic_log';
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
