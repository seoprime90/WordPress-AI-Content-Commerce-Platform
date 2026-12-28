<?php
/**
 * Active transaction context carrying the silent-reconnect guard.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use stdClass;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Provides guarded database operations bound to a single active InnoDB transaction and connection.
 */
final class TransactionContext {

	/**
	 * Creates the context.
	 *
	 * @param wpdb   $wpdb          WordPress database connection.
	 * @param string $guard         Per-transaction random session guard (@aiw_tx_guard).
	 * @param int    $connection_id MySQL/MariaDB CONNECTION_ID() observed after START TRANSACTION.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly string $guard,
		private readonly int $connection_id,
	) {
	}

	/**
	 * Random guard stored in @aiw_tx_guard on the transaction's connection.
	 *
	 * @return string
	 */
	public function guard(): string {
		return $this->guard;
	}

	/**
	 * Connection id recorded after START TRANSACTION.
	 *
	 * @return int
	 */
	public function connection_id(): int {
		return $this->connection_id;
	}

	/**
	 * Full prefixed ai_requests table name.
	 *
	 * @return string
	 */
	public function requests_table(): string {
		return $this->wpdb->prefix . 'aiw_ai_requests';
	}

	/**
	 * Full prefixed ai_counters table name.
	 *
	 * @return string
	 */
	public function counters_table(): string {
		return $this->wpdb->prefix . 'aiw_ai_counters';
	}

	/**
	 * Prepares a SQL statement using wpdb::prepare().
	 *
	 * @param string $query   SQL template with wpdb placeholders.
	 * @param mixed  ...$args Placeholder arguments.
	 * @phpstan-param literal-string $query
	 * @return string
	 * @throws TransactionFailedException When wpdb::prepare() returns empty or null.
	 */
	public function prepare( string $query, mixed ...$args ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Wrapper forwarding a SQL template and arguments to wpdb::prepare().
		$prepared = $this->wpdb->prepare( $query, ...$args );

		if ( ! is_string( $prepared ) || '' === $prepared ) {
			throw new TransactionFailedException( 'Failed to prepare ledger SQL statement.' );
		}

		return $prepared;
	}

	/**
	 * Runs a prepared SELECT and returns rows, throwing on SQL error instead of returning an empty list.
	 *
	 * @param string $prepared_sql Prepared SQL query.
	 * @return array<int, stdClass>
	 */
	public function select_rows( string $prepared_sql ): array {
		$this->wpdb->last_error = '';
		$result                 = $this->wpdb->query( $prepared_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Caller supplies wpdb::prepare() output.

		if ( false === $result ) {
			$this->throw_for_last_error( 'Ledger read failed.' );
		}

		return array_values( $this->wpdb->last_result ?? array() );
	}

	/**
	 * Runs a prepared mutating statement and returns the affected row count.
	 *
	 * @param string $prepared_sql Prepared SQL statement.
	 * @return int Affected rows.
	 */
	public function execute( string $prepared_sql ): int {
		$this->wpdb->last_error = '';
		$result                 = $this->wpdb->query( $prepared_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Caller supplies wpdb::prepare() output.

		if ( false === $result ) {
			$this->throw_for_last_error( 'Ledger write failed.' );
		}

		return (int) $result;
	}

	/**
	 * Last auto-increment id inserted on this connection.
	 *
	 * @return int
	 */
	public function insert_id(): int {
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Last wpdb error string.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return (string) $this->wpdb->last_error;
	}

	/**
	 * Verifies that wpdb is still on the original connection and still holds @aiw_tx_guard.
	 *
	 * @return void
	 * @throws ConnectionLostException When the connection was lost or silently replaced.
	 */
	public function assert_same_connection(): void {
		$this->wpdb->last_error = '';
		$result                 = $this->wpdb->query( 'SELECT CONNECTION_ID() AS cid, @aiw_tx_guard AS guard' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( false === $result || ! isset( $this->wpdb->last_result[0] ) ) {
			throw new ConnectionLostException( 'Could not verify the database connection.' );
		}

		$row   = $this->wpdb->last_result[0];
		$cid   = isset( $row->cid ) ? (int) $row->cid : 0;
		$guard = isset( $row->guard ) && is_string( $row->guard ) ? $row->guard : '';

		if ( $cid !== $this->connection_id || ! hash_equals( $this->guard, $guard ) ) {
			throw new ConnectionLostException( 'The database connection changed during the transaction.' );
		}
	}

	/**
	 * Throws ConnectionLostException for dropped connections or TransactionFailedException otherwise.
	 *
	 * @param string $fallback Default message.
	 * @return never
	 * @throws ConnectionLostException    When the error indicates a lost connection.
	 * @throws TransactionFailedException For all other SQL errors.
	 */
	private function throw_for_last_error( string $fallback ): never {
		$error = (string) $this->wpdb->last_error;

		if ( self::is_connection_error( $error ) ) {
			throw new ConnectionLostException( 'Database connection was lost.' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal database failure message, never printed directly.
		throw new TransactionFailedException( '' !== $error ? $error : $fallback );
	}

	/**
	 * Whether a MySQL/MariaDB error string indicates a dropped connection.
	 *
	 * @param string $error Database error text.
	 * @return bool
	 */
	public static function is_connection_error( string $error ): bool {
		if ( '' === $error ) {
			return false;
		}

		return 1 === preg_match( '/server has gone away|lost connection|broken pipe|connection was killed/i', $error );
	}
}
