<?php
/**
 * Atomic budget reservation, site-wide execution lock and settlement ledger (AIW-603).
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Contracts\Logging\Logger;
use InvalidArgumentException;
use OverflowException;
use stdClass;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces budget admission, rate limits, idempotency, the site-wide single-flight execution lock,
 * overage settlement and the fail-closed spending lock on InnoDB ledger tables.
 *
 * Every transaction that locks multiple counter rows uses the fixed lock order:
 * lock row -> site row -> user row -> rate row -> ai_requests row.
 */
final class BudgetLedger {

	/**
	 * Scope type for the single site-wide execution lock row in ai_counters.
	 */
	public const LOCK_SCOPE_TYPE = 'lock';

	/**
	 * Scope id for the execution lock row and site counter rows.
	 */
	public const SITE_SCOPE_ID = 0;

	/**
	 * Period key for the execution lock row.
	 */
	public const LOCK_PERIOD_KEY = '';

	/**
	 * Counter scope types.
	 */
	public const SCOPE_SITE = 'site';
	public const SCOPE_USER = 'user';
	public const SCOPE_RATE = 'rate';

	/**
	 * Allowed attempt lifecycle states in ai_requests.
	 */
	public const STATE_RESERVED   = 'reserved';
	public const STATE_SENT       = 'sent';
	public const STATE_UNRESOLVED = 'unresolved';
	public const STATE_SETTLED    = 'settled';
	public const STATE_RELEASED   = 'released';

	/**
	 * Spending lock block reasons.
	 */
	public const BLOCK_OVER_RESERVATION   = 'over_reservation';
	public const BLOCK_UNRECORDED_OUTCOME = 'unrecorded_outcome';

	/**
	 * Margin added to the provider request timeout when setting the sent deadline.
	 */
	public const SENT_DEADLINE_MARGIN_SECONDS = 60;

	/**
	 * Maximum delay allowed between lock acquisition and verified provider send.
	 */
	public const SEND_BY_WINDOW_SECONDS = 10;

	/**
	 * Default Retry-After hint (seconds) when another real request holds the execution lock.
	 */
	public const BUSY_RETRY_AFTER_SECONDS = 5;

	/**
	 * Creates the ledger service.
	 *
	 * @param BudgetConfigStore      $config_store  Reads aiw_ai_budgets without writing defaults.
	 * @param CostCalculator         $calculator    Integer micro-dollar cost arithmetic.
	 * @param LedgerTransaction      $transactions  Guarded REPEATABLE READ transaction runner.
	 * @param PeriodClock            $clock         Site-timezone period keys and UTC timestamps.
	 * @param AdmissionRecovery|null $recovery      Optional AIW-604 recovery hook run before costed admission.
	 * @param SchemaStatus|null      $schema_status Optional schema readiness check for the gateway component.
	 * @param Logger|null            $logger        Optional logger for non-fatal hook/fallback errors.
	 * @param wpdb|null              $wpdb          Database connection; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly BudgetConfigStore $config_store,
		private readonly CostCalculator $calculator,
		private readonly LedgerTransaction $transactions,
		private readonly PeriodClock $clock,
		private readonly ?AdmissionRecovery $recovery = null,
		private readonly ?SchemaStatus $schema_status = null,
		private readonly ?Logger $logger = null,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Atomically reserves budget and rate capacity for one attempt.
	 *
	 * Never calls a provider. On any refusal or error, counters remain unchanged.
	 *
	 * @param ReservationRequest $request Attempt reservation input.
	 * @return Reservation Committed reservation handle.
	 * @throws GatewayError On missing budget, spending lock, busy lock, duplicate key, budget or rate limit.
	 */
	public function reserve( ReservationRequest $request ): Reservation {
		$price            = $request->effective_price();
		$price_snapshot   = $this->encode_price_snapshot( $price );
		$context_manifest = $this->encode_context_manifest( $request->ai_request->context );
		$user_id          = $request->ai_request->userId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$idempotency_key  = $request->ai_request->idempotencyKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$config          = null;
		$reserved_micros = 0;

		if ( $request->costed ) {
			// Recovery first: resolving a sent attempt is what lets a failed gateway step repair the lock row.
			$this->run_recovery_before_admission();
			$this->assert_schema_ready();

			$config = $this->config_store->read();

			if ( ! $config->has_site_budget() ) {
				$this->refuse(
					GatewayErrorCode::BudgetRequired,
					'A monthly site budget must be saved before using a real AI provider.'
				);
			}

			if ( null === $price ) {
				if ( ! $config->allow_unknown_price || 0 === $config->site_monthly_micros ) {
					$this->refuse(
						GatewayErrorCode::Budget,
						'Models without a known price are blocked while a budget applies.'
					);
				}

				$reserved_micros = 0;
			} else {
				try {
					$estimate        = $this->calculator->estimate( $request->ai_request, $price );
					$reserved_micros = $estimate->costMicros ?? 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				} catch ( OverflowException ) {
					$this->refuse(
						GatewayErrorCode::Budget,
						'The estimated request cost exceeds the supported budget range.'
					);
				}
			}

			if ( null !== $request->max_request_cost_micros && $reserved_micros > $request->max_request_cost_micros ) {
				$this->refuse(
					GatewayErrorCode::Budget,
					'The estimated request cost exceeds the per-request maximum.'
				);
			}
		}

		$now_ts      = $this->clock->now();
		$now_utc     = $this->clock->utc_datetime( $now_ts );
		$expires_at  = $this->clock->utc_datetime( $now_ts + $request->ttl_seconds );
		$site_period = $this->clock->site_period( $now_ts );
		$user_period = $this->clock->user_period( $now_ts );
		$rate_period = $this->clock->rate_period( $now_ts );

		if ( null !== $config ) {
			$this->ensure_counter_rows(
				$site_period,
				$user_id,
				$user_period,
				1 === $request->attempt_no && null !== $config->user_requests_per_minute ? $rate_period : null,
				$now_utc
			);
		}

		$exceeded_event = null;

		try {
			$attempt_id = $this->transactions->run(
				function ( TransactionContext $tx ) use (
					$request,
					$config,
					$reserved_micros,
					$user_id,
					$idempotency_key,
					$price_snapshot,
					$context_manifest,
					$now_ts,
					$now_utc,
					$expires_at,
					$site_period,
					$user_period,
					$rate_period,
					&$exceeded_event
				): int {
					if ( $request->costed ) {
						// Lock order #1: execution lock row. Missing or unreadable row refuses fail-closed.
						$lock_row = $this->lock_execution_row( $tx );

						if ( $this->has_blocking_attempt( $tx ) ) {
							$this->refuse(
								GatewayErrorCode::SpendingLock,
								'Real AI requests are blocked until unresolved billing items are resolved.'
							);
						}

						if ( 0 !== (int) $lock_row->holder_attempt_id ) {
							$this->refuse(
								GatewayErrorCode::Busy,
								'Another real AI request is currently in progress.',
								self::BUSY_RETRY_AFTER_SECONDS
							);
						}
					}

					if ( null !== $idempotency_key ) {
						$existing = $this->find_idempotent_in_tx( $tx, $user_id, $idempotency_key, $request->attempt_no );

						if ( null !== $existing ) {
							if ( self::STATE_RELEASED !== $existing->state ) {
								$this->refuse_duplicate( $existing );
							}

							// Released means nothing was ever sent, so the retry may take the key over. This row
							// is locked before the counters, unlike release(); a rare deadlock is retried.
							$freed = $tx->execute(
								$tx->prepare(
									'UPDATE %i SET idempotency_key = NULL WHERE id = %d AND state = %s AND @aiw_tx_guard = %s',
									$tx->requests_table(),
									$existing->id,
									self::STATE_RELEASED,
									$tx->guard()
								)
							);

							if ( 1 !== $freed ) {
								$tx->assert_same_connection();
								throw new TransactionFailedException( 'Could not free the released idempotency key.' );
							}
						}
					}

					if ( null !== $config && null !== $config->site_monthly_micros ) {
						// Lock order #2: site monthly counter row.
						$this->reserve_site_counter( $tx, $site_period, $reserved_micros, $config->site_monthly_micros, $now_utc, $exceeded_event );

						// Lock order #3: user daily counter row (skipped for user_id = 0 system requests).
						if ( $user_id > 0 ) {
							$this->reserve_user_counter( $tx, $user_id, $user_period, $reserved_micros, $config->user_daily_micros, $now_utc, $exceeded_event );
						}

						// Lock order #4: user per-minute rate counter row (first attempt only, user_id > 0).
						if ( $user_id > 0 && 1 === $request->attempt_no && null !== $config->user_requests_per_minute ) {
							$this->reserve_rate_counter( $tx, $user_id, $rate_period, $config->user_requests_per_minute, $now_ts, $now_utc );
						}
					}

					return $this->insert_attempt(
						$tx,
						$request,
						$reserved_micros,
						$price_snapshot,
						$context_manifest,
						$site_period,
						$user_period,
						$now_utc,
						$expires_at
					);
				}
			);
		} catch ( GatewayError $error ) {
			if ( null !== $exceeded_event ) {
				$this->fire_action( 'aiw_budget_exceeded', $exceeded_event );
			}

			throw $error;
		} catch ( ConnectionLostException ) {
			$this->refuse(
				GatewayErrorCode::Busy,
				'The database connection was lost during budget reservation.',
				self::BUSY_RETRY_AFTER_SECONDS
			);
		} catch ( TransactionFailedException $error ) {
			if ( $this->is_duplicate_key_error( $error->getMessage() ) ) {
				if ( null !== $idempotency_key ) {
					$existing = $this->find_by_idempotency_key( $user_id, $idempotency_key, $request->attempt_no );

					if ( null !== $existing ) {
						$this->refuse_duplicate( $existing );
					}
				}

				$this->refuse(
					GatewayErrorCode::Duplicate,
					'This request attempt has already been recorded.'
				);
			}

			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'Budget reservation failed because the ledger could not be updated.'
			);
		}

		return new Reservation(
			$attempt_id,
			$request->request_uuid,
			$request->attempt_no,
			$user_id,
			$request->costed,
			$reserved_micros,
			$site_period,
			$user_period,
			$price,
			$now_utc,
			$expires_at
		);
	}

	/**
	 * Marks a reserved attempt sent, acquiring and post-commit verifying the execution lock for costed adapters.
	 *
	 * If acquisition or verification fails, the reservation/lease is released when safe and a GatewayError is
	 * thrown so the caller never sends a request to the provider.
	 *
	 * @param Reservation $reservation     Committed reservation.
	 * @param int         $timeout_seconds Provider request timeout in seconds (must be >= 1).
	 * @return ExecutionLease Verified lease authorizing exactly one provider call.
	 * @throws InvalidArgumentException When timeout_seconds < 1.
	 * @throws GatewayError             When the lock cannot be acquired or verified.
	 */
	public function acquire_and_mark_sent( Reservation $reservation, int $timeout_seconds ): ExecutionLease {
		if ( $timeout_seconds < 1 ) {
			throw new InvalidArgumentException( 'Request timeout must be at least 1 second.' );
		}

		$now_ts     = $this->clock->now();
		$sent_at    = $this->clock->utc_datetime( $now_ts );
		$expires_at = $this->clock->utc_datetime( $now_ts + $timeout_seconds + self::SENT_DEADLINE_MARGIN_SECONDS );
		$send_by_ts = $now_ts + self::SEND_BY_WINDOW_SECONDS;

		if ( ! $reservation->costed ) {
			return $this->mark_non_costed_sent( $reservation, $sent_at, $expires_at, $send_by_ts );
		}

		$this->assert_schema_ready();

		$token        = bin2hex( random_bytes( 32 ) );
		$verify_guard = bin2hex( random_bytes( 16 ) );
		$should_free  = false;

		try {
			$acquired_conn_id = $this->transactions->run(
				function ( TransactionContext $tx ) use ( $reservation, $token, $verify_guard, $sent_at, $expires_at, &$should_free ): int {
					// Lock order #1: execution lock row. Missing or unreadable row fails closed.
					$lock_row = $this->lock_execution_row( $tx );

					if ( $this->has_blocking_attempt( $tx ) ) {
						$should_free = true;
						$this->refuse(
							GatewayErrorCode::SpendingLock,
							'Real AI requests are blocked until unresolved billing items are resolved.'
						);
					}

					if ( 0 !== (int) $lock_row->holder_attempt_id ) {
						$should_free = true;
						$this->refuse(
							GatewayErrorCode::Busy,
							'Another real AI request is currently in progress.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					// Lock the attempt row after the lock row.
					$rows = $tx->select_rows(
						$tx->prepare(
							'SELECT state, costed, expires_at FROM %i WHERE id = %d FOR UPDATE',
							$tx->requests_table(),
							$reservation->attempt_id
						)
					);

					if ( ! isset( $rows[0] ) ) {
						$this->refuse(
							GatewayErrorCode::Busy,
							'The reservation no longer exists.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					$attempt = $rows[0];

					if ( self::STATE_RESERVED !== (string) $attempt->state ) {
						$this->refuse(
							GatewayErrorCode::Busy,
							'The reservation is no longer active.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					if ( isset( $attempt->expires_at ) && (string) $attempt->expires_at <= $sent_at ) {
						$should_free = true;
						$this->refuse(
							GatewayErrorCode::Busy,
							'The reservation expired before the provider call started.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					$lock_updated = $tx->execute(
						$tx->prepare(
							'UPDATE %i SET holder_attempt_id = %d, holder_token = %s, held_since = %s, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND holder_attempt_id = 0 AND @aiw_tx_guard = %s',
							$tx->counters_table(),
							$reservation->attempt_id,
							$token,
							$sent_at,
							$sent_at,
							self::LOCK_SCOPE_TYPE,
							self::SITE_SCOPE_ID,
							self::LOCK_PERIOD_KEY,
							$tx->guard()
						)
					);

					if ( 1 !== $lock_updated ) {
						$tx->assert_same_connection();
						$should_free = true;
						$this->refuse(
							GatewayErrorCode::Busy,
							'The execution lock could not be acquired.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					$attempt_updated = $tx->execute(
						$tx->prepare(
							'UPDATE %i SET state = %s, sent_at = %s, expires_at = %s WHERE id = %d AND state = %s AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							self::STATE_SENT,
							$sent_at,
							$expires_at,
							$reservation->attempt_id,
							self::STATE_RESERVED,
							$tx->guard()
						)
					);

					if ( 1 !== $attempt_updated ) {
						$tx->assert_same_connection();
						$this->refuse(
							GatewayErrorCode::Busy,
							'The attempt could not be marked sent.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					// Bind a session marker to this exact connection so the post-commit verification read catches any reconnect.
					$tx->execute( $tx->prepare( 'SET @aiw_lease_conn = %s', $verify_guard ) );

					return $tx->connection_id();
				}
			);
		} catch ( GatewayError $error ) {
			if ( $should_free || GatewayErrorCode::SpendingLock === $error->error ) {
				$this->release_safely( $reservation );
			}

			throw $error;
		} catch ( ConnectionLostException ) {
			// Best effort: if the transaction rolled back on disconnect, release frees the reserved row; if it committed, state is sent so release is a no-op.
			$this->release_safely( $reservation );
			$this->refuse(
				GatewayErrorCode::Busy,
				'The database connection changed during execution lock acquisition.',
				self::BUSY_RETRY_AFTER_SECONDS
			);
		} catch ( TransactionFailedException ) {
			$this->release_safely( $reservation );
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'The execution lock could not be acquired due to a database failure.'
			);
		}

		$lease = new ExecutionLease(
			$reservation,
			$token,
			$sent_at,
			$expires_at,
			$send_by_ts,
			$acquired_conn_id
		);

		$verified = $this->verify_committed_lease( $lease, $verify_guard );

		if ( 'ok' !== $verified ) {
			// We know we never called the provider; release our own sent lease at zero cost if we still hold it.
			$this->release_unsent_lease_safely( $lease );

			if ( 'missing' === $verified ) {
				$this->refuse(
					GatewayErrorCode::SpendingLock,
					'The execution lock could not be verified because the lock row is missing or unreadable.'
				);
			}

			$this->refuse(
				GatewayErrorCode::Busy,
				'The execution lock could not be verified before sending.',
				self::BUSY_RETRY_AFTER_SECONDS
			);
		}

		return $lease;
	}

	/**
	 * Releases an unsent reservation (state 'reserved' -> 'released') and frees its reserved counters.
	 *
	 * @param Reservation $reservation Reservation to release.
	 * @return bool True when released; false if it was already sent, settled or released.
	 */
	public function release( Reservation $reservation ): bool {
		$now_utc = $this->clock->utc_datetime();

		return $this->transactions->run(
			function ( TransactionContext $tx ) use ( $reservation, $now_utc ): bool {
				if ( $reservation->costed ) {
					// Lock order: site -> user -> ai_requests (subsequence of global order).
					$this->lock_counter_row( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period );

					if ( $reservation->user_id > 0 ) {
						$this->lock_counter_row( $tx, self::SCOPE_USER, $reservation->user_id, $reservation->user_period );
					}
				}

				$updated = $tx->execute(
					$tx->prepare(
						'UPDATE %i SET state = %s, settled_at = %s WHERE id = %d AND state = %s AND @aiw_tx_guard = %s',
						$tx->requests_table(),
						self::STATE_RELEASED,
						$now_utc,
						$reservation->attempt_id,
						self::STATE_RESERVED,
						$tx->guard()
					)
				);

				if ( 1 !== $updated ) {
					$tx->assert_same_connection();
					return false;
				}

				if ( $reservation->costed && $reservation->reserved_micros > 0 ) {
					$this->subtract_reserved( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period, $reservation->reserved_micros, $now_utc );

					if ( $reservation->user_id > 0 ) {
						$this->subtract_reserved( $tx, self::SCOPE_USER, $reservation->user_id, $reservation->user_period, $reservation->reserved_micros, $now_utc );
					}
				}

				return true;
			}
		);
	}

	/**
	 * Releases a sent attempt at zero cost when the owner knows no provider call was ever made.
	 *
	 * Requires both the matching attempt id and holder token on the lock row; another attempt's id or token
	 * leaves both the lock and the attempt unchanged.
	 *
	 * @param ExecutionLease $lease Lease that was never sent.
	 * @return bool True when released; false if lock ownership or state did not match.
	 */
	public function release_unsent_lease( ExecutionLease $lease ): bool {
		$reservation = $lease->reservation;
		$now_utc     = $this->clock->utc_datetime();

		if ( ! $reservation->costed ) {
			return $this->transactions->run(
				function ( TransactionContext $tx ) use ( $reservation, $now_utc ): bool {
					$updated = $tx->execute(
						$tx->prepare(
							'UPDATE %i SET state = %s, settled_at = %s WHERE id = %d AND state = %s AND costed = 0 AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							self::STATE_RELEASED,
							$now_utc,
							$reservation->attempt_id,
							self::STATE_SENT,
							$tx->guard()
						)
					);

					if ( 1 !== $updated ) {
						$tx->assert_same_connection();
						return false;
					}

					return true;
				}
			);
		}

		if ( null === $lease->token || '' === $lease->token ) {
			return false;
		}

		$token = $lease->token;

		return $this->transactions->run(
			function ( TransactionContext $tx ) use ( $reservation, $token, $now_utc ): bool {
				// Lock order #1: lock row. Verify ownership before touching anything.
				$lock_row = $this->lock_execution_row_or_null( $tx );

				if ( null === $lock_row || ! $this->lock_matches( $lock_row, $reservation->attempt_id, $token ) ) {
					return false;
				}

				// Lock order #2 & #3: site row, then user row.
				$this->lock_counter_row( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period );

				if ( $reservation->user_id > 0 ) {
					$this->lock_counter_row( $tx, self::SCOPE_USER, $reservation->user_id, $reservation->user_period );
				}

				// Lock order #4: ai_requests guarded transition sent -> released.
				$updated = $tx->execute(
					$tx->prepare(
						'UPDATE %i SET state = %s, settled_at = %s WHERE id = %d AND state = %s AND @aiw_tx_guard = %s',
						$tx->requests_table(),
						self::STATE_RELEASED,
						$now_utc,
						$reservation->attempt_id,
						self::STATE_SENT,
						$tx->guard()
					)
				);

				if ( 1 !== $updated ) {
					$tx->assert_same_connection();
					return false;
				}

				if ( $reservation->reserved_micros > 0 ) {
					$this->subtract_reserved( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period, $reservation->reserved_micros, $now_utc );

					if ( $reservation->user_id > 0 ) {
						$this->subtract_reserved( $tx, self::SCOPE_USER, $reservation->user_id, $reservation->user_period, $reservation->reserved_micros, $now_utc );
					}
				}

				$lock_freed = $tx->execute(
					$tx->prepare(
						'UPDATE %i SET holder_attempt_id = 0, holder_token = NULL, held_since = NULL, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND holder_attempt_id = %d AND holder_token = %s AND @aiw_tx_guard = %s',
						$tx->counters_table(),
						$now_utc,
						self::LOCK_SCOPE_TYPE,
						self::SITE_SCOPE_ID,
						self::LOCK_PERIOD_KEY,
						$reservation->attempt_id,
						$token,
						$tx->guard()
					)
				);

				if ( 1 !== $lock_freed ) {
					$tx->assert_same_connection();
					throw new TransactionFailedException( 'Could not release execution lock for unsent lease.' );
				}

				return true;
			}
		);
	}

	/**
	 * Settles a sent attempt, applying the full cost to spent, freeing reserved and releasing the lock.
	 *
	 * Guarded by both state = 'sent' and exact execution-lock ownership (attempt id + token), so double
	 * settlement or a mismatched lease leaves the lock and attempt unchanged.
	 *
	 * If settlement fails after retries on a costed attempt, tries one small statement setting blocking = 1;
	 * even if that also fails, the execution lock remains held so no further real request can start.
	 *
	 * @param ExecutionLease  $lease Verified lease from acquire_and_mark_sent().
	 * @param SettlementInput $input Provider outcome, usage and billing classification.
	 * @return SettlementResult
	 */
	public function settle( ExecutionLease $lease, SettlementInput $input ): SettlementResult {
		$reservation = $lease->reservation;
		$now_utc     = $this->clock->utc_datetime();

		list( $cost_micros, $cost_source, $flags, $blocking, $block_reason ) = $this->compute_settlement( $reservation, $input );

		$flags_text = $this->format_flags( $flags );

		if ( ! $reservation->costed ) {
			return $this->settle_non_costed( $reservation, $input, $cost_micros, $cost_source, $flags_text, $now_utc );
		}

		if ( null === $lease->token || '' === $lease->token ) {
			return new SettlementResult( false, $cost_micros, $cost_source, false, null, false, null );
		}

		$token              = $lease->token;
		$spent_delta        = $cost_micros ?? 0;
		$max_attempts       = 3;
		$last_error_message = 'unknown';

		for ( $try = 1; $try <= $max_attempts; $try++ ) {
			try {
				$applied = $this->transactions->run(
					function ( TransactionContext $tx ) use (
						$reservation,
						$token,
						$input,
						$cost_micros,
						$cost_source,
						$flags_text,
						$blocking,
						$block_reason,
						$spent_delta,
						$now_utc
					): bool {
						// Lock order #1: execution lock row. Mismatched attempt id or token leaves everything untouched.
						$lock_row = $this->lock_execution_row_or_null( $tx );

						if ( null === $lock_row || ! $this->lock_matches( $lock_row, $reservation->attempt_id, $token ) ) {
							return false;
						}

						// Lock order #2 & #3: site row, then user row (using stored periods, never current clock).
						$this->lock_counter_row( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period );

						if ( $reservation->user_id > 0 ) {
							$this->lock_counter_row( $tx, self::SCOPE_USER, $reservation->user_id, $reservation->user_period );
						}

						// Lock order #4: guarded ai_requests transition sent -> settled.
						$updated = $this->update_attempt_settled(
							$tx,
							$reservation->attempt_id,
							$input,
							$cost_micros,
							$cost_source,
							$flags_text,
							$blocking,
							$block_reason,
							$now_utc
						);

						if ( 1 !== $updated ) {
							$tx->assert_same_connection();
							return false;
						}

						// Move reservation out of reserved_micros and add full cost to spent_micros without a limit check.
						$this->apply_settlement_to_counter(
							$tx,
							self::SCOPE_SITE,
							self::SITE_SCOPE_ID,
							$reservation->site_period,
							$reservation->reserved_micros,
							$spent_delta,
							$now_utc
						);

						if ( $reservation->user_id > 0 ) {
							$this->apply_settlement_to_counter(
								$tx,
								self::SCOPE_USER,
								$reservation->user_id,
								$reservation->user_period,
								$reservation->reserved_micros,
								$spent_delta,
								$now_utc
							);
						}

						// Release the execution lock in the same transaction.
						$lock_freed = $tx->execute(
							$tx->prepare(
								'UPDATE %i SET holder_attempt_id = 0, holder_token = NULL, held_since = NULL, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND holder_attempt_id = %d AND holder_token = %s AND @aiw_tx_guard = %s',
								$tx->counters_table(),
								$now_utc,
								self::LOCK_SCOPE_TYPE,
								self::SITE_SCOPE_ID,
								self::LOCK_PERIOD_KEY,
								$reservation->attempt_id,
								$token,
								$tx->guard()
							)
						);

						if ( 1 !== $lock_freed ) {
							$tx->assert_same_connection();
							throw new TransactionFailedException( 'Could not release execution lock during settlement.' );
						}

						return true;
					},
					1
				);

				if ( ! $applied ) {
					return $this->settle_late( $reservation, $input, $cost_micros, $cost_source, $flags, $now_utc )
						?? new SettlementResult( false, $cost_micros, $cost_source, false, null, false, null );
				}

				if ( $blocking ) {
					$this->fire_action(
						'aiw_budget_locked',
						array(
							'attempt_id'      => $reservation->attempt_id,
							'request_uuid'    => $reservation->request_uuid,
							'block_reason'    => $block_reason,
							'reserved_micros' => $reservation->reserved_micros,
							'cost_micros'     => $cost_micros,
						)
					);
				}

				$this->maybe_fire_budget_exceeded_after_settlement( $reservation );

				$warning = $blocking
					? __( 'Actual request cost exceeded the reservation; real AI requests are locked until an administrator resolves it.', 'aiw-platform' )
					: null;

				return new SettlementResult( true, $cost_micros, $cost_source, $blocking, $block_reason, false, $warning );
			} catch ( ConnectionLostException | TransactionFailedException $error ) {
				$last_error_message = $error->getMessage();

				if ( $try < $max_attempts ) {
					usleep( random_int( 10000, 40000 ) );
				}
			}
		}

		// Settlement failed after retries: try one small statement setting blocking = 1. Lock stays held regardless.
		$fallback_blocked = $this->try_mark_blocking_fallback( $reservation->attempt_id );

		if ( $fallback_blocked ) {
			$this->fire_action(
				'aiw_budget_locked',
				array(
					'attempt_id'      => $reservation->attempt_id,
					'request_uuid'    => $reservation->request_uuid,
					'block_reason'    => self::BLOCK_UNRECORDED_OUTCOME,
					'reserved_micros' => $reservation->reserved_micros,
					'cost_micros'     => null,
				)
			);
		}

		$this->log_warning(
			'Failed to settle costed AI attempt after retries; execution lock kept held.',
			array(
				'attempt_id'       => $reservation->attempt_id,
				'fallback_blocked' => $fallback_blocked,
				'error'            => $last_error_message,
			)
		);

		return new SettlementResult(
			false,
			$cost_micros,
			$cost_source,
			true,
			self::BLOCK_UNRECORDED_OUTCOME,
			true,
			__( 'The provider reply was received, but billing settlement could not be recorded; further real AI requests are paused until resolved.', 'aiw-platform' )
		);
	}

	/**
	 * Records a reply that arrives after recovery gave up on its attempt, once.
	 *
	 * Only a reply that carries the provider's own usage replaces the recorded cost; anything else leaves
	 * the provisional charge. It never clears a block. An amount an administrator reconciled is only ever
	 * raised, and a resolved attempt that now exceeds its reservation blocks again.
	 *
	 * @param Reservation     $reservation Reservation.
	 * @param SettlementInput $input       Reply.
	 * @param int|null        $cost_micros Computed cost.
	 * @param CostSource      $cost_source Computed cost source.
	 * @param string[]        $flags       Computed flags.
	 * @param string          $now_utc     UTC time.
	 * @return SettlementResult|null Null when there is no recovered attempt to update.
	 */
	private function settle_late( Reservation $reservation, SettlementInput $input, ?int $cost_micros, CostSource $cost_source, array $flags, string $now_utc ): ?SettlementResult {
		// A failed reply under its reservation never changes a recorded or reconciled amount.
		$over = in_array( self::BLOCK_OVER_RESERVATION, $flags, true );

		// With one token count missing, the other may already prove an overage; that much is known.
		if ( null === $input->usage || ( ! $over && ( SettlementInput::OUTCOME_SUCCEEDED !== $input->outcome || in_array( 'unknown_usage', $flags, true ) ) ) ) {
			$cost_micros = null;
		}

		$result = $this->transactions->run(
			function ( TransactionContext $tx ) use ( $reservation, $input, $cost_micros, $cost_source, $over, $now_utc ): ?array {
				$this->lock_execution_row_or_null( $tx );
				$this->lock_counter_row( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period );

				if ( $reservation->user_id > 0 ) {
					// Erasing the user removes this row; the site total must still be corrected.
					$tx->select_rows(
						$tx->prepare(
							'SELECT spent_micros FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
							$tx->counters_table(),
							self::SCOPE_USER,
							$reservation->user_id,
							$reservation->user_period
						)
					);
				}

				$rows = $tx->select_rows(
					$tx->prepare(
						"SELECT state, cost_micros, cost_source, flags, blocking, resolution FROM %i WHERE id = %d AND request_uuid = %s AND costed = 1 AND block_reason = %s AND (state = %s OR resolution IS NOT NULL) AND FIND_IN_SET('late_reply', COALESCE(flags, '')) = 0 FOR UPDATE",
						$tx->requests_table(),
						$reservation->attempt_id,
						$reservation->request_uuid,
						self::BLOCK_UNRECORDED_OUTCOME,
						self::STATE_UNRESOLVED
					)
				);

				if ( ! isset( $rows[0] ) ) {
					return null;
				}

				$row     = $rows[0];
				$old     = (int) $row->cost_micros;
				$new     = $cost_micros ?? $old;
				$source  = null === $cost_micros ? (string) $row->cost_source : $cost_source->value;
				$blocked = 1 === (int) $row->blocking;

				if ( ResolutionKind::Reconciled->value === $row->resolution && $new <= $old ) {
					$new    = $old;
					$source = (string) $row->cost_source;
				}

				// Resolved, and now known to cost more than was held for it: block again.
				$reblock = ! $blocked && ( ( $over && null === $cost_micros ) || $new > max( $old, $reservation->reserved_micros ) );
				$marks   = array_filter( array( (string) $row->flags, 'late_reply', $over ? self::BLOCK_OVER_RESERVATION : '' ) );
				$usage   = $input->usage;

				$updated = $tx->execute(
					$tx->prepare(
						'UPDATE %i SET outcome = %s, cost_micros = %d, cost_source = %s, flags = %s, blocking = %d, block_reason = CASE WHEN %d = 1 THEN %s ELSE block_reason END, input_tokens = CASE WHEN %d = 1 THEN %d ELSE input_tokens END, output_tokens = CASE WHEN %d = 1 THEN %d ELSE output_tokens END, thought_tokens = CASE WHEN %d = 1 THEN %d ELSE thought_tokens END, latency_ms = CASE WHEN %d = 1 THEN %d ELSE latency_ms END, reported_model = CASE WHEN %d = 1 THEN %s ELSE reported_model END WHERE id = %d AND @aiw_tx_guard = %s',
						$tx->requests_table(),
						$input->outcome,
						$new,
						$source,
						implode( ',', array_unique( $marks ) ),
						$blocked || $reblock ? 1 : 0,
						$reblock ? 1 : 0,
						self::BLOCK_OVER_RESERVATION,
						null !== $usage ? 1 : 0,
						$usage->inputTokens ?? 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						null !== $usage ? 1 : 0,
						$usage->outputTokens ?? 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						null !== $usage ? 1 : 0,
						$usage->thoughtTokens ?? 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						null !== $input->latency_ms ? 1 : 0,
						$input->latency_ms ?? 0,
						null !== $input->reported_model ? 1 : 0,
						$input->reported_model ?? '',
						$reservation->attempt_id,
						$tx->guard()
					)
				);

				if ( 1 !== $updated ) {
					$tx->assert_same_connection();
					throw new TransactionFailedException( 'Could not record a late reply.' );
				}

				if ( $new !== $old ) {
					$periods = array( array( self::SCOPE_SITE, self::SITE_SCOPE_ID, $reservation->site_period ) );

					if ( $reservation->user_id > 0 ) {
						$periods[] = array( self::SCOPE_USER, $reservation->user_id, $reservation->user_period );
					}

					foreach ( $periods as $period ) {
						// spent_micros is unsigned: subtract in its own branch so it cannot wrap below zero.
						$tx->execute(
							$tx->prepare(
								'UPDATE %i SET spent_micros = CASE WHEN spent_micros + %d >= %d THEN spent_micros + %d - %d ELSE 0 END, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
								$tx->counters_table(),
								$new,
								$old,
								$new,
								$old,
								$now_utc,
								$period[0],
								$period[1],
								$period[2],
								$tx->guard()
							)
						);
					}

					$tx->assert_same_connection();
				}

				return array( $new, $source, $blocked || $reblock, $reblock );
			}
		);

		if ( null === $result ) {
			return null;
		}

		list( $new, $source, $blocking, $reblocked ) = $result;

		if ( $reblocked ) {
			$this->fire_action(
				'aiw_budget_locked',
				array(
					'attempt_id'      => $reservation->attempt_id,
					'request_uuid'    => $reservation->request_uuid,
					'block_reason'    => self::BLOCK_OVER_RESERVATION,
					'reserved_micros' => $reservation->reserved_micros,
					'cost_micros'     => $new,
				)
			);
		}

		return new SettlementResult(
			true,
			$new,
			CostSource::tryFrom( $source ) ?? CostSource::Estimated,
			$blocking,
			$blocking ? ( $reblocked ? self::BLOCK_OVER_RESERVATION : self::BLOCK_UNRECORDED_OUTCOME ) : null,
			false,
			$blocking ? __( 'The reply arrived after its deadline; real AI requests are locked until an administrator resolves it.', 'aiw-platform' ) : null
		);
	}

	/**
	 * Looks up an existing attempt by its unique idempotency key tuple.
	 *
	 * @param int    $user_id         User id.
	 * @param string $idempotency_key Idempotency key.
	 * @param int    $attempt_no      1-based attempt number.
	 * @return AttemptRecord|null
	 */
	public function find_by_idempotency_key( int $user_id, string $idempotency_key, int $attempt_no = 1 ): ?AttemptRecord {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$db->last_error = '';
			$res            = $this->query_prepared(
				$db,
				'SELECT * FROM %i WHERE user_id = %d AND idempotency_key = %s AND attempt_no = %d LIMIT 1',
				$db->prefix . 'aiw_ai_requests',
				$user_id,
				$idempotency_key,
				$attempt_no
			);

			if ( false === $res || ! isset( $db->last_result[0] ) ) {
				return null;
			}

			return AttemptRecord::from_row( $db->last_result[0] );
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Reads current execution lock holder, age and count of blocking attempts (for status reporting).
	 *
	 * @return ExecutionLockStatus
	 */
	public function lock_status(): ExecutionLockStatus {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$lock_res = $this->query_prepared(
				$db,
				'SELECT holder_attempt_id, held_since FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s LIMIT 1',
				$db->prefix . 'aiw_ai_counters',
				self::LOCK_SCOPE_TYPE,
				self::SITE_SCOPE_ID,
				self::LOCK_PERIOD_KEY
			);

			$lock_row = ( false !== $lock_res && isset( $db->last_result[0] ) )
				? $db->last_result[0]
				: null;

			$blocking_res   = $this->query_prepared(
				$db,
				'SELECT COUNT(*) AS cnt FROM %i WHERE blocking = 1',
				$db->prefix . 'aiw_ai_requests'
			);
			$blocking_count = ( false !== $blocking_res && isset( $db->last_result[0] ) )
				? (int) $db->last_result[0]->cnt
				: 0;

			if ( null === $lock_row ) {
				return new ExecutionLockStatus( false, false, 0, null, null, $blocking_count );
			}

			$holder     = (int) ( $lock_row->holder_attempt_id ?? 0 );
			$held       = $holder > 0;
			$held_since = isset( $lock_row->held_since ) ? (string) $lock_row->held_since : null;
			$age        = null;

			if ( $held && null !== $held_since ) {
				$since_ts = $this->clock->parse_utc_datetime( $held_since );

				if ( null !== $since_ts ) {
					$age = max( 0, $this->clock->now() - $since_ts );
				}
			}

			return new ExecutionLockStatus( true, $held, $holder, $held_since, $age, $blocking_count );
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Lists all currently blocking attempts (ordered oldest first) for status and reconciliation screens.
	 *
	 * @return AttemptRecord[]
	 */
	public function blocking_attempts(): array {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$res = $this->query_prepared(
				$db,
				'SELECT * FROM %i WHERE blocking = 1 ORDER BY id ASC',
				$db->prefix . 'aiw_ai_requests'
			);

			if ( false === $res ) {
				return array();
			}

			$attempts = array();

			foreach ( $db->last_result ?? array() as $row ) {
				$attempts[] = AttemptRecord::from_row( $row );
			}

			return $attempts;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Refuses unless both platform schemas are ready, when SchemaStatus was supplied (ADR-024).
	 *
	 * @return void
	 */
	private function assert_schema_ready(): void {
		if ( null === $this->schema_status ) {
			return;
		}

		try {
			$ready = SchemaState::Ready === $this->schema_status->state( 'core' )
				&& SchemaState::Ready === $this->schema_status->state( 'gateway' );
		} catch ( Throwable ) {
			$ready = false;
		}

		if ( ! $ready ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'The database schema is not ready.'
			);
		}
	}

	/**
	 * Invokes the AIW-604 recovery seam before costed admission; fails closed if recovery throws.
	 *
	 * @return void
	 * @throws GatewayError When recovery fails.
	 */
	private function run_recovery_before_admission(): void {
		if ( null === $this->recovery ) {
			return;
		}

		try {
			$this->recovery->recover_before_admission();
		} catch ( GatewayError $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			$this->log_warning(
				'Pre-admission recovery failed; refusing costed request.',
				array( 'error' => $error->getMessage() )
			);

			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'Ledger recovery failed before admission.'
			);
		}
	}

	/**
	 * Inserts missing site, user and rate counter rows BEFORE the transaction starts.
	 *
	 * Never creates the lock row: only migrations may create the lock row.
	 *
	 * @param string      $site_period Site monthly period key.
	 * @param int         $user_id     User id (0 skips user and rate rows).
	 * @param string      $user_period User daily period key.
	 * @param string|null $rate_period Per-minute rate period key, or null to skip.
	 * @param string      $now_utc     UTC timestamp.
	 * @return void
	 */
	private function ensure_counter_rows(
		string $site_period,
		int $user_id,
		string $user_period,
		?string $rate_period,
		string $now_utc,
	): void {
		$db    = $this->db();
		$table = $db->prefix . 'aiw_ai_counters';
		$quiet = $db->suppress_errors( true );

		try {
			$rows = array(
				array( self::SCOPE_SITE, self::SITE_SCOPE_ID, $site_period ),
			);

			if ( $user_id > 0 ) {
				$rows[] = array( self::SCOPE_USER, $user_id, $user_period );

				if ( null !== $rate_period ) {
					$rows[] = array( self::SCOPE_RATE, $user_id, $rate_period );
				}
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
						'Could not prepare ledger counter rows.'
					);
				}
			}
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Locks the execution lock row FOR UPDATE, refusing if it is missing or unreadable.
	 *
	 * @param TransactionContext $tx Active transaction.
	 * @return stdClass Lock row.
	 */
	private function lock_execution_row( TransactionContext $tx ): stdClass {
		$row = $this->lock_execution_row_or_null( $tx );

		if ( null === $row ) {
			$this->refuse(
				GatewayErrorCode::SpendingLock,
				'The execution lock row is missing; real AI requests are refused.'
			);
		}

		return $row;
	}

	/**
	 * Locks the execution lock row FOR UPDATE and returns it, or null if absent.
	 *
	 * @param TransactionContext $tx Active transaction.
	 * @return stdClass|null
	 */
	private function lock_execution_row_or_null( TransactionContext $tx ): ?stdClass {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT holder_attempt_id, holder_token, held_since FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
				$tx->counters_table(),
				self::LOCK_SCOPE_TYPE,
				self::SITE_SCOPE_ID,
				self::LOCK_PERIOD_KEY
			)
		);

		return $rows[0] ?? null;
	}

	/**
	 * Whether any row in ai_requests currently has blocking = 1.
	 *
	 * @param TransactionContext $tx Active transaction.
	 * @return bool
	 */
	private function has_blocking_attempt( TransactionContext $tx ): bool {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT id FROM %i WHERE blocking = 1 LIMIT 1',
				$tx->requests_table()
			)
		);

		return array() !== $rows;
	}

	/**
	 * Looks up an existing idempotent attempt inside the active transaction.
	 *
	 * @param TransactionContext $tx              Active transaction.
	 * @param int                $user_id         User id.
	 * @param string             $idempotency_key Key.
	 * @param int                $attempt_no      Attempt number.
	 * @return AttemptRecord|null
	 */
	private function find_idempotent_in_tx( TransactionContext $tx, int $user_id, string $idempotency_key, int $attempt_no ): ?AttemptRecord {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND idempotency_key = %s AND attempt_no = %d LIMIT 1 FOR UPDATE',
				$tx->requests_table(),
				$user_id,
				$idempotency_key,
				$attempt_no
			)
		);

		return isset( $rows[0] ) ? AttemptRecord::from_row( $rows[0] ) : null;
	}

	/**
	 * Locks and reserves against the site monthly counter row.
	 *
	 * @param TransactionContext        $tx             Active transaction.
	 * @param string                    $site_period    YYYY-MM period key.
	 * @param int                       $amount         Micro-dollars to reserve.
	 * @param int                       $limit          Monthly limit in micro-dollars.
	 * @param string                    $now_utc        UTC timestamp.
	 * @param array<string, mixed>|null $exceeded_event Populated if budget is exceeded.
	 * @return void
	 */
	private function reserve_site_counter(
		TransactionContext $tx,
		string $site_period,
		int $amount,
		int $limit,
		string $now_utc,
		?array &$exceeded_event,
	): void {
		$row      = $this->lock_counter_row( $tx, self::SCOPE_SITE, self::SITE_SCOPE_ID, $site_period );
		$spent    = (int) $row->spent_micros;
		$reserved = (int) $row->reserved_micros;

		if ( ! $this->fits_limit( $spent, $reserved, $amount, $limit ) ) {
			$exceeded_event = array(
				'scope'           => self::SCOPE_SITE,
				'period'          => $site_period,
				'limit_micros'    => $limit,
				'spent_micros'    => $spent,
				'reserved_micros' => $reserved,
				'amount_micros'   => $amount,
			);

			$this->refuse(
				GatewayErrorCode::Budget,
				'The monthly site AI budget has been reached.'
			);
		}

		if ( 0 === $amount ) {
			return;
		}

		$updated = $tx->execute(
			$tx->prepare(
				'UPDATE %i SET reserved_micros = reserved_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND spent_micros + reserved_micros + %d <= %d AND @aiw_tx_guard = %s',
				$tx->counters_table(),
				$amount,
				$now_utc,
				self::SCOPE_SITE,
				self::SITE_SCOPE_ID,
				$site_period,
				$amount,
				$limit,
				$tx->guard()
			)
		);

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
			$this->refuse(
				GatewayErrorCode::Budget,
				'The monthly site AI budget has been reached.'
			);
		}
	}

	/**
	 * Locks and reserves against the per-user daily counter row.
	 *
	 * @param TransactionContext        $tx             Active transaction.
	 * @param int                       $user_id        Positive user id.
	 * @param string                    $user_period    YYYY-MM-DD period key.
	 * @param int                       $amount         Micro-dollars to reserve.
	 * @param int|null                  $limit          Optional daily limit in micro-dollars.
	 * @param string                    $now_utc        UTC timestamp.
	 * @param array<string, mixed>|null $exceeded_event Populated if budget is exceeded.
	 * @return void
	 */
	private function reserve_user_counter(
		TransactionContext $tx,
		int $user_id,
		string $user_period,
		int $amount,
		?int $limit,
		string $now_utc,
		?array &$exceeded_event,
	): void {
		$row      = $this->lock_counter_row( $tx, self::SCOPE_USER, $user_id, $user_period );
		$spent    = (int) $row->spent_micros;
		$reserved = (int) $row->reserved_micros;

		if ( null !== $limit && ! $this->fits_limit( $spent, $reserved, $amount, $limit ) ) {
			$exceeded_event = array(
				'scope'           => self::SCOPE_USER,
				'user_id'         => $user_id,
				'period'          => $user_period,
				'limit_micros'    => $limit,
				'spent_micros'    => $spent,
				'reserved_micros' => $reserved,
				'amount_micros'   => $amount,
			);

			$this->refuse(
				GatewayErrorCode::Budget,
				'The daily user AI budget has been reached.'
			);
		}

		if ( 0 === $amount ) {
			return;
		}

		if ( null !== $limit ) {
			$updated = $tx->execute(
				$tx->prepare(
					'UPDATE %i SET reserved_micros = reserved_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND spent_micros + reserved_micros + %d <= %d AND @aiw_tx_guard = %s',
					$tx->counters_table(),
					$amount,
					$now_utc,
					self::SCOPE_USER,
					$user_id,
					$user_period,
					$amount,
					$limit,
					$tx->guard()
				)
			);
		} else {
			$updated = $tx->execute(
				$tx->prepare(
					'UPDATE %i SET reserved_micros = reserved_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
					$tx->counters_table(),
					$amount,
					$now_utc,
					self::SCOPE_USER,
					$user_id,
					$user_period,
					$tx->guard()
				)
			);
		}

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
			$this->refuse(
				GatewayErrorCode::Budget,
				'The daily user AI budget has been reached.'
			);
		}
	}

	/**
	 * Locks and increments the per-user per-minute rate counter row.
	 *
	 * @param TransactionContext $tx          Active transaction.
	 * @param int                $user_id     Positive user id.
	 * @param string             $rate_period YYYY-MM-DD HH:MM UTC bucket.
	 * @param int                $limit       Maximum requests per minute.
	 * @param int                $now_ts      Current Unix timestamp.
	 * @param string             $now_utc     Current UTC datetime.
	 * @return void
	 */
	private function reserve_rate_counter(
		TransactionContext $tx,
		int $user_id,
		string $rate_period,
		int $limit,
		int $now_ts,
		string $now_utc,
	): void {
		$row = $this->lock_counter_row( $tx, self::SCOPE_RATE, $user_id, $rate_period );

		if ( (int) $row->request_count >= $limit ) {
			$this->refuse(
				GatewayErrorCode::Rate,
				'The per-user AI rate limit has been reached.',
				$this->clock->seconds_until_next_minute( $now_ts )
			);
		}

		$updated = $tx->execute(
			$tx->prepare(
				'UPDATE %i SET request_count = request_count + 1, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND request_count < %d AND @aiw_tx_guard = %s',
				$tx->counters_table(),
				$now_utc,
				self::SCOPE_RATE,
				$user_id,
				$rate_period,
				$limit,
				$tx->guard()
			)
		);

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
			$this->refuse(
				GatewayErrorCode::Rate,
				'The per-user AI rate limit has been reached.',
				$this->clock->seconds_until_next_minute( $now_ts )
			);
		}
	}

	/**
	 * Inserts a new reserved attempt into ai_requests guarded by @aiw_tx_guard.
	 *
	 * @param TransactionContext $tx               Active transaction.
	 * @param ReservationRequest $request          Request parameters.
	 * @param int                $reserved_micros  Reserved amount.
	 * @param string|null        $price_snapshot   JSON price snapshot, or null.
	 * @param string|null        $context_manifest JSON context manifest, or null.
	 * @param string             $site_period      Site period key.
	 * @param string             $user_period      User period key.
	 * @param string             $now_utc          UTC creation time.
	 * @param string             $expires_at       UTC expiry time.
	 * @return int Inserted attempt id.
	 * @throws TransactionFailedException When insert failed or returned no id.
	 */
	private function insert_attempt(
		TransactionContext $tx,
		ReservationRequest $request,
		int $reserved_micros,
		?string $price_snapshot,
		?string $context_manifest,
		string $site_period,
		string $user_period,
		string $now_utc,
		string $expires_at,
	): int {
		$idempotency_key = $request->ai_request->idempotencyKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$user_id         = $request->ai_request->userId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$task_id         = $request->ai_request->taskId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$inserted = $tx->execute(
			$tx->prepare(
				'INSERT INTO %i (request_uuid, attempt_no, idempotency_key, user_id, module, task, adapter, provider, model, state, reserved_micros, price_snapshot, site_period, user_period, context_manifest, created_at, expires_at, costed, blocking) SELECT %s, %d, CASE WHEN %d = 1 THEN %s ELSE NULL END, %d, %s, %s, %s, %s, %s, %s, %d, CASE WHEN %d = 1 THEN %s ELSE NULL END, %s, %s, CASE WHEN %d = 1 THEN %s ELSE NULL END, %s, %s, %d, 0 FROM DUAL WHERE @aiw_tx_guard = %s',
				$tx->requests_table(),
				$request->request_uuid,
				$request->attempt_no,
				null !== $idempotency_key ? 1 : 0,
				$idempotency_key ?? '',
				$user_id,
				$request->module,
				$task_id,
				$request->model->adapter,
				$request->model->provider,
				$request->model->model,
				self::STATE_RESERVED,
				$reserved_micros,
				null !== $price_snapshot ? 1 : 0,
				$price_snapshot ?? '',
				$site_period,
				$user_period,
				null !== $context_manifest ? 1 : 0,
				$context_manifest ?? '',
				$now_utc,
				$expires_at,
				$request->costed ? 1 : 0,
				$tx->guard()
			)
		);

		if ( 1 !== $inserted ) {
			$tx->assert_same_connection();
			throw new TransactionFailedException( 'Could not insert reserved AI attempt.' );
		}

		$attempt_id = $tx->insert_id();

		if ( $attempt_id <= 0 ) {
			$rows       = $tx->select_rows( 'SELECT LAST_INSERT_ID() AS id' );
			$attempt_id = isset( $rows[0]->id ) ? (int) $rows[0]->id : 0;
		}

		if ( $attempt_id <= 0 ) {
			throw new TransactionFailedException( 'Inserted AI attempt did not produce an id.' );
		}

		return $attempt_id;
	}

	/**
	 * Marks a non-costed (fake adapter) attempt sent without ever touching the execution lock row.
	 *
	 * @param Reservation $reservation Reservation handle.
	 * @param string      $sent_at     UTC sent time.
	 * @param string      $expires_at  UTC deadline.
	 * @param int         $send_by_ts  Send-by timestamp.
	 * @return ExecutionLease
	 */
	private function mark_non_costed_sent( Reservation $reservation, string $sent_at, string $expires_at, int $send_by_ts ): ExecutionLease {
		try {
			$conn_id = $this->transactions->run(
				function ( TransactionContext $tx ) use ( $reservation, $sent_at, $expires_at ): int {
					$updated = $tx->execute(
						$tx->prepare(
							'UPDATE %i SET state = %s, sent_at = %s, expires_at = %s WHERE id = %d AND state = %s AND costed = 0 AND @aiw_tx_guard = %s',
							$tx->requests_table(),
							self::STATE_SENT,
							$sent_at,
							$expires_at,
							$reservation->attempt_id,
							self::STATE_RESERVED,
							$tx->guard()
						)
					);

					if ( 1 !== $updated ) {
						$tx->assert_same_connection();
						$this->refuse(
							GatewayErrorCode::Busy,
							'The reservation is no longer active.',
							self::BUSY_RETRY_AFTER_SECONDS
						);
					}

					return $tx->connection_id();
				}
			);
		} catch ( ConnectionLostException | TransactionFailedException ) {
			$this->release_safely( $reservation );
			$this->refuse(
				GatewayErrorCode::Busy,
				'Could not mark non-costed attempt sent.',
				self::BUSY_RETRY_AFTER_SECONDS
			);
		}

		return new ExecutionLease( $reservation, null, $sent_at, $expires_at, $send_by_ts, $conn_id );
	}

	/**
	 * Verifies after COMMIT that our token holds the lock, the connection did not change, and send-by has not passed.
	 *
	 * @param ExecutionLease $lease        Newly acquired lease.
	 * @param string         $verify_guard Session marker set inside the acquisition transaction.
	 * @return string 'ok', 'missing', or 'failed'.
	 */
	private function verify_committed_lease( ExecutionLease $lease, string $verify_guard ): string {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$db->last_error = '';
			$res            = $this->query_prepared(
				$db,
				'SELECT CONNECTION_ID() AS cid, @aiw_lease_conn AS guard, holder_attempt_id, holder_token, held_since FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s',
				$db->prefix . 'aiw_ai_counters',
				self::LOCK_SCOPE_TYPE,
				self::SITE_SCOPE_ID,
				self::LOCK_PERIOD_KEY
			);

			if ( false === $res || ! isset( $db->last_result[0] ) ) {
				return 'missing';
			}

			$row        = $db->last_result[0];
			$cid        = isset( $row->cid ) ? (int) $row->cid : 0;
			$guard      = isset( $row->guard ) && is_string( $row->guard ) ? $row->guard : '';
			$holder_id  = isset( $row->holder_attempt_id ) ? (int) $row->holder_attempt_id : 0;
			$holder_tok = isset( $row->holder_token ) && is_string( $row->holder_token ) ? $row->holder_token : '';

			if ( $cid !== $lease->connection_id || ! hash_equals( $verify_guard, $guard ) ) {
				return 'failed';
			}

			if ( null === $lease->token || $holder_id !== $lease->attempt_id() || ! hash_equals( $lease->token, $holder_tok ) ) {
				return 'failed';
			}

			if ( $this->clock->now() > $lease->send_by_timestamp ) {
				return 'failed';
			}

			return 'ok';
		} finally {
			$db->query( 'SET @aiw_lease_conn = NULL' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Computes cost, cost source, flags and over-reservation lock status for settlement.
	 *
	 * @param Reservation     $reservation Reservation handle.
	 * @param SettlementInput $input       Settlement input.
	 * @return array{0: int|null, 1: CostSource, 2: string[], 3: bool, 4: string|null}
	 */
	private function compute_settlement( Reservation $reservation, SettlementInput $input ): array {
		$flags = $input->flags;

		if ( ! $reservation->costed ) {
			return array( 0, CostSource::Estimated, $flags, false, null );
		}

		if ( SettlementInput::OUTCOME_FAILED === $input->outcome ) {
			if ( ! $input->may_have_been_billed ) {
				return array( 0, CostSource::Estimated, $flags, false, null );
			}

			$flags[] = 'may_have_been_billed';

			if ( null === $reservation->price ) {
				return array( null, CostSource::Unknown, $flags, false, null );
			}

			// Without token counts the reservation is all we know.
			if ( null === $input->usage ) {
				return array( $reservation->reserved_micros, CostSource::Estimated, $flags, false, null );
			}
		}

		try {
			$settled = $this->calculator->actual_cost( $input->usage, $reservation->price, $reservation->reserved_micros );
		} catch ( OverflowException ) {
			$flags[] = self::BLOCK_OVER_RESERVATION;
			return array( null, CostSource::Unknown, $flags, true, self::BLOCK_OVER_RESERVATION );
		}

		if ( null !== $reservation->price && ( null === $input->usage || 0 === $input->usage->inputTokens || 0 === $input->usage->outputTokens ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$flags[] = 'unknown_usage';
		}

		$blocking     = false;
		$block_reason = null;

		// A failed reply is never charged below its reservation; reported usage can only raise it.
		if ( SettlementInput::OUTCOME_FAILED === $input->outcome && $settled->cost_micros <= $reservation->reserved_micros ) {
			return array( $reservation->reserved_micros, CostSource::Estimated, $flags, false, null );
		}

		if ( null !== $settled->cost_micros && $settled->cost_micros > $reservation->reserved_micros ) {
			$blocking     = true;
			$block_reason = self::BLOCK_OVER_RESERVATION;
			$flags[]      = self::BLOCK_OVER_RESERVATION;
		}

		return array( $settled->cost_micros, $settled->cost_source, $flags, $blocking, $block_reason );
	}

	/**
	 * Settles a non-costed (fake adapter) attempt without touching ai_counters or the execution lock.
	 *
	 * @param Reservation     $reservation Reservation handle.
	 * @param SettlementInput $input       Outcome details.
	 * @param int|null        $cost_micros Always 0.
	 * @param CostSource      $cost_source Cost source.
	 * @param string|null     $flags_text  Joined flags.
	 * @param string          $now_utc     UTC timestamp.
	 * @return SettlementResult
	 */
	private function settle_non_costed(
		Reservation $reservation,
		SettlementInput $input,
		?int $cost_micros,
		CostSource $cost_source,
		?string $flags_text,
		string $now_utc,
	): SettlementResult {
		try {
			$applied = $this->transactions->run(
				function ( TransactionContext $tx ) use ( $reservation, $input, $cost_micros, $cost_source, $flags_text, $now_utc ): bool {
					$updated = $this->update_attempt_settled(
						$tx,
						$reservation->attempt_id,
						$input,
						$cost_micros,
						$cost_source,
						$flags_text,
						false,
						null,
						$now_utc
					);

					if ( 1 !== $updated ) {
						$tx->assert_same_connection();
						return false;
					}

					return true;
				}
			);

			return new SettlementResult( $applied, $cost_micros, $cost_source, false, null, false, null );
		} catch ( ConnectionLostException | TransactionFailedException ) {
			return new SettlementResult( false, $cost_micros, $cost_source, false, null, true, __( 'Could not record test attempt settlement.', 'aiw-platform' ) );
		}
	}

	/**
	 * Executes the guarded sent -> settled update on ai_requests.
	 *
	 * @param TransactionContext $tx           Active transaction.
	 * @param int                $attempt_id   Attempt id.
	 * @param SettlementInput    $input        Outcome details.
	 * @param int|null           $cost_micros  Recorded cost, or null.
	 * @param CostSource         $cost_source  Cost source.
	 * @param string|null        $flags_text   Comma-separated flags, or null.
	 * @param bool               $blocking     Whether this attempt blocks real requests.
	 * @param string|null        $block_reason Block reason, or null.
	 * @param string             $now_utc      UTC timestamp.
	 * @return int Affected rows (1 on transition, 0 if no longer sent).
	 */
	private function update_attempt_settled(
		TransactionContext $tx,
		int $attempt_id,
		SettlementInput $input,
		?int $cost_micros,
		CostSource $cost_source,
		?string $flags_text,
		bool $blocking,
		?string $block_reason,
		string $now_utc,
	): int {
		$error_class    = null !== $input->error_class ? $input->error_class->value : null;
		$input_tokens   = null !== $input->usage ? $input->usage->inputTokens : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$output_tokens  = null !== $input->usage ? $input->usage->outputTokens : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$thought_tokens = null !== $input->usage ? $input->usage->thoughtTokens : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $tx->execute(
			$tx->prepare(
				'UPDATE %i SET state = %s, outcome = %s, error_class = CASE WHEN %d = 1 THEN %s ELSE NULL END, flags = CASE WHEN %d = 1 THEN %s ELSE NULL END, cost_micros = CASE WHEN %d = 1 THEN %d ELSE NULL END, cost_source = %s, input_tokens = CASE WHEN %d = 1 THEN %d ELSE NULL END, output_tokens = CASE WHEN %d = 1 THEN %d ELSE NULL END, thought_tokens = CASE WHEN %d = 1 THEN %d ELSE NULL END, latency_ms = CASE WHEN %d = 1 THEN %d ELSE NULL END, reported_model = CASE WHEN %d = 1 THEN %s ELSE NULL END, settled_at = %s, blocking = %d, block_reason = CASE WHEN %d = 1 THEN %s ELSE NULL END WHERE id = %d AND state = %s AND @aiw_tx_guard = %s',
				$tx->requests_table(),
				self::STATE_SETTLED,
				$input->outcome,
				null !== $error_class ? 1 : 0,
				$error_class ?? '',
				null !== $flags_text ? 1 : 0,
				$flags_text ?? '',
				null !== $cost_micros ? 1 : 0,
				$cost_micros ?? 0,
				$cost_source->value,
				null !== $input_tokens ? 1 : 0,
				$input_tokens ?? 0,
				null !== $output_tokens ? 1 : 0,
				$output_tokens ?? 0,
				null !== $thought_tokens ? 1 : 0,
				$thought_tokens ?? 0,
				null !== $input->latency_ms ? 1 : 0,
				$input->latency_ms ?? 0,
				null !== $input->reported_model ? 1 : 0,
				$input->reported_model ?? '',
				$now_utc,
				$blocking ? 1 : 0,
				null !== $block_reason ? 1 : 0,
				$block_reason ?? '',
				$attempt_id,
				self::STATE_SENT,
				$tx->guard()
			)
		);
	}

	/**
	 * Locks one counter row FOR UPDATE and returns it.
	 *
	 * @param TransactionContext $tx         Active transaction.
	 * @param string             $scope_type site, user or rate.
	 * @param int                $scope_id   0 for site, user id otherwise.
	 * @param string             $period_key Period key.
	 * @return stdClass
	 * @throws TransactionFailedException When the expected counter row is missing.
	 */
	private function lock_counter_row( TransactionContext $tx, string $scope_type, int $scope_id, string $period_key ): stdClass {
		$rows = $tx->select_rows(
			$tx->prepare(
				'SELECT spent_micros, reserved_micros, request_count FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s FOR UPDATE',
				$tx->counters_table(),
				$scope_type,
				$scope_id,
				$period_key
			)
		);

		if ( ! isset( $rows[0] ) ) {
			throw new TransactionFailedException( 'Expected ledger counter row does not exist.' );
		}

		return $rows[0];
	}

	/**
	 * Subtracts a released reservation from a locked counter row without unsigned underflow.
	 *
	 * @param TransactionContext $tx         Active transaction.
	 * @param string             $scope_type site or user.
	 * @param int                $scope_id   0 for site, user id otherwise.
	 * @param string             $period_key Period key.
	 * @param int                $amount     Reserved micro-dollars to remove.
	 * @param string             $now_utc    UTC timestamp.
	 * @return void
	 */
	private function subtract_reserved( TransactionContext $tx, string $scope_type, int $scope_id, string $period_key, int $amount, string $now_utc ): void {
		$updated = $tx->execute(
			$tx->prepare(
				'UPDATE %i SET reserved_micros = CASE WHEN reserved_micros >= %d THEN reserved_micros - %d ELSE 0 END, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
				$tx->counters_table(),
				$amount,
				$amount,
				$now_utc,
				$scope_type,
				$scope_id,
				$period_key,
				$tx->guard()
			)
		);

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
		}
	}

	/**
	 * Removes reserved_micros and adds full spent_delta (without a limit check) on a locked counter row.
	 *
	 * @param TransactionContext $tx              Active transaction.
	 * @param string             $scope_type      site or user.
	 * @param int                $scope_id        0 for site, user id otherwise.
	 * @param string             $period_key      Period key.
	 * @param int                $reserved_micros Original reservation to clear.
	 * @param int                $spent_delta     Full actual/estimated cost to add.
	 * @param string             $now_utc         UTC timestamp.
	 * @return void
	 * @throws TransactionFailedException When an expected non-zero update did not change the row.
	 */
	private function apply_settlement_to_counter(
		TransactionContext $tx,
		string $scope_type,
		int $scope_id,
		string $period_key,
		int $reserved_micros,
		int $spent_delta,
		string $now_utc,
	): void {
		if ( 0 === $reserved_micros && 0 === $spent_delta ) {
			return;
		}

		$updated = $tx->execute(
			$tx->prepare(
				'UPDATE %i SET reserved_micros = CASE WHEN reserved_micros >= %d THEN reserved_micros - %d ELSE 0 END, spent_micros = spent_micros + %d, updated_at = %s WHERE scope_type = %s AND scope_id = %d AND period_key = %s AND @aiw_tx_guard = %s',
				$tx->counters_table(),
				$reserved_micros,
				$reserved_micros,
				$spent_delta,
				$now_utc,
				$scope_type,
				$scope_id,
				$period_key,
				$tx->guard()
			)
		);

		if ( 1 !== $updated ) {
			$tx->assert_same_connection();
			throw new TransactionFailedException( 'Could not update ledger counter during settlement.' );
		}
	}

	/**
	 * One small standalone statement attempting to mark blocking = 1 when settlement failed after retries.
	 *
	 * @param int $attempt_id Attempt id.
	 * @return bool True if the row was marked blocking.
	 */
	private function try_mark_blocking_fallback( int $attempt_id ): bool {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$res = $this->query_prepared(
				$db,
				'UPDATE %i SET blocking = 1, block_reason = %s WHERE id = %d AND state = %s',
				$db->prefix . 'aiw_ai_requests',
				self::BLOCK_UNRECORDED_OUTCOME,
				$attempt_id,
				self::STATE_SENT
			);

			return 1 === $res;
		} catch ( Throwable ) {
			return false;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Checks whether spent + reserved + amount <= limit without signed integer overflow.
	 *
	 * @param int $spent    Current spent_micros.
	 * @param int $reserved Current reserved_micros.
	 * @param int $amount   Requested reservation.
	 * @param int $limit    Budget limit.
	 * @return bool
	 */
	private function fits_limit( int $spent, int $reserved, int $amount, int $limit ): bool {
		if ( $spent < 0 || $reserved < 0 || $amount < 0 || $limit < 0 ) {
			return false;
		}

		if ( $spent > $limit ) {
			return false;
		}

		$remaining = $limit - $spent;

		if ( $reserved > $remaining ) {
			return false;
		}

		return $amount <= ( $remaining - $reserved );
	}

	/**
	 * Checks whether the lock row belongs to the given attempt id and random holder token.
	 *
	 * @param stdClass $lock_row   Row from ai_counters.
	 * @param int      $attempt_id Expected attempt id.
	 * @param string   $token      Expected holder token.
	 * @return bool
	 */
	private function lock_matches( stdClass $lock_row, int $attempt_id, string $token ): bool {
		$holder_id  = isset( $lock_row->holder_attempt_id ) ? (int) $lock_row->holder_attempt_id : 0;
		$holder_tok = isset( $lock_row->holder_token ) && is_string( $lock_row->holder_token ) ? $lock_row->holder_token : '';

		return $holder_id === $attempt_id && '' !== $holder_tok && hash_equals( $holder_tok, $token );
	}

	/**
	 * Best-effort release of an unsent reservation during error cleanup.
	 *
	 * @param Reservation $reservation Reservation handle.
	 * @return void
	 */
	private function release_safely( Reservation $reservation ): void {
		try {
			$this->release( $reservation );
		} catch ( Throwable $error ) {
			$this->log_warning(
				'Failed to release unsent reservation after lock refusal.',
				array(
					'attempt_id' => $reservation->attempt_id,
					'error'      => $error->getMessage(),
				)
			);
		}
	}

	/**
	 * Best-effort release of an unverified lease before any provider call was made.
	 *
	 * @param ExecutionLease $lease Unverified lease.
	 * @return void
	 */
	private function release_unsent_lease_safely( ExecutionLease $lease ): void {
		try {
			$this->release_unsent_lease( $lease );
		} catch ( Throwable $error ) {
			$this->log_warning(
				'Failed to release unverified execution lease; lock remains held.',
				array(
					'attempt_id' => $lease->attempt_id(),
					'error'      => $error->getMessage(),
				)
			);
		}
	}

	/**
	 * Fires aiw_budget_exceeded after settlement if site spend has passed the configured limit.
	 *
	 * @param Reservation $reservation Settled reservation.
	 * @return void
	 */
	private function maybe_fire_budget_exceeded_after_settlement( Reservation $reservation ): void {
		$config = $this->config_store->read();

		if ( ! $config->has_site_budget() || null === $config->site_monthly_micros ) {
			return;
		}

		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$res = $this->query_prepared(
				$db,
				'SELECT spent_micros FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s LIMIT 1',
				$db->prefix . 'aiw_ai_counters',
				self::SCOPE_SITE,
				self::SITE_SCOPE_ID,
				$reservation->site_period
			);

			if ( false !== $res && isset( $db->last_result[0]->spent_micros ) && (int) $db->last_result[0]->spent_micros > $config->site_monthly_micros ) {
				$this->fire_action(
					'aiw_budget_exceeded',
					array(
						'scope'        => self::SCOPE_SITE,
						'period'       => $reservation->site_period,
						'limit_micros' => $config->site_monthly_micros,
						'spent_micros' => (int) $db->last_result[0]->spent_micros,
					)
				);
			}
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Throws a Duplicate GatewayError naming the first request's uuid and state.
	 *
	 * @param AttemptRecord $existing Existing attempt row.
	 * @return never
	 */
	private function refuse_duplicate( AttemptRecord $existing ): never {
		$this->refuse(
			GatewayErrorCode::Duplicate,
			sprintf( 'Duplicate request %s (state: %s).', $existing->request_uuid, $existing->state )
		);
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
	 * Encodes the price snapshot for ai_requests.price_snapshot.
	 *
	 * @param Price|null $price Price or null.
	 * @return string|null
	 * @throws InvalidArgumentException When JSON encoding fails.
	 */
	private function encode_price_snapshot( ?Price $price ): ?string {
		if ( null === $price ) {
			return null;
		}

		$json = wp_json_encode(
			array(
				'input_micros_per_million'  => $price->inputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'output_micros_per_million' => $price->outputMicrosPerMillion, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'as_of'                     => $price->asOf, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'currency'                  => $price->currency,
			)
		);

		if ( false === $json ) {
			throw new InvalidArgumentException( 'Could not encode price snapshot.' );
		}

		return $json;
	}

	/**
	 * Encodes the context manifest for ai_requests.context_manifest.
	 *
	 * @param array<string, mixed> $context Context array.
	 * @return string|null
	 * @throws InvalidArgumentException When JSON encoding fails.
	 */
	private function encode_context_manifest( array $context ): ?string {
		if ( array() === $context ) {
			return null;
		}

		$json = wp_json_encode( $context );

		if ( false === $json ) {
			throw new InvalidArgumentException( 'Could not encode request context manifest.' );
		}

		return $json;
	}

	/**
	 * Formats unique non-empty flags to fit varchar(191).
	 *
	 * @param string[] $flags Raw flag names.
	 * @return string|null
	 */
	private function format_flags( array $flags ): ?string {
		$clean = array();

		foreach ( $flags as $flag ) {
			$flag = trim( $flag );

			if ( '' !== $flag && ! in_array( $flag, $clean, true ) ) {
				$clean[] = $flag;
			}
		}

		if ( array() === $clean ) {
			return null;
		}

		$joined = implode( ',', $clean );

		if ( strlen( $joined ) > 191 ) {
			$joined = substr( $joined, 0, 191 );
		}

		return $joined;
	}

	/**
	 * Whether a MySQL/MariaDB error indicates a unique key violation (errno 1062).
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private function is_duplicate_key_error( string $message ): bool {
		return 1 === preg_match( '/Duplicate entry/i', $message );
	}

	/**
	 * Fires a WordPress action after COMMIT, isolating listener failures from ledger state.
	 *
	 * @param string               $hook    Action name.
	 * @param array<string, mixed> $payload Safe event metadata.
	 * @phpstan-param non-empty-string $hook
	 * @return void
	 */
	private function fire_action( string $hook, array $payload ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers only pass literal aiw_budget_* hooks.
			do_action( $hook, $payload );
		} catch ( Throwable $error ) {
			$this->log_warning(
				'An event listener failed after ledger commit.',
				array(
					'hook'  => $hook,
					'error' => $error->getMessage(),
				)
			);
		}
	}

	/**
	 * Logs a warning if a logger was supplied.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @return void
	 */
	private function log_warning( string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->log( 'warning', 'budget', $message, $context );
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
