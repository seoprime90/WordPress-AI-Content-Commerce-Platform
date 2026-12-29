<?php
/**
 * Recovery and reconciliation of interrupted AI attempts.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Logging\Logger;
use Closure;
use RuntimeException;
use stdClass;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the ledger back to a correct state after a killed process or a failed write.
 *
 * Never calls a provider. Every step re-reads its row under a lock, so running twice or concurrently
 * changes nothing the second time. Works while the gateway schema is not ready and without the lock row.
 */
final class Recovery implements AdmissionRecovery {

	/**
	 * Most expired attempts handled in one run; the rest wait for the next.
	 */
	private const BATCH = 100;

	/**
	 * Constructor.
	 *
	 * @param LedgerTransaction $transactions Ledger transaction runner.
	 * @param PeriodClock       $clock        UTC clock.
	 * @param Logger|null       $logger       Logger.
	 * @param Closure|null      $repair_lock  Makes the migration that creates the lock row run again.
	 * @param wpdb|null         $wpdb         Database connection.
	 */
	public function __construct(
		private readonly LedgerTransaction $transactions,
		private readonly PeriodClock $clock,
		private readonly ?Logger $logger = null,
		private readonly ?Closure $repair_lock = null,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Runs recovery ahead of a costed admission.
	 *
	 * @return void
	 * @throws Throwable When any part of recovery failed; the caller then refuses the request.
	 */
	public function recover_before_admission(): void {
		$this->run();
	}

	/**
	 * Resolves expired attempts and a stranded lock holder, recomputes reserved counters and, when the
	 * lock row is gone and nothing forbids it, has it created again.
	 *
	 * One failing item does not stop the others; the first failure is thrown at the end.
	 *
	 * @return void
	 * @throws Throwable The first failure.
	 */
	public function run(): void {
		$failure = null;
		$steps   = array();

		foreach ( $this->expired_attempts() as $attempt ) {
			$steps[] = fn() => $this->recover_attempt( $attempt );
		}

		$steps[] = fn() => $this->free_stranded_lock();

		foreach ( $steps as $step ) {
			try {
				$step();
			} catch ( Throwable $error ) {
				$failure ??= $error;
			}
		}

		try {
			foreach ( $this->open_periods() as $period ) {
				$this->reconcile_reserved( $period );
			}

			$this->repair_missing_lock();
		} catch ( Throwable $error ) {
			$failure ??= $error;
		}

		if ( null !== $failure ) {
			$this->log( 'error', 'Recovery did not finish.', array( 'error' => get_class( $failure ) ) );
			throw $failure;
		}
	}

	/**
	 * Attempts whose owner is past its stored deadline.
	 *
	 * @return array<int, stdClass>
	 */
	private function expired_attempts(): array {
		return $this->read(
			'SELECT id, user_id, site_period, user_period FROM %i WHERE state IN (%s, %s) AND expires_at <= %s ORDER BY id LIMIT %d',
			$this->table( 'ai_requests' ),
			BudgetLedger::STATE_RESERVED,
			BudgetLedger::STATE_SENT,
			$this->clock->utc_datetime(),
			self::BATCH
		);
	}

	/**
	 * Ends one expired attempt in a single transaction.
	 *
	 * Reserved means never sent, so its money is released. Sent means the provider may have billed it: the
	 * reserved amount is charged provisionally, the attempt blocks and only then is the lock freed.
	 *
	 * @param stdClass $found Attempt as first read.
	 * @return void
	 */
	private function recover_attempt( stdClass $found ): void {
		$id      = (int) $found->id;
		$user_id = (int) $found->user_id;
		$now     = $this->clock->utc_datetime();
		$periods = array( array( BudgetLedger::SCOPE_SITE, BudgetLedger::SITE_SCOPE_ID, (string) $found->site_period ) );

		if ( $user_id > 0 ) {
			$periods[] = array( BudgetLedger::SCOPE_USER, $user_id, (string) $found->user_period );
		}

		$done = $this->transactions->run(
			function ( TransactionContext $tx ) use ( $id, $now, $periods ): ?string {
				// Lock order: lock row, site row, user row, attempt.
				$this->lock_row( $tx );

				foreach ( $periods as $period ) {
					$this->lock_counter( $tx, $period );
				}

				$rows = $tx->select_rows(
					$tx->prepare(
						'SELECT state, costed, reserved_micros FROM %i WHERE id = %d AND state IN (%s, %s) AND expires_at <= %s FOR UPDATE',
						$tx->requests_table(),
						$id,
						BudgetLedger::STATE_RESERVED,
						BudgetLedger::STATE_SENT,
						$now
					)
				);

				if ( ! isset( $rows[0] ) ) {
					return null;
				}

				$costed   = 1 === (int) $rows[0]->costed;
				$sent     = BudgetLedger::STATE_SENT === (string) $rows[0]->state;
				$reserved = $costed ? (int) $rows[0]->reserved_micros : 0;

				if ( ! $sent ) {
					$this->change(
						$tx,
						$tx->prepare(
							'UPDATE %i SET state = %s, settled_at = %s WHERE id = %d AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							BudgetLedger::STATE_RELEASED,
							$now,
							$id,
							$tx->guard()
						)
					);
					$this->move_reserved( $tx, $periods, $reserved, 0, $now );

					return BudgetLedger::STATE_RELEASED;
				}

				if ( ! $costed ) {
					$this->change(
						$tx,
						$tx->prepare(
							'UPDATE %i SET state = %s, cost_micros = 0, cost_source = %s, settled_at = %s WHERE id = %d AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							BudgetLedger::STATE_SETTLED,
							CostSource::Estimated->value,
							$now,
							$id,
							$tx->guard()
						)
					);

					return BudgetLedger::STATE_SETTLED;
				}

				$this->change(
					$tx,
					$tx->prepare(
						'UPDATE %i SET state = %s, cost_micros = %d, cost_source = %s, blocking = 1, block_reason = %s, settled_at = %s WHERE id = %d AND @aiw_tx_guard = %s',
						$tx->requests_table(),
						BudgetLedger::STATE_UNRESOLVED,
						$reserved,
						'provisional',
						BudgetLedger::BLOCK_UNRECORDED_OUTCOME,
						$now,
						$id,
						$tx->guard()
					)
				);
				$this->move_reserved( $tx, $periods, $reserved, $reserved, $now );
				$this->free_lock( $tx, $id, $now );

				return BudgetLedger::STATE_UNRESOLVED;
			}
		);

		if ( null !== $done ) {
			$this->log(
				'warning',
				'An interrupted AI attempt was recovered.',
				array(
					'attempt_id' => $id,
					'state'      => $done,
				)
			);
		}

		if ( BudgetLedger::STATE_UNRESOLVED === $done ) {
			$this->announce_block( $id );
		}
	}

	/**
	 * Turns a lock holder that points to a missing or finished attempt into a blocking item.
	 *
	 * @return void
	 */
	private function free_stranded_lock(): void {
		$now = $this->clock->utc_datetime();

		$holder = $this->transactions->run(
			function ( TransactionContext $tx ) use ( $now ): int {
				$lock   = $this->lock_row( $tx );
				$holder = null === $lock ? 0 : (int) $lock->holder_attempt_id;

				if ( $holder <= 0 ) {
					return 0;
				}

				$rows  = $tx->select_rows( $tx->prepare( 'SELECT state FROM %i WHERE id = %d FOR UPDATE', $tx->requests_table(), $holder ) );
				$state = isset( $rows[0] ) ? (string) $rows[0]->state : null;

				// A live owner or an expired attempt: recover_attempt() is what ends those.
				if ( BudgetLedger::STATE_RESERVED === $state || BudgetLedger::STATE_SENT === $state ) {
					return 0;
				}

				if ( null === $state ) {
					$this->change(
						$tx,
						$tx->prepare(
							"INSERT INTO %i (id, request_uuid, attempt_no, module, task, adapter, provider, model, state, flags, cost_micros, cost_source, site_period, user_period, created_at, expires_at, blocking, block_reason) SELECT %d, %s, 1, 'core', 'unknown', 'unknown', 'unknown', 'unknown', %s, 'stranded_lock', 0, %s, %s, '', %s, %s, 1, %s FROM DUAL WHERE @aiw_tx_guard = %s",
							$tx->requests_table(),
							$holder,
							wp_generate_uuid4(),
							BudgetLedger::STATE_UNRESOLVED,
							'provisional',
							$this->clock->site_period(),
							$now,
							$now,
							BudgetLedger::BLOCK_UNRECORDED_OUTCOME,
							$tx->guard()
						)
					);
				} else {
					$tx->execute(
						$tx->prepare(
							"UPDATE %i SET blocking = 1, block_reason = %s, flags = CONCAT_WS(',', flags, 'stranded_lock'), expires_at = COALESCE(expires_at, %s) WHERE id = %d AND blocking = 0 AND @aiw_tx_guard = %s",
							$tx->requests_table(),
							BudgetLedger::BLOCK_UNRECORDED_OUTCOME,
							$now,
							$holder,
							$tx->guard()
						)
					);
					$tx->assert_same_connection();
				}

				$this->free_lock( $tx, $holder, $now );

				return $holder;
			}
		);

		if ( $holder > 0 ) {
			$this->log( 'warning', 'The execution lock pointed to no running attempt; real requests are blocked.', array( 'attempt_id' => $holder ) );
			$this->announce_block( $holder );
		}
	}

	/**
	 * Counter rows whose reserved amount is non-zero or should be.
	 *
	 * @return array<int, array{string, int, string}>
	 */
	private function open_periods(): array {
		$rows = $this->read(
			'SELECT scope_type, scope_id, period_key FROM %i WHERE scope_type IN (%s, %s) AND reserved_micros > 0'
			. ' UNION SELECT %s, 0, site_period FROM %i WHERE costed = 1 AND state IN (%s, %s)'
			. ' UNION SELECT %s, user_id, user_period FROM %i WHERE costed = 1 AND state IN (%s, %s) AND user_id > 0',
			$this->table( 'ai_counters' ),
			BudgetLedger::SCOPE_SITE,
			BudgetLedger::SCOPE_USER,
			BudgetLedger::SCOPE_SITE,
			$this->table( 'ai_requests' ),
			BudgetLedger::STATE_RESERVED,
			BudgetLedger::STATE_SENT,
			BudgetLedger::SCOPE_USER,
			$this->table( 'ai_requests' ),
			BudgetLedger::STATE_RESERVED,
			BudgetLedger::STATE_SENT
		);

		return array_map(
			static fn( stdClass $row ): array => array( (string) $row->scope_type, (int) $row->scope_id, (string) $row->period_key ),
			$rows
		);
	}

	/**
	 * Recomputes one counter's reserved amount from the ledger, under its row lock.
	 *
	 * @param array{string, int, string} $period Scope type, scope id, period key.
	 * @return void
	 */
	private function reconcile_reserved( array $period ): void {
		$now = $this->clock->utc_datetime();

		$corrected = $this->transactions->run(
			function ( TransactionContext $tx ) use ( $period, $now ): bool {
				list( $scope, $scope_id, $key ) = $period;

				$this->lock_row( $tx );
				$counter = $this->lock_counter( $tx, $period );

				if ( null === $counter ) {
					return false;
				}

				$filter = BudgetLedger::SCOPE_SITE === $scope
					? $tx->prepare( 'site_period = %s', $key )
					: $tx->prepare( 'user_id = %d AND user_period = %s', $scope_id, $key );
				$rows   = $tx->select_rows(
					$tx->prepare(
						'SELECT COALESCE(SUM(reserved_micros), 0) AS total FROM %i WHERE costed = 1 AND state IN (%s, %s) AND ',
						$tx->requests_table(),
						BudgetLedger::STATE_RESERVED,
						BudgetLedger::STATE_SENT
					) . $filter
				);
				$total  = (int) ( $rows[0]->total ?? 0 );

				if ( (int) $counter->reserved_micros === $total ) {
					return false;
				}

				$this->change(
					$tx,
					$tx->prepare(
						'UPDATE %i SET reserved_micros = %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
						$tx->counters_table(),
						$total,
						$now,
						$scope,
						$scope_id,
						$key,
						$tx->guard()
					)
				);

				return true;
			}
		);

		if ( $corrected ) {
			$this->log(
				'warning',
				'A reserved budget counter did not match the ledger and was corrected.',
				array(
					'scope'  => $period[0],
					'period' => $period[2],
				)
			);
		}
	}

	/**
	 * Has the lock row created again when it is missing and no costed attempt is still sent.
	 *
	 * @return void
	 */
	private function repair_missing_lock(): void {
		if ( null === $this->repair_lock ) {
			return;
		}

		$lock = $this->read(
			'SELECT 1 AS found FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s',
			$this->table( 'ai_counters' ),
			BudgetLedger::LOCK_SCOPE_TYPE,
			BudgetLedger::SITE_SCOPE_ID,
			BudgetLedger::LOCK_PERIOD_KEY
		);

		if ( $lock || $this->read( 'SELECT 1 AS found FROM %i WHERE state = %s AND costed = 1 LIMIT 1', $this->table( 'ai_requests' ), BudgetLedger::STATE_SENT ) ) {
			return;
		}

		( $this->repair_lock )();
	}

	/**
	 * Locks the execution lock row, when there is one.
	 *
	 * @param TransactionContext $tx Transaction.
	 * @return stdClass|null
	 */
	private function lock_row( TransactionContext $tx ): ?stdClass {
		return $this->lock_counter( $tx, array( BudgetLedger::LOCK_SCOPE_TYPE, BudgetLedger::SITE_SCOPE_ID, BudgetLedger::LOCK_PERIOD_KEY ) );
	}

	/**
	 * Locks one counter row, when there is one.
	 *
	 * @param TransactionContext         $tx     Transaction.
	 * @param array{string, int, string} $period Scope type, scope id, period key.
	 * @return stdClass|null
	 */
	private function lock_counter( TransactionContext $tx, array $period ): ?stdClass {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT reserved_micros, holder_attempt_id FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
				$tx->counters_table(),
				$period[0],
				$period[1],
				$period[2]
			)
		);

		return $rows[0] ?? null;
	}

	/**
	 * Takes an amount out of reserved and adds another to spent, for each counter of an attempt.
	 *
	 * A counter row that no longer exists is left alone: there is nothing to correct in it.
	 *
	 * @param TransactionContext                     $tx       Transaction.
	 * @param array<int, array{string, int, string}> $periods  Counters.
	 * @param int                                    $reserved Amount leaving reserved.
	 * @param int                                    $spent    Amount added to spent.
	 * @param string                                 $now      UTC time.
	 * @return void
	 */
	private function move_reserved( TransactionContext $tx, array $periods, int $reserved, int $spent, string $now ): void {
		if ( 0 === $reserved && 0 === $spent ) {
			return;
		}

		foreach ( $periods as $period ) {
			$tx->execute(
				$tx->prepare(
					'UPDATE %i SET reserved_micros = CASE WHEN reserved_micros >= %d THEN reserved_micros - %d ELSE 0 END, spent_micros = spent_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
					$tx->counters_table(),
					$reserved,
					$reserved,
					$spent,
					$now,
					$period[0],
					$period[1],
					$period[2],
					$tx->guard()
				)
			);
		}

		$tx->assert_same_connection();
	}

	/**
	 * Clears the lock holder if it is this attempt.
	 *
	 * @param TransactionContext $tx         Transaction.
	 * @param int                $attempt_id Attempt.
	 * @param string             $now        UTC time.
	 * @return void
	 */
	private function free_lock( TransactionContext $tx, int $attempt_id, string $now ): void {
		$tx->execute(
			$tx->prepare(
				'UPDATE %i SET holder_attempt_id = 0, holder_token = NULL, held_since = NULL, updated_at = %s WHERE scope_type = %s AND holder_attempt_id = %d AND @aiw_tx_guard = %s',
				$tx->counters_table(),
				$now,
				BudgetLedger::LOCK_SCOPE_TYPE,
				$attempt_id,
				$tx->guard()
			)
		);
		$tx->assert_same_connection();
	}

	/**
	 * Runs a write that must change exactly one row.
	 *
	 * @param TransactionContext $tx  Transaction.
	 * @param string             $sql Prepared, guarded statement.
	 * @return void
	 * @throws TransactionFailedException When it changed none.
	 */
	private function change( TransactionContext $tx, string $sql ): void {
		if ( 1 !== $tx->execute( $sql ) ) {
			$tx->assert_same_connection();
			throw new TransactionFailedException( 'A recovery write changed nothing.' );
		}
	}

	/**
	 * Reads rows outside a transaction, failing rather than returning an empty list.
	 *
	 * @param string $sql     Statement with placeholders.
	 * @param mixed  ...$args Values.
	 * @return array<int, stdClass>
	 * @throws RuntimeException When the database could not be read.
	 */
	private function read( string $sql, mixed ...$args ): array {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Literal templates from this class.
			if ( false === $db->query( (string) $db->prepare( $sql, ...$args ) ) ) { // @phpstan-ignore argument.type
				throw new RuntimeException( 'Recovery could not read the ledger.' );
			}

			return array_values( $db->last_result ?? array() );
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private function table( string $name ): string {
		return $this->db()->prefix . 'aiw_' . $name;
	}

	/**
	 * Tells listeners that real requests are now blocked. A failing listener changes nothing.
	 *
	 * @param int $attempt_id Blocking attempt.
	 * @return void
	 */
	private function announce_block( int $attempt_id ): void {
		try {
			do_action(
				'aiw_budget_locked',
				array(
					'attempt_id'   => $attempt_id,
					'block_reason' => BudgetLedger::BLOCK_UNRECORDED_OUTCOME,
				)
			);
		} catch ( Throwable $error ) {
			$this->log( 'warning', 'An aiw_budget_locked listener failed.', array( 'error' => get_class( $error ) ) );
		}
	}

	/**
	 * Logs when a logger was supplied.
	 *
	 * @param string               $level   Level.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @return void
	 */
	private function log( string $level, string $message, array $context ): void {
		$this->logger?->log( $level, 'budget', $message, $context );
	}

	/**
	 * Database connection.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		global $wpdb;

		return $this->wpdb ?? $wpdb;
	}
}
