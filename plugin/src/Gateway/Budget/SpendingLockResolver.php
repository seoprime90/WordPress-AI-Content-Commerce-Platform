<?php
/**
 * Audited PHP service for resolving blocking AI attempts one at a time (AIW-603).
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Permissions\Permissions;
use InvalidArgumentException;
use stdClass;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a blocking attempt (over_reservation or unrecorded_outcome) with an audit record in the
 * same InnoDB transaction. If the audit write fails, the transaction rolls back and the block stays.
 */
final class SpendingLockResolver {

	/**
	 * Required capability to resolve blocking attempts.
	 */
	public const CAPABILITY = 'aiw_manage_ai';

	/**
	 * Cooldown after an unrecorded_outcome's deadline before resolution is allowed (5 minutes).
	 */
	public const UNRECORDED_COOLDOWN_SECONDS = 300;

	/**
	 * Maximum byte length accepted for resolution_note (fits MySQL TEXT without silent truncation).
	 */
	private const MAX_NOTE_BYTES = 65000;

	/**
	 * Audit action name (<= 64 chars).
	 */
	private const AUDIT_ACTION = 'ai_spending_lock_resolved';

	/**
	 * Creates the resolver service.
	 *
	 * @param Permissions       $permissions  Capability checker (explicit user id).
	 * @param AuditLog          $audit_log    Audit writer participating in the same DB transaction.
	 * @param LedgerTransaction $transactions Guarded transaction runner.
	 * @param PeriodClock       $clock        UTC clock for cooldown and timestamps.
	 * @param Logger|null       $logger       Optional logger for post-commit hook errors.
	 * @param wpdb|null         $wpdb         Database connection; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly Permissions $permissions,
		private readonly AuditLog $audit_log,
		private readonly LedgerTransaction $transactions,
		private readonly PeriodClock $clock,
		private readonly ?Logger $logger = null,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Resolves one blocking attempt with a required note and an atomic audit record.
	 *
	 * Real requests resume only when no blocking attempt remains and the execution lock is free.
	 *
	 * @param int            $attempt_id        Primary key in ai_requests.
	 * @param int            $actor_id          Acting user id (must hold aiw_manage_ai).
	 * @param ResolutionKind $resolution        Reconciled or Override.
	 * @param string         $note              Required administrator note.
	 * @param int|null       $final_cost_micros Provider-recorded cost in micro-dollars (required for reconciled unrecorded_outcome; optional for reconciled over_reservation; forbidden for override).
	 * @return ResolutionResult
	 * @throws GatewayError             On missing capability, early resolution or failed ledger/audit write.
	 * @throws InvalidArgumentException On invalid arguments, missing attempt or non-blocking attempt.
	 */
	public function resolve(
		int $attempt_id,
		int $actor_id,
		ResolutionKind $resolution,
		string $note,
		?int $final_cost_micros = null,
	): ResolutionResult {
		if ( $actor_id <= 0 || ! $this->permissions->allows( $actor_id, self::CAPABILITY ) ) {
			$this->refuse(
				GatewayErrorCode::Forbidden,
				'You do not have permission to resolve blocking AI attempts.'
			);
		}

		if ( $attempt_id <= 0 ) {
			throw new InvalidArgumentException( 'Attempt id must be positive.' );
		}

		$trimmed_note = trim( $note );

		if ( '' === $trimmed_note ) {
			throw new InvalidArgumentException( 'A resolution note is required.' );
		}

		if ( strlen( $trimmed_note ) > self::MAX_NOTE_BYTES ) {
			throw new InvalidArgumentException( 'The resolution note is too long.' );
		}

		if ( null !== $final_cost_micros && $final_cost_micros < 0 ) {
			throw new InvalidArgumentException( 'Final cost cannot be negative.' );
		}

		if ( ResolutionKind::Override === $resolution && null !== $final_cost_micros ) {
			throw new InvalidArgumentException( 'Override accepts the recorded cost and cannot specify a new final cost.' );
		}

		$meta = $this->read_attempt_metadata( $attempt_id );

		if ( null === $meta ) {
			throw new InvalidArgumentException( 'Blocking attempt was not found.' );
		}

		$now_ts  = $this->clock->now();
		$now_utc = $this->clock->utc_datetime( $now_ts );

		$this->ensure_period_counters( $meta['site_period'], $meta['user_id'], $meta['user_period'], $now_utc );

		try {
			$result = $this->transactions->run(
				function ( TransactionContext $tx ) use ( $attempt_id, $actor_id, $resolution, $trimmed_note, $final_cost_micros, $meta, $now_ts, $now_utc ): ResolutionResult {
					// Lock order #1: lock row (if present).
					$lock_row = $this->lock_execution_row_or_null( $tx );

					// Lock order #2 & #3: site row, then user row.
					$this->lock_counter_row( $tx, BudgetLedger::SCOPE_SITE, BudgetLedger::SITE_SCOPE_ID, $meta['site_period'] );

					if ( $meta['user_id'] > 0 ) {
						$this->lock_counter_row( $tx, BudgetLedger::SCOPE_USER, $meta['user_id'], $meta['user_period'] );
					}

					// Lock order #4: ai_requests row FOR UPDATE.
					$rows = $tx->select_rows(
						$tx->prepare(
							'SELECT * FROM %i WHERE id = %d FOR UPDATE',
							$tx->requests_table(),
							$attempt_id
						)
					);

					if ( ! isset( $rows[0] ) ) {
						throw new InvalidArgumentException( 'Blocking attempt was not found.' );
					}

					$row = $rows[0];

					if ( 1 !== (int) $row->blocking ) {
						throw new InvalidArgumentException( 'This attempt is not currently blocking.' );
					}

					if ( (string) $row->site_period !== $meta['site_period'] || (int) $row->user_id !== $meta['user_id'] || (string) $row->user_period !== $meta['user_period'] ) {
						throw new TransactionFailedException( 'Attempt counter metadata changed concurrently; retry resolution.' );
					}

					$state           = (string) $row->state;
					$block_reason    = isset( $row->block_reason ) ? (string) $row->block_reason : '';
					$reserved_micros = (int) $row->reserved_micros;
					$old_cost        = isset( $row->cost_micros ) ? (int) $row->cost_micros : null;
					$old_cost_source = isset( $row->cost_source ) ? (string) $row->cost_source : null;
					$costed          = 1 === (int) $row->costed;

					if ( BudgetLedger::BLOCK_UNRECORDED_OUTCOME === $block_reason ) {
						$this->assert_unrecorded_cooldown_elapsed( isset( $row->expires_at ) ? (string) $row->expires_at : null, $now_ts );

						if ( ResolutionKind::Reconciled === $resolution && null === $final_cost_micros ) {
							throw new InvalidArgumentException( 'Final cost from the provider is required to reconcile an unrecorded outcome.' );
						}
					}

					list( $new_cost, $new_cost_source, $spent_delta, $reserved_release, $release_lock ) = $this->compute_resolution_plan(
						$state,
						$resolution,
						$reserved_micros,
						$old_cost,
						$old_cost_source,
						$final_cost_micros
					);

					$updated = $tx->execute(
						$tx->prepare(
							'UPDATE %i SET state = %s, cost_micros = %d, cost_source = %s, settled_at = COALESCE(settled_at, %s), blocking = 0, resolved_at = %s, resolved_by = %d, resolution = %s, resolution_note = %s WHERE id = %d AND blocking = 1 AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							BudgetLedger::STATE_SETTLED,
							$new_cost,
							$new_cost_source,
							$now_utc,
							$now_utc,
							$actor_id,
							$resolution->value,
							$trimmed_note,
							$attempt_id,
							$tx->guard()
						)
					);

					if ( 1 !== $updated ) {
						$tx->assert_same_connection();
						throw new TransactionFailedException( 'Could not update blocking attempt during resolution.' );
					}

					if ( $costed && ( 0 !== $spent_delta || $reserved_release > 0 ) ) {
						$this->adjust_counter( $tx, BudgetLedger::SCOPE_SITE, BudgetLedger::SITE_SCOPE_ID, $meta['site_period'], $reserved_release, $spent_delta, $now_utc );

						if ( $meta['user_id'] > 0 ) {
							$this->adjust_counter( $tx, BudgetLedger::SCOPE_USER, $meta['user_id'], $meta['user_period'], $reserved_release, $spent_delta, $now_utc );
						}
					}

					$lock_free = false;

					if ( null !== $lock_row ) {
						$holder_id = (int) $lock_row->holder_attempt_id;

						if ( $release_lock && $holder_id === $attempt_id ) {
							$freed = $tx->execute(
								$tx->prepare(
									'UPDATE %i SET holder_attempt_id = 0, holder_token = NULL, held_since = NULL, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND holder_attempt_id = %d AND @aiw_tx_guard = %s',
									$tx->counters_table(),
									$now_utc,
									BudgetLedger::LOCK_SCOPE_TYPE,
									BudgetLedger::SITE_SCOPE_ID,
									BudgetLedger::LOCK_PERIOD_KEY,
									$attempt_id,
									$tx->guard()
								)
							);

							if ( 1 !== $freed ) {
								$tx->assert_same_connection();
								throw new TransactionFailedException( 'Could not release execution lock during resolution.' );
							}

							$lock_free = true;
						} else {
							$lock_free = 0 === $holder_id;
						}
					}

					// Write the audit record inside the SAME transaction; any failure rolls back the resolution.
					$this->audit_log->record(
						$actor_id,
						self::AUDIT_ACTION,
						new ObjectRef( 'ai_request', (string) $attempt_id ),
						array(
							'state'        => $state,
							'cost_micros'  => $old_cost,
							'cost_source'  => $old_cost_source,
							'blocking'     => true,
							'block_reason' => '' !== $block_reason ? $block_reason : null,
						),
						array(
							'state'           => BudgetLedger::STATE_SETTLED,
							'cost_micros'     => $new_cost,
							'cost_source'     => $new_cost_source,
							'blocking'        => false,
							'block_reason'    => '' !== $block_reason ? $block_reason : null,
							'resolution'      => $resolution->value,
							'resolution_note' => $trimmed_note,
							'actor_id'        => $actor_id,
						)
					);

					$count_rows         = $tx->select_rows(
						$tx->prepare(
							'SELECT COUNT(*) AS cnt FROM %i WHERE blocking = 1',
							$tx->requests_table()
						)
					);
					$remaining_blocking = isset( $count_rows[0]->cnt ) ? (int) $count_rows[0]->cnt : 1;
					$unlocked           = 0 === $remaining_blocking && $lock_free;

					return new ResolutionResult(
						$attempt_id,
						$old_cost,
						$new_cost,
						$resolution,
						$remaining_blocking,
						$unlocked
					);
				}
			);
		} catch ( GatewayError | InvalidArgumentException $error ) {
			throw $error;
		} catch ( Throwable ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'Could not resolve the blocking attempt; the spending lock remains active.'
			);
		}

		if ( $result->unlocked ) {
			$this->fire_unlocked( $attempt_id, $actor_id );
		}

		return $result;
	}

	/**
	 * Enforces the 5-minute cooldown after an unrecorded_outcome attempt's deadline.
	 *
	 * @param string|null $expires_at Stored UTC deadline.
	 * @param int         $now_ts     Current Unix timestamp.
	 * @return void
	 */
	private function assert_unrecorded_cooldown_elapsed( ?string $expires_at, int $now_ts ): void {
		if ( null === $expires_at || '' === $expires_at ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'Cannot verify the resolution cooldown because the attempt has no recorded deadline.'
			);
		}

		$deadline_ts = $this->clock->parse_utc_datetime( $expires_at );

		if ( null === $deadline_ts ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'Cannot verify the resolution cooldown because the recorded deadline is invalid.'
			);
		}

		$earliest = $deadline_ts + self::UNRECORDED_COOLDOWN_SECONDS;

		if ( $now_ts < $earliest ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'An unrecorded outcome cannot be resolved until five minutes after its deadline.',
				$earliest - $now_ts
			);
		}
	}

	/**
	 * Determines new cost, cost source, counter deltas and whether the execution lock must be freed.
	 *
	 * @param string         $state             Current attempt state.
	 * @param ResolutionKind $resolution        Reconciled or Override.
	 * @param int            $reserved_micros   Original reservation amount.
	 * @param int|null       $old_cost          Previously recorded cost, or null if still sent.
	 * @param string|null    $old_cost_source   Previously recorded cost source.
	 * @param int|null       $final_cost_micros Provider-reported cost when reconciling.
	 * @return array{0: int, 1: string, 2: int, 3: int, 4: bool}
	 */
	private function compute_resolution_plan(
		string $state,
		ResolutionKind $resolution,
		int $reserved_micros,
		?int $old_cost,
		?string $old_cost_source,
		?int $final_cost_micros,
	): array {
		if ( BudgetLedger::STATE_SENT === $state ) {
			// Failed settlement left state = sent: reserved_micros is still in counter reserved, nothing in spent yet.
			$new_cost        = ResolutionKind::Reconciled === $resolution && null !== $final_cost_micros
				? $final_cost_micros
				: $reserved_micros;
			$new_cost_source = ResolutionKind::Reconciled === $resolution && null !== $final_cost_micros
				? CostSource::Reported->value
				: CostSource::Estimated->value;

			return array( $new_cost, $new_cost_source, $new_cost, $reserved_micros, true );
		}

		// State is 'settled' (over_reservation) or 'unresolved' (provisional charge already applied to spent).
		$baseline        = $old_cost ?? 0;
		$new_cost        = ResolutionKind::Reconciled === $resolution && null !== $final_cost_micros
			? $final_cost_micros
			: $baseline;
		$new_cost_source = ResolutionKind::Reconciled === $resolution && null !== $final_cost_micros
			? CostSource::Reported->value
			: ( null !== $old_cost_source && '' !== $old_cost_source ? $old_cost_source : CostSource::Estimated->value );
		$spent_delta     = $new_cost - $baseline;

		return array( $new_cost, $new_cost_source, $spent_delta, 0, false );
	}

	/**
	 * Reads site_period, user_id and user_period before starting the transaction so rows lock in fixed order.
	 *
	 * @param int $attempt_id Attempt id.
	 * @return array{site_period: string, user_id: int, user_period: string}|null
	 */
	private function read_attempt_metadata( int $attempt_id ): ?array {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$res = $this->query_prepared(
				$db,
				'SELECT site_period, user_id, user_period FROM %i WHERE id = %d LIMIT 1',
				$db->prefix . 'aiw_ai_requests',
				$attempt_id
			);

			if ( false === $res || ! isset( $db->last_result[0] ) ) {
				return null;
			}

			$row = $db->last_result[0];

			return array(
				'site_period' => (string) $row->site_period,
				'user_id'     => (int) $row->user_id,
				'user_period' => (string) $row->user_period,
			);
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Ensures the attempt's period counter rows exist before locking them.
	 *
	 * @param string $site_period Site monthly period.
	 * @param int    $user_id     User id.
	 * @param string $user_period User daily period.
	 * @param string $now_utc     UTC timestamp.
	 * @return void
	 */
	private function ensure_period_counters( string $site_period, int $user_id, string $user_period, string $now_utc ): void {
		$db    = $this->db();
		$table = $db->prefix . 'aiw_ai_counters';
		$quiet = $db->suppress_errors( true );

		try {
			$rows = array(
				array( BudgetLedger::SCOPE_SITE, BudgetLedger::SITE_SCOPE_ID, $site_period ),
			);

			if ( $user_id > 0 ) {
				$rows[] = array( BudgetLedger::SCOPE_USER, $user_id, $user_period );
			}

			foreach ( $rows as $spec ) {
				$res = $this->query_prepared(
					$db,
					'INSERT IGNORE INTO %i (scope_type, scope_id, period_key, updated_at) VALUES (%s, %d, %s, %s)',
					$table,
					$spec[0],
					$spec[1],
					$spec[2],
					$now_utc
				);

				if ( false === $res ) {
					$this->refuse(
						GatewayErrorCode::SpendingLock,
						'Could not prepare ledger counter rows for resolution.'
					);
				}
			}
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Locks the execution lock row FOR UPDATE if present.
	 *
	 * @param TransactionContext $tx Active transaction.
	 * @return stdClass|null
	 */
	private function lock_execution_row_or_null( TransactionContext $tx ): ?stdClass {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT holder_attempt_id FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
				$tx->counters_table(),
				BudgetLedger::LOCK_SCOPE_TYPE,
				BudgetLedger::SITE_SCOPE_ID,
				BudgetLedger::LOCK_PERIOD_KEY
			)
		);

		return $rows[0] ?? null;
	}

	/**
	 * Locks a period counter row FOR UPDATE.
	 *
	 * @param TransactionContext $tx         Active transaction.
	 * @param string             $scope_type site or user.
	 * @param int                $scope_id   Scope id.
	 * @param string             $period_key Period key.
	 * @return void
	 * @throws TransactionFailedException When the counter row is missing.
	 */
	private function lock_counter_row( TransactionContext $tx, string $scope_type, int $scope_id, string $period_key ): void {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT spent_micros, reserved_micros FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
				$tx->counters_table(),
				$scope_type,
				$scope_id,
				$period_key
			)
		);

		if ( ! isset( $rows[0] ) ) {
			throw new TransactionFailedException( 'Expected counter row missing during resolution.' );
		}
	}

	/**
	 * Applies signed spent_delta and optional reserved_release to a locked counter row without unsigned underflow.
	 *
	 * @param TransactionContext $tx               Active transaction.
	 * @param string             $scope_type       site or user.
	 * @param int                $scope_id         Scope id.
	 * @param string             $period_key       Period key.
	 * @param int                $reserved_release Reserved micro-dollars to clear.
	 * @param int                $spent_delta      Signed adjustment to spent_micros.
	 * @param string             $now_utc          UTC timestamp.
	 * @return void
	 */
	private function adjust_counter(
		TransactionContext $tx,
		string $scope_type,
		int $scope_id,
		string $period_key,
		int $reserved_release,
		int $spent_delta,
		string $now_utc,
	): void {
		if ( $spent_delta >= 0 ) {
			$updated = $tx->execute(
				$tx->prepare(
					'UPDATE %i SET reserved_micros = CASE WHEN reserved_micros >= %d THEN reserved_micros - %d ELSE 0 END, spent_micros = spent_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
					$tx->counters_table(),
					$reserved_release,
					$reserved_release,
					$spent_delta,
					$now_utc,
					$scope_type,
					$scope_id,
					$period_key,
					$tx->guard()
				)
			);
		} else {
			$reduction = abs( $spent_delta );
			$updated   = $tx->execute(
				$tx->prepare(
					'UPDATE %i SET reserved_micros = CASE WHEN reserved_micros >= %d THEN reserved_micros - %d ELSE 0 END, spent_micros = CASE WHEN spent_micros >= %d THEN spent_micros - %d ELSE 0 END, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
					$tx->counters_table(),
					$reserved_release,
					$reserved_release,
					$reduction,
					$reduction,
					$now_utc,
					$scope_type,
					$scope_id,
					$period_key,
					$tx->guard()
				)
			);
		}

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
		}
	}

	/**
	 * Throws a GatewayError with a safe domain message.
	 *
	 * @param GatewayErrorCode $code        Error code.
	 * @param string           $message     Safe message.
	 * @param int|null         $retry_after Optional Retry-After seconds.
	 * @return never
	 * @throws GatewayError Always.
	 */
	private function refuse( GatewayErrorCode $code, string $message, ?int $retry_after = null ): never {
		throw new GatewayError( $code, $message, $retry_after ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Safe domain error, never printed directly.
	}

	/**
	 * Prepares and executes a query outside TransactionContext.
	 *
	 * @param wpdb   $db      Database handle.
	 * @param string $sql     SQL template.
	 * @param mixed  ...$args Prepare arguments.
	 * @phpstan-param literal-string $sql
	 * @return int|bool
	 */
	private function query_prepared( wpdb $db, string $sql, mixed ...$args ): int|bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Wrapper forwarding literal template and arguments to wpdb::prepare().
		$prepared = $db->prepare( $sql, ...$args );

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			return false;
		}

		return $db->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * Fires aiw_budget_unlocked after COMMIT, isolating listener errors.
	 *
	 * @param int $attempt_id Resolved attempt id.
	 * @param int $actor_id   Acting administrator id.
	 * @return void
	 */
	private function fire_unlocked( int $attempt_id, int $actor_id ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			do_action(
				'aiw_budget_unlocked',
				array(
					'attempt_id' => $attempt_id,
					'actor_id'   => $actor_id,
				)
			);
		} catch ( Throwable $error ) {
			if ( null !== $this->logger ) {
				$this->logger->log(
					'warning',
					'budget',
					'An aiw_budget_unlocked listener failed after commit.',
					array( 'error' => $error->getMessage() )
				);
			}
		}
	}

	/**
	 * Active wpdb instance.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		if ( null !== $this->wpdb ) {
			return $this->wpdb;
		}

		global $wpdb;

		return $wpdb;
	}
}
