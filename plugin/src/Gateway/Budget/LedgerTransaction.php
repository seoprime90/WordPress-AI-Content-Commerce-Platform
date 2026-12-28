<?php
/**
 * InnoDB transaction runner with silent-reconnect detection and deadlock retries.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\GatewayError;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Executes ledger transactions at REPEATABLE READ while guarding against WordPress silent reconnects.
 *
 * Before START TRANSACTION, a random token is bound to @aiw_tx_guard. Every mutating statement inside
 * the transaction checks @aiw_tx_guard so a replayed statement on a fresh connection affects zero rows.
 * Both CONNECTION_ID() and @aiw_tx_guard are verified after START TRANSACTION, before COMMIT, and
 * immediately after COMMIT.
 */
final class LedgerTransaction {

	/**
	 * Default maximum retries on deadlock (1213) or lock wait timeout (1205).
	 */
	public const DEFAULT_MAX_RETRIES = 3;

	/**
	 * Prevents nested ledger transactions on the same connection.
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Creates the runner.
	 *
	 * @param wpdb|null $wpdb Database connection; defaults to global $wpdb.
	 */
	public function __construct( private readonly ?wpdb $wpdb = null ) {
	}

	/**
	 * Runs a callback inside a guarded REPEATABLE READ transaction.
	 *
	 * @template T
	 * @param Closure $callback    Transaction body.
	 * @param int     $max_retries Retries on deadlock or lock timeout.
	 * @phpstan-param Closure(TransactionContext): T $callback
	 * @return T
	 * @throws GatewayError               When $callback refuses the operation.
	 * @throws InvalidArgumentException   When $callback rejects arguments.
	 * @throws LogicException             When called recursively inside another ledger transaction.
	 * @throws ConnectionLostException    When the connection dropped or was replaced.
	 * @throws TransactionFailedException When SQL statements or COMMIT failed.
	 */
	public function run( Closure $callback, int $max_retries = self::DEFAULT_MAX_RETRIES ): mixed {
		if ( $this->active ) {
			throw new LogicException( 'Nested ledger transactions are not allowed.' );
		}

		$attempts = max( 1, $max_retries + 1 );

		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			try {
				return $this->run_once( $callback );
			} catch ( GatewayError | InvalidArgumentException | LogicException | ConnectionLostException $error ) {
				throw $error;
			} catch ( TransactionFailedException $error ) {
				if ( $attempt >= $attempts || ! $this->is_retryable_lock_error( $error->getMessage() ) ) {
					throw $error;
				}

				usleep( random_int( 10000, 40000 ) );
			}
		}

		throw new TransactionFailedException( 'Ledger transaction exhausted retries.' );
	}

	/**
	 * Executes one transaction attempt without retry.
	 *
	 * @template T
	 * @param Closure $callback Transaction body.
	 * @phpstan-param Closure(TransactionContext): T $callback
	 * @return T
	 * @throws Throwable When the transaction fails or $callback throws.
	 */
	private function run_once( Closure $callback ): mixed {
		$db             = $this->db();
		$guard          = bin2hex( random_bytes( 16 ) );
		$quiet          = $db->suppress_errors( true );
		$in_transaction = false;
		$this->active   = true;

		try {
			$guard_sql = $db->prepare( 'SET @aiw_tx_guard = %s', $guard );
			$set_guard = is_string( $guard_sql ) ? $db->query( $guard_sql ) : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared on previous line.

			if ( false === $set_guard ) {
				throw $this->connection_or_failure( $db, 'Could not set transaction guard.' );
			}

			$iso = $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( false === $iso ) {
				throw $this->connection_or_failure( $db, 'Could not set transaction isolation level.' );
			}

			$started = $db->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( false === $started ) {
				throw $this->connection_or_failure( $db, 'Could not start transaction.' );
			}

			$in_transaction = true;
			$connection_id  = $this->read_verified_connection_id( $db, $guard );
			$context        = new TransactionContext( $db, $guard, $connection_id );

			$result = $callback( $context );

			// Verify connection immediately before COMMIT.
			$context->assert_same_connection();

			$db->last_error = '';
			$committed      = $db->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( false === $committed ) {
				throw $this->connection_or_failure( $db, 'Could not commit transaction.' );
			}

			$in_transaction = false;

			// Verify connection immediately after COMMIT to catch a silent reconnect that replayed COMMIT as a no-op.
			$context->assert_same_connection();

			return $result;
		} catch ( Throwable $error ) {
			if ( $in_transaction ) {
				$db->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}

			throw $error;
		} finally {
			// Clear the session guard so no later query can accidentally see a stale token.
			$db->query( 'SET @aiw_tx_guard = NULL' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$db->suppress_errors( $quiet );
			$this->active = false;
		}
	}

	/**
	 * Reads CONNECTION_ID() and confirms @aiw_tx_guard survived START TRANSACTION on the same connection.
	 *
	 * @param wpdb   $db    Database connection.
	 * @param string $guard Expected session token.
	 * @return int Positive connection id.
	 * @throws ConnectionLostException When the guard is missing or CONNECTION_ID() is invalid.
	 */
	private function read_verified_connection_id( wpdb $db, string $guard ): int {
		$db->last_error = '';
		$res            = $db->query( 'SELECT CONNECTION_ID() AS cid, @aiw_tx_guard AS guard' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( false === $res || ! isset( $db->last_result[0] ) ) {
			throw new ConnectionLostException( 'Could not read connection id after START TRANSACTION.' );
		}

		$row       = $db->last_result[0];
		$cid       = isset( $row->cid ) ? (int) $row->cid : 0;
		$row_guard = isset( $row->guard ) && is_string( $row->guard ) ? $row->guard : '';

		if ( $cid <= 0 || ! hash_equals( $guard, $row_guard ) ) {
			throw new ConnectionLostException( 'The database connection was replaced before the transaction began.' );
		}

		return $cid;
	}

	/**
	 * Maps a wpdb error to ConnectionLostException or TransactionFailedException.
	 *
	 * @param wpdb   $db       Database connection.
	 * @param string $fallback Default error message.
	 * @return ConnectionLostException|TransactionFailedException
	 */
	private function connection_or_failure( wpdb $db, string $fallback ): ConnectionLostException|TransactionFailedException {
		$error = (string) $db->last_error;

		if ( TransactionContext::is_connection_error( $error ) ) {
			return new ConnectionLostException( 'Database connection was lost.' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database failure message, never printed directly.
		return new TransactionFailedException( '' !== $error ? $error : $fallback );
	}

	/**
	 * Whether the error message represents a transient InnoDB deadlock or lock wait timeout.
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private function is_retryable_lock_error( string $message ): bool {
		return 1 === preg_match( '/Deadlock found|Lock wait timeout exceeded/i', $message );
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
