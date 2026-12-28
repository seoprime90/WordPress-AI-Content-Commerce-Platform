<?php
/**
 * The AI request ledger, its counters and the execution lock row (AIW-403).
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Aiw\Contracts\Database\SchemaBuilder;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Gateway schema version 1. Blueprint section 3, "Ledger", names the tables, columns and indexes.
 * Money is whole micro-units. A null idempotency key never collides with another.
 *
 * The execution lock is the one "lock" row in ai_counters. It is never recreated while a costed
 * attempt is "sent": its outcome is unknown, and a new, free lock would let a second paid call start.
 * The step then fails, so the gateway stays off. The tables exist by that point, so recovery can
 * still resolve the attempt, and a later run seeds the row. Recovery therefore must not require the
 * gateway to be ready.
 */
final class LedgerTables extends TableMigration {

	// "costed" defaults to 1, so a writer that forgets it is treated as having spent money.
	private const TABLES = array(
		'ai_requests' => array(
			'columns' => array(
				'id'               => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
				'request_uuid'     => 'char(36) NOT NULL',
				'attempt_no'       => 'int(10) unsigned NOT NULL',
				'idempotency_key'  => 'varchar(191) NULL',
				'user_id'          => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'module'           => 'varchar(64) NOT NULL',
				'task'             => 'varchar(128) NOT NULL',
				'adapter'          => 'varchar(64) NOT NULL',
				'provider'         => 'varchar(64) NOT NULL',
				'model'            => 'varchar(191) NOT NULL',
				'state'            => 'varchar(20) NOT NULL',
				'outcome'          => 'varchar(20) NULL',
				'error_class'      => 'varchar(40) NULL',
				'flags'            => 'varchar(191) NULL',
				'reserved_micros'  => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'cost_micros'      => 'bigint(20) unsigned NULL',
				'cost_source'      => 'varchar(20) NULL',
				'input_tokens'     => 'bigint(20) unsigned NULL',
				'output_tokens'    => 'bigint(20) unsigned NULL',
				'thought_tokens'   => 'bigint(20) unsigned NULL',
				'price_snapshot'   => 'longtext NULL',
				'site_period'      => 'varchar(20) NOT NULL',
				'user_period'      => 'varchar(20) NOT NULL',
				'context_manifest' => 'longtext NULL',
				'latency_ms'       => 'int(10) unsigned NULL',
				'created_at'       => 'datetime NOT NULL',
				'sent_at'          => 'datetime NULL',
				'settled_at'       => 'datetime NULL',
				'expires_at'       => 'datetime NULL',
				'costed'           => "tinyint(1) unsigned NOT NULL DEFAULT '1'",
				'blocking'         => "tinyint(1) unsigned NOT NULL DEFAULT '0'",
				'block_reason'     => 'varchar(40) NULL',
				'resolved_at'      => 'datetime NULL',
				'resolved_by'      => 'bigint(20) unsigned NULL',
				'resolution'       => 'varchar(20) NULL',
				'resolution_note'  => 'text NULL',
			),
			'indexes' => array(
				'request'       => array( true, array( 'request_uuid', 'attempt_no' ) ),
				'idempotency'   => array( true, array( 'user_id', 'idempotency_key', 'attempt_no' ) ),
				'state_expires' => array( false, array( 'state', 'expires_at' ) ),
				'blocking'      => array( false, array( 'blocking' ) ),
				'user_created'  => array( false, array( 'user_id', 'created_at' ) ),
			),
		),
		// The key is the primary key, so none of its columns can ever be null.
		'ai_counters' => array(
			'columns' => array(
				'scope_type'        => 'varchar(10) NOT NULL',
				'scope_id'          => 'bigint(20) unsigned NOT NULL',
				'period_key'        => 'varchar(20) NOT NULL',
				'spent_micros'      => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'reserved_micros'   => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'request_count'     => "int(10) unsigned NOT NULL DEFAULT '0'",
				'holder_attempt_id' => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'holder_token'      => 'varchar(64) NULL',
				'held_since'        => 'datetime NULL',
				'updated_at'        => 'datetime NOT NULL',
			),
			'primary' => array( 'scope_type', 'scope_id', 'period_key' ),
			'indexes' => array(),
		),
	);

	/**
	 * Component.
	 *
	 * @return string
	 */
	public function component(): string {
		return 'gateway';
	}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Creates the tables, then the lock row if that is safe.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void {
		global $wpdb;

		parent::up( $schema );

		// A failed statement is reported by the exception, not printed into the page.
		$quiet = $wpdb->suppress_errors( true );

		try {
			$this->seed_lock( $schema );
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
	}

	/**
	 * The tables must be as described, and the lock row must have survived the commit.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool
	 */
	public function verify( SchemaBuilder $schema ): bool {
		return parent::verify( $schema ) && $this->has_lock( $schema );
	}

	/**
	 * The tables.
	 *
	 * @return array<string, array{columns: array<string, string>, indexes: array<string, array{bool, string[]}>, primary?: string[]}>
	 */
	protected function tables(): array {
		return self::TABLES;
	}

	/**
	 * Seeds a missing lock row. The check for sent attempts is a locking read that lasts until the
	 * row is committed, so no attempt can become sent in between, whether or not its writer takes
	 * the execution lock first. A failure leaves the row missing, which refuses paid requests, or
	 * leaves a row that was committed under the guard.
	 *
	 * The insert is not seed(): WordPress repeats a statement on a new connection after a lost one,
	 * outside the transaction and its locks. The insert therefore requires a random session variable,
	 * which a new connection does not have; a connection id would not do, as ids start again when the
	 * server restarts. A commit lost the same way is caught by verify(). See ADR-024.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 * @throws SchemaRefused When the check cannot run or a paid attempt has no recorded outcome.
	 * @throws Throwable     Whatever a statement throws, after the transaction is rolled back.
	 */
	private function seed_lock( SchemaBuilder $schema ): void {
		global $wpdb;

		if ( $this->has_lock( $schema ) ) {
			return;
		}

		$token = bin2hex( random_bytes( 16 ) );
		$this->must( $wpdb->query( $wpdb->prepare( 'SET @aiw_lock_guard = %s', $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// The level applies to the next transaction only. Weaker levels do not lock the gap.
		$this->must( $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->must( $wpdb->query( 'START TRANSACTION' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$sent = $wpdb->query( $wpdb->prepare( "SELECT id FROM %i WHERE state = 'sent' AND costed = 1 LIMIT 1 FOR UPDATE", $schema->table( 'ai_requests' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->must( $sent );

			if ( 0 !== $sent ) {
				throw new SchemaRefused( 'The execution lock was not recreated: a paid request has no recorded outcome.' );
			}

			$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (scope_type, scope_id, period_key, updated_at) SELECT 'lock', 0, '', %s FROM DUAL WHERE @aiw_lock_guard = %s", $schema->table( 'ai_counters' ), gmdate( 'Y-m-d H:i:s' ), $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( 1 !== $inserted ) {
				throw new SchemaRefused( 'The execution lock could not be created.' );
			}

			$this->must( $wpdb->query( 'COMMIT' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $error;
		}
	}

	/**
	 * Whether the lock row is committed. The locking read waits for an uncommitted insert, which a
	 * plain read can see at READ UNCOMMITTED. A failed or timed out read says no.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool
	 */
	private function has_lock( SchemaBuilder $schema ): bool {
		global $wpdb;

		$quiet = $wpdb->suppress_errors( true );
		$found = $wpdb->query( $wpdb->prepare( "SELECT 1 FROM %i WHERE scope_type = 'lock' AND scope_id = 0 AND period_key = '' LOCK IN SHARE MODE", $schema->table( 'ai_counters' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );

		return 1 === $found;
	}

	/**
	 * Stops the step when a guard statement failed.
	 *
	 * @param int|bool $result What wpdb returned.
	 * @return void
	 * @throws SchemaRefused When it is false.
	 */
	private function must( $result ): void {
		if ( false === $result ) {
			throw new SchemaRefused( 'The execution lock could not be checked.' );
		}
	}
}
