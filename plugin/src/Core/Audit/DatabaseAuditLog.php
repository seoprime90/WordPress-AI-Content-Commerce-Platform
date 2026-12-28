<?php
/**
 * Audit records in the audit_log table (AIW-501).
 *
 * @package Aiw
 */

namespace Aiw\Core\Audit;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Logging\Redactor;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one redacted row per record, and throws when the row was not written as given, so that
 * the caller stops the change it was about to make.
 */
final class DatabaseAuditLog implements AuditLog {

	/**
	 * Creates the log.
	 *
	 * @param Redactor $redactor Applied to the values.
	 */
	public function __construct( private readonly Redactor $redactor ) {
	}

	/**
	 * Writes one record.
	 *
	 * @param int                  $actorId Acting user.
	 * @param string               $action  What happened.
	 * @param ObjectRef            $target  The object.
	 * @param array<string, mixed> $before  Values before.
	 * @param array<string, mixed> $after   Values after.
	 * @return void
	 * @throws RuntimeException When the record could not be written.
	 */
	public function record(
		int $actorId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		string $action,
		ObjectRef $target,
		array $before = array(),
		array $after = array(),
	): void {
		global $wpdb;

		// WordPress turns off strict mode, so the database would cut a long value without an error.
		if ( strlen( $action ) > 64 || strlen( $target->type ) > 40 || strlen( $target->id ) > 191 ) {
			throw new RuntimeException( 'The audit record does not fit.' );
		}

		$row = array(
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'actor_id'    => $actorId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			'action'      => $action,
			'object_type' => $target->type,
			'object_id'   => $target->id,
			'before'      => $this->encode( $before ),
			'after'       => $this->encode( $after ),
		);

		$quiet = $wpdb->suppress_errors( true );
		// Explicit formats: wpdb would otherwise cast object_id to an integer.
		$formats  = array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' );
		$inserted = $wpdb->insert( $wpdb->prefix . 'aiw_audit_log', $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );

		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'The audit record could not be written.' );
		}
	}

	/**
	 * Redacted JSON, or null when there is nothing to keep.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string|null
	 * @throws RuntimeException When the values cannot be encoded.
	 */
	private function encode( array $values ): ?string {
		if ( array() === $values ) {
			return null;
		}

		$json = wp_json_encode( $this->redactor->redact( $values ) );

		if ( false === $json ) {
			throw new RuntimeException( 'The audit values could not be encoded.' );
		}

		return $json;
	}
}
