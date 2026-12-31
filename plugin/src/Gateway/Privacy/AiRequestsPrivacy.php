<?php
/**
 * Personal data export, erasure and retention purge for the ai_requests ledger table (AIW-505).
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
use Aiw\Gateway\Budget\TransactionContext;
use RuntimeException;
use stdClass;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's AI usage records, anonymises non-open requests while keeping cost totals and
 * retaining open reservations until settled, and purges only non-blocking settled/released rows.
 */
final class AiRequestsPrivacy implements PersonalDataHandler, PurgeTarget {

	private const RETENTION_SETTING = 'ai_requests_retention_days';

	/**
	 * Creates the AI requests privacy handler.
	 *
	 * @param LedgerTransaction $transactions  Guarded transaction runner.
	 * @param SchemaStatus|null $schema_status Optional gateway schema readiness check for purges.
	 * @param wpdb|null         $wpdb          Database handle; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly LedgerTransaction $transactions,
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
		return 'aiw-ai-requests';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Usage Records', 'aiw-platform' );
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
	 * Exports one page of the user's own AI usage records and resolution actions.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum rows per page.
	 * @return ExportPage
	 * @throws RuntimeException When the ai_requests table cannot be read.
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
				'SELECT id, request_uuid, attempt_no, user_id, module, task, adapter, provider, model, reported_model, state, outcome, error_class, reserved_micros, cost_micros, cost_source, input_tokens, output_tokens, thought_tokens, latency_ms, created_at, sent_at, settled_at, resolved_at, resolved_by, resolution, resolution_note
				FROM %i
				WHERE user_id = %d
					OR resolved_by = %d
				ORDER BY id ASC
				LIMIT %d OFFSET %d',
				$db->prefix . 'aiw_ai_requests',
				$user_id,
				$user_id,
				$per_page + 1,
				$offset
			)
		);

		$done  = count( $rows ) <= $per_page;
		$batch = array_slice( $rows, 0, $per_page );
		$items = array();

		foreach ( $batch as $row ) {
			$is_owner    = (int) $row->user_id === $user_id;
			$is_resolver = isset( $row->resolved_by ) && (int) $row->resolved_by === $user_id;

			$data = array(
				array(
					'name'  => __( 'Request UUID', 'aiw-platform' ),
					'value' => (string) $row->request_uuid,
				),
				array(
					'name'  => __( 'Attempt Number', 'aiw-platform' ),
					'value' => (string) (int) $row->attempt_no,
				),
			);

			if ( $is_owner ) {
				$data[] = array(
					'name'  => __( 'Module', 'aiw-platform' ),
					'value' => (string) $row->module,
				);
				$data[] = array(
					'name'  => __( 'Task', 'aiw-platform' ),
					'value' => (string) $row->task,
				);
				$data[] = array(
					'name'  => __( 'Adapter', 'aiw-platform' ),
					'value' => (string) $row->adapter,
				);
				$data[] = array(
					'name'  => __( 'Provider', 'aiw-platform' ),
					'value' => (string) $row->provider,
				);
				$data[] = array(
					'name'  => __( 'Model', 'aiw-platform' ),
					'value' => (string) $row->model,
				);
				if ( null !== $row->reported_model ) {
					$data[] = array(
						'name'  => __( 'Model reported by the provider', 'aiw-platform' ),
						'value' => (string) $row->reported_model,
					);
				}
				$data[] = array(
					'name'  => __( 'State', 'aiw-platform' ),
					'value' => (string) $row->state,
				);
				$data[] = array(
					'name'  => __( 'Reserved (micro-USD)', 'aiw-platform' ),
					'value' => (string) (int) $row->reserved_micros,
				);

				if ( isset( $row->outcome ) && '' !== (string) $row->outcome ) {
					$data[] = array(
						'name'  => __( 'Outcome', 'aiw-platform' ),
						'value' => (string) $row->outcome,
					);
				}

				if ( isset( $row->error_class ) && '' !== (string) $row->error_class ) {
					$data[] = array(
						'name'  => __( 'Error Class', 'aiw-platform' ),
						'value' => (string) $row->error_class,
					);
				}

				if ( isset( $row->cost_micros ) ) {
					$data[] = array(
						'name'  => __( 'Cost (micro-USD)', 'aiw-platform' ),
						'value' => (string) (int) $row->cost_micros,
					);
				}

				if ( isset( $row->cost_source ) && '' !== (string) $row->cost_source ) {
					$data[] = array(
						'name'  => __( 'Cost Source', 'aiw-platform' ),
						'value' => (string) $row->cost_source,
					);
				}

				if ( isset( $row->input_tokens ) ) {
					$data[] = array(
						'name'  => __( 'Input Tokens', 'aiw-platform' ),
						'value' => (string) (int) $row->input_tokens,
					);
				}

				if ( isset( $row->output_tokens ) ) {
					$data[] = array(
						'name'  => __( 'Output Tokens', 'aiw-platform' ),
						'value' => (string) (int) $row->output_tokens,
					);
				}

				if ( isset( $row->thought_tokens ) ) {
					$data[] = array(
						'name'  => __( 'Thought Tokens', 'aiw-platform' ),
						'value' => (string) (int) $row->thought_tokens,
					);
				}

				if ( isset( $row->latency_ms ) ) {
					$data[] = array(
						'name'  => __( 'Latency (ms)', 'aiw-platform' ),
						'value' => (string) (int) $row->latency_ms,
					);
				}

				$data[] = array(
					'name'  => __( 'Created (UTC)', 'aiw-platform' ),
					'value' => (string) $row->created_at,
				);

				if ( isset( $row->sent_at ) && '' !== (string) $row->sent_at ) {
					$data[] = array(
						'name'  => __( 'Sent (UTC)', 'aiw-platform' ),
						'value' => (string) $row->sent_at,
					);
				}

				if ( isset( $row->settled_at ) && '' !== (string) $row->settled_at ) {
					$data[] = array(
						'name'  => __( 'Settled (UTC)', 'aiw-platform' ),
						'value' => (string) $row->settled_at,
					);
				}
			}

			if ( $is_resolver ) {
				if ( isset( $row->resolved_at ) && '' !== (string) $row->resolved_at ) {
					$data[] = array(
						'name'  => __( 'Resolved (UTC)', 'aiw-platform' ),
						'value' => (string) $row->resolved_at,
					);
				}

				if ( isset( $row->resolution ) && '' !== (string) $row->resolution ) {
					$data[] = array(
						'name'  => __( 'Resolution', 'aiw-platform' ),
						'value' => (string) $row->resolution,
					);
				}

				if ( isset( $row->resolution_note ) && '' !== (string) $row->resolution_note ) {
					$data[] = array(
						'name'  => __( 'Resolution Note', 'aiw-platform' ),
						'value' => (string) $row->resolution_note,
					);
				}
			}

			$items[] = array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'AI request usage and billing records associated with this user.', 'aiw-platform' ),
				'item_id'           => 'aiw-ai-request-' . (int) $row->id,
				'data'              => $data,
			);
		}

		return new ExportPage( $items, $done );
	}

	/**
	 * Anonymises non-open AI request rows and resolver fields while preserving cost records.
	 * Open reservations (reserved, sent) are never anonymised mid-flight so settlement and recovery
	 * continue updating user counters accurately; when any remain, done is reported as false.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number (unused for offset because anonymised rows no longer match).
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
				$rows = $tx->select_rows(
					$tx->prepare(
						'SELECT id, user_id, state, resolved_by
						FROM %i
						WHERE (user_id = %d AND state NOT IN (%s, %s))
							OR resolved_by = %d
						ORDER BY id ASC
						LIMIT %d
						FOR UPDATE',
						$tx->requests_table(),
						$user_id,
						BudgetLedger::STATE_RESERVED,
						BudgetLedger::STATE_SENT,
						$user_id,
						$per_page + 1
					)
				);

				$has_more_erasable   = count( $rows ) > $per_page;
				$batch               = array_slice( $rows, 0, $per_page );
				$anonymised_usage    = 0;
				$anonymised_resolver = 0;

				foreach ( $batch as $row ) {
					$row_id      = (int) $row->id;
					$row_state   = (string) $row->state;
					$is_owner    = (int) $row->user_id === $user_id;
					$is_open     = BudgetLedger::STATE_RESERVED === $row_state || BudgetLedger::STATE_SENT === $row_state;
					$is_resolver = isset( $row->resolved_by ) && (int) $row->resolved_by === $user_id;

					if ( $is_owner && ! $is_open ) {
						$updated = $tx->execute(
							$tx->prepare(
								'UPDATE %i
								SET user_id = 0,
									idempotency_key = NULL,
									context_manifest = NULL,
									resolved_by = CASE WHEN resolved_by = %d THEN NULL ELSE resolved_by END,
									resolution_note = CASE WHEN resolved_by = %d THEN NULL ELSE resolution_note END
								WHERE id = %d
									AND user_id = %d
									AND state NOT IN (%s, %s)
									AND @aiw_tx_guard = %s',
								$tx->requests_table(),
								$user_id,
								$user_id,
								$row_id,
								$user_id,
								BudgetLedger::STATE_RESERVED,
								BudgetLedger::STATE_SENT,
								$tx->guard()
							)
						);

						if ( $updated > 0 ) {
							++$anonymised_usage;

							if ( $is_resolver ) {
								++$anonymised_resolver;
							}
						}
					} elseif ( $is_resolver ) {
						$updated = $tx->execute(
							$tx->prepare(
								'UPDATE %i
								SET resolved_by = NULL,
									resolution_note = NULL
								WHERE id = %d
									AND resolved_by = %d
									AND @aiw_tx_guard = %s',
								$tx->requests_table(),
								$row_id,
								$user_id,
								$tx->guard()
							)
						);

						if ( $updated > 0 ) {
							++$anonymised_resolver;
						}
					}
				}

				$open_rows  = $tx->select_rows(
					$tx->prepare(
						'SELECT COUNT(*) AS cnt
						FROM %i
						WHERE user_id = %d
							AND state IN (%s, %s)',
						$tx->requests_table(),
						$user_id,
						BudgetLedger::STATE_RESERVED,
						BudgetLedger::STATE_SENT
					)
				);
				$open_count = isset( $open_rows[0]->cnt ) ? (int) $open_rows[0]->cnt : 0;

				return array(
					'anonymised_usage'    => $anonymised_usage,
					'anonymised_resolver' => $anonymised_resolver,
					'has_more_erasable'   => $has_more_erasable,
					'open_count'          => $open_count,
				);
			}
		);

		$removed  = ( $result['anonymised_usage'] + $result['anonymised_resolver'] ) > 0;
		$retained = $removed || $result['open_count'] > 0;
		$messages = array();

		if ( $result['anonymised_usage'] > 0 ) {
			$messages[] = __( 'User identifiers were removed from AI usage records; anonymised usage and cost totals were retained.', 'aiw-platform' );
		} elseif ( $result['anonymised_resolver'] > 0 ) {
			$messages[] = __( 'Resolver identifiers and notes were removed from resolved AI billing records; anonymised billing records were retained.', 'aiw-platform' );
		}

		if ( $result['open_count'] > 0 ) {
			$messages[] = __( 'Open AI request reservations were retained until they settle; re-run erasure after they finish.', 'aiw-platform' );
		}

		return new ErasePage(
			$removed,
			$retained,
			$messages,
			! $result['has_more_erasable'] && 0 === $result['open_count']
		);
	}

	/**
	 * Purges one batch of old settled/released non-blocking attempts.
	 * Never purges reserved, sent, unresolved, blocking, or lock-holder rows.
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

		$batch_size = max( 1, $batch_size );
		$cutoff     = gmdate( 'Y-m-d H:i:s', $cutoff_timestamp );

		$deleted = $this->transactions->run(
			static function ( TransactionContext $tx ) use ( $cutoff, $batch_size ): int {
				$lock_rows = $tx->select_rows(
					$tx->prepare(
						'SELECT holder_attempt_id
						FROM %i
						WHERE scope_type = %s
							AND scope_id = %d
							AND period_key = %s
						LOCK IN SHARE MODE',
						$tx->counters_table(),
						BudgetLedger::LOCK_SCOPE_TYPE,
						BudgetLedger::SITE_SCOPE_ID,
						BudgetLedger::LOCK_PERIOD_KEY
					)
				);
				$holder_id = isset( $lock_rows[0]->holder_attempt_id ) ? (int) $lock_rows[0]->holder_attempt_id : 0;

				return $tx->execute(
					$tx->prepare(
						'DELETE FROM %i
						WHERE state IN (%s, %s)
							AND blocking = 0
							AND id <> %d
							AND GREATEST(created_at, COALESCE(settled_at, created_at), COALESCE(resolved_at, created_at)) < %s
							AND @aiw_tx_guard = %s
						ORDER BY id ASC
						LIMIT %d',
						$tx->requests_table(),
						BudgetLedger::STATE_SETTLED,
						BudgetLedger::STATE_RELEASED,
						$holder_id,
						$cutoff,
						$tx->guard(),
						$batch_size
					)
				);
			}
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
			throw new RuntimeException( 'Could not prepare AI requests privacy query.' );
		}

		$quiet = $db->suppress_errors( true );

		try {
			$result = $db->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.

			if ( false === $result ) {
				throw new RuntimeException( 'Could not read AI requests table.' );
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
