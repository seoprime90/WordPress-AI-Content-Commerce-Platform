<?php
/**
 * Personal data export, erasure and retention purge for the ai_counters ledger table (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Privacy;

use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Contracts\Privacy\ErasePage;
use Aiw\Contracts\Privacy\ExportPage;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Privacy\PurgeResult;
use Aiw\Contracts\Privacy\PurgeTarget;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\TransactionContext;
use RuntimeException;
use stdClass;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's budget and rate counters, deletes user counter rows only after all open
 * reservations are settled, and purges closed historical counters while never touching the
 * execution lock row or active/open periods.
 */
final class AiCountersPrivacy implements PersonalDataHandler, PurgeTarget {

	private const RETENTION_SETTING = 'ai_counters_retention_days';

	/**
	 * Creates the AI counters privacy handler.
	 *
	 * @param LedgerTransaction $transactions  Guarded transaction runner.
	 * @param PeriodClock       $clock         Site-timezone period clock.
	 * @param SchemaStatus|null $schema_status Optional gateway schema readiness check for purges.
	 * @param wpdb|null         $wpdb          Database handle; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly LedgerTransaction $transactions,
		private readonly PeriodClock $clock,
		private readonly ?SchemaStatus $schema_status = null,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Exporter and eraser slug.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aiw-ai-counters';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Usage Counters', 'aiw-platform' );
	}

	/**
	 * Retention setting key.
	 *
	 * @return string
	 */
	public function setting_key(): string {
		return self::RETENTION_SETTING;
	}

	/**
	 * Exports one page of the user's own budget and rate counters (never site or lock rows).
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum rows per page.
	 * @return ExportPage
	 * @throws RuntimeException When the ai_counters table cannot be read.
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
				'SELECT scope_type, period_key, spent_micros, reserved_micros, request_count, updated_at
				FROM %i
				WHERE scope_type IN (%s, %s)
					AND scope_id = %d
				ORDER BY scope_type ASC, period_key ASC
				LIMIT %d OFFSET %d',
				$db->prefix . 'aiw_ai_counters',
				BudgetLedger::SCOPE_USER,
				BudgetLedger::SCOPE_RATE,
				$user_id,
				$per_page + 1,
				$offset
			)
		);

		$done  = count( $rows ) <= $per_page;
		$batch = array_slice( $rows, 0, $per_page );
		$items = array();

		foreach ( $batch as $row ) {
			$scope  = (string) $row->scope_type;
			$period = (string) $row->period_key;

			$items[] = array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'Per-user AI budget and rate-limit counters.', 'aiw-platform' ),
				'item_id'           => 'aiw-ai-counter-' . $scope . '-' . $period,
				'data'              => array(
					array(
						'name'  => __( 'Scope', 'aiw-platform' ),
						'value' => $scope,
					),
					array(
						'name'  => __( 'Period', 'aiw-platform' ),
						'value' => $period,
					),
					array(
						'name'  => __( 'Spent (micro-USD)', 'aiw-platform' ),
						'value' => (string) (int) $row->spent_micros,
					),
					array(
						'name'  => __( 'Reserved (micro-USD)', 'aiw-platform' ),
						'value' => (string) (int) $row->reserved_micros,
					),
					array(
						'name'  => __( 'Request Count', 'aiw-platform' ),
						'value' => (string) (int) $row->request_count,
					),
					array(
						'name'  => __( 'Updated (UTC)', 'aiw-platform' ),
						'value' => (string) $row->updated_at,
					),
				),
			);
		}

		return new ExportPage( $items, $done );
	}

	/**
	 * Deletes a user's counter rows only once all of that user's reservations are settled.
	 * Uses the ledger's global lock order (lock row -> user/rate counters -> ai_requests) to stay
	 * deadlock-free alongside concurrent requests and recovery.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number (unused for offset because deleted rows no longer match).
	 * @param int $per_page Maximum rows per page.
	 * @return ErasePage
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		if ( $user_id <= 0 ) {
			return new ErasePage( false, false, array(), true );
		}

		$per_page = max( 1, $per_page );

		$result = $this->transactions->run(
			static function ( TransactionContext $tx ) use ( $user_id, $per_page ): array {
				// Lock order #1: execution lock row (when present).
				$tx->select_rows(
					$tx->prepare(
						'SELECT holder_attempt_id
						FROM %i
						WHERE scope_type = %s
							AND scope_id = %d
							AND period_key = %s
						FOR UPDATE',
						$tx->counters_table(),
						BudgetLedger::LOCK_SCOPE_TYPE,
						BudgetLedger::SITE_SCOPE_ID,
						BudgetLedger::LOCK_PERIOD_KEY
					)
				);

				// Lock order #3/#4: this user's budget and rate counters.
				$counter_rows = $tx->select_rows(
					$tx->prepare(
						'SELECT scope_type, period_key, reserved_micros
						FROM %i
						WHERE scope_type IN (%s, %s)
							AND scope_id = %d
						ORDER BY scope_type ASC, period_key ASC
						FOR UPDATE',
						$tx->counters_table(),
						BudgetLedger::SCOPE_USER,
						BudgetLedger::SCOPE_RATE,
						$user_id
					)
				);

				if ( array() === $counter_rows ) {
					return array(
						'deleted'  => 0,
						'retained' => false,
						'done'     => true,
					);
				}

				$has_reserved = false;

				foreach ( $counter_rows as $counter ) {
					if ( (int) $counter->reserved_micros > 0 ) {
						$has_reserved = true;
						break;
					}
				}

				if ( ! $has_reserved ) {
					// Lock order #5: check open reservations in ai_requests.
					$open_rows    = $tx->select_rows(
						$tx->prepare(
							'SELECT 1 AS found
							FROM %i
							WHERE user_id = %d
								AND state IN (%s, %s)
							LIMIT 1
							FOR UPDATE',
							$tx->requests_table(),
							$user_id,
							BudgetLedger::STATE_RESERVED,
							BudgetLedger::STATE_SENT
						)
					);
					$has_reserved = array() !== $open_rows;
				}

				if ( $has_reserved ) {
					return array(
						'deleted'  => 0,
						'retained' => true,
						'done'     => false,
					);
				}

				$deleted = $tx->execute(
					$tx->prepare(
						'DELETE FROM %i
						WHERE scope_type IN (%s, %s)
							AND scope_id = %d
							AND reserved_micros = 0
							AND @aiw_tx_guard = %s
						ORDER BY scope_type ASC, period_key ASC
						LIMIT %d',
						$tx->counters_table(),
						BudgetLedger::SCOPE_USER,
						BudgetLedger::SCOPE_RATE,
						$user_id,
						$tx->guard(),
						$per_page
					)
				);

				return array(
					'deleted'  => $deleted,
					'retained' => false,
					'done'     => count( $counter_rows ) <= $deleted,
				);
			}
		);

		$messages = $result['retained']
			? array( __( 'AI usage counters were retained while open reservations are still in progress; re-run erasure after they settle.', 'aiw-platform' ) )
			: array();

		return new ErasePage(
			$result['deleted'] > 0,
			$result['retained'],
			$messages,
			$result['done']
		);
	}

	/**
	 * Purges one batch of closed historical counter rows past retention.
	 * Never touches the execution lock row, current/future periods, rows with reserved_micros > 0,
	 * or periods with open, unresolved or blocking attempts.
	 *
	 * @param int $cutoff_timestamp UTC unix timestamp cutoff.
	 * @param int $now_timestamp    Current UTC unix timestamp.
	 * @param int $batch_size       Maximum rows to delete.
	 * @return PurgeResult
	 */
	public function purge_batch( int $cutoff_timestamp, int $now_timestamp, int $batch_size ): PurgeResult {
		if ( null !== $this->schema_status && SchemaState::Ready !== $this->schema_status->state( 'gateway' ) ) {
			return new PurgeResult( 0, false );
		}

		$batch_size          = max( 1, $batch_size );
		$cutoff              = gmdate( 'Y-m-d H:i:s', $cutoff_timestamp );
		$current_site_period = $this->clock->site_period( $now_timestamp );
		$current_user_period = $this->clock->user_period( $now_timestamp );
		$current_rate_period = $this->clock->rate_period( $now_timestamp );

		$result = $this->transactions->run(
			static function ( TransactionContext $tx ) use (
				$cutoff,
				$current_site_period,
				$current_user_period,
				$current_rate_period,
				$batch_size
			): array {
				$rows = $tx->select_rows(
					$tx->prepare(
						'SELECT scope_type, scope_id, period_key, reserved_micros
						FROM %i
						WHERE scope_type IN (%s, %s, %s)
							AND reserved_micros = 0
							AND updated_at < %s
							AND (
								(scope_type = %s AND period_key < %s)
								OR (scope_type = %s AND period_key < %s)
								OR (scope_type = %s AND period_key < %s)
							)
						ORDER BY scope_type ASC, scope_id ASC, period_key ASC
						LIMIT %d
						FOR UPDATE',
						$tx->counters_table(),
						BudgetLedger::SCOPE_SITE,
						BudgetLedger::SCOPE_USER,
						BudgetLedger::SCOPE_RATE,
						$cutoff,
						BudgetLedger::SCOPE_SITE,
						$current_site_period,
						BudgetLedger::SCOPE_USER,
						$current_user_period,
						BudgetLedger::SCOPE_RATE,
						$current_rate_period,
						$batch_size + 1
					)
				);

				$has_more_candidates = count( $rows ) > $batch_size;
				$batch               = array_slice( $rows, 0, $batch_size );
				$deleted             = 0;

				foreach ( $batch as $row ) {
					$scope      = (string) $row->scope_type;
					$scope_id   = (int) $row->scope_id;
					$period_key = (string) $row->period_key;

					if ( BudgetLedger::LOCK_SCOPE_TYPE === $scope || (int) $row->reserved_micros > 0 ) {
						continue;
					}

					if ( BudgetLedger::SCOPE_SITE === $scope ) {
						$protected = $tx->select_rows(
							$tx->prepare(
								'SELECT 1 AS found
								FROM %i
								WHERE site_period = %s
									AND (state IN (%s, %s, %s) OR blocking = 1)
								LIMIT 1
								FOR UPDATE',
								$tx->requests_table(),
								$period_key,
								BudgetLedger::STATE_RESERVED,
								BudgetLedger::STATE_SENT,
								BudgetLedger::STATE_UNRESOLVED
							)
						);

						if ( array() !== $protected ) {
							continue;
						}
					} elseif ( BudgetLedger::SCOPE_USER === $scope ) {
						$protected = $tx->select_rows(
							$tx->prepare(
								'SELECT 1 AS found
								FROM %i
								WHERE user_id = %d
									AND user_period = %s
									AND (state IN (%s, %s, %s) OR blocking = 1)
								LIMIT 1
								FOR UPDATE',
								$tx->requests_table(),
								$scope_id,
								$period_key,
								BudgetLedger::STATE_RESERVED,
								BudgetLedger::STATE_SENT,
								BudgetLedger::STATE_UNRESOLVED
							)
						);

						if ( array() !== $protected ) {
							continue;
						}
					}

					$affected = $tx->execute(
						$tx->prepare(
							'DELETE FROM %i
							WHERE scope_type = %s
								AND scope_id = %d
								AND period_key = %s
								AND reserved_micros = 0
								AND @aiw_tx_guard = %s',
							$tx->counters_table(),
							$scope,
							$scope_id,
							$period_key,
							$tx->guard()
						)
					);

					$deleted += $affected;
				}

				return array(
					'deleted'  => $deleted,
					'has_more' => $has_more_candidates && $deleted > 0,
				);
			}
		);

		return new PurgeResult( $result['deleted'], $result['has_more'] );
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
			throw new RuntimeException( 'Could not prepare AI counters privacy query.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$result = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $result ) {
				throw new RuntimeException( 'Could not read AI counters table.' );
			}

			return array_values( $db->last_result ?? array() );
		} finally {
			$db->suppress_errors( $quiet );
		}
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
