<?php
/**
 * The one writer of the settings administrators edit.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Rest;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Rest\RestError;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Compare-and-swap for stored settings. A save names the version it was loaded at; a stale one is
 * refused before anything is audited. A database lock keeps check, audit and write together.
 */
final class OptionWriter {

	private const LOCK_SECONDS = 5;

	/**
	 * Creates the writer.
	 *
	 * @param AuditLog $audit Audit log.
	 */
	public function __construct( private readonly AuditLog $audit ) {
	}

	/**
	 * The stored settings and their version, read from the database and not from a cache.
	 *
	 * @param string $option Option name.
	 * @return array{array<string, mixed>, string} Value and version.
	 */
	public function read( string $option ): array {
		foreach ( array( $option, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}

		$stored = get_option( $option, null );

		return array( is_array( $stored ) ? $stored : array(), md5( maybe_serialize( $stored ) ) );
	}

	/**
	 * Replaces settings nobody else changed since they were loaded. The audit record is written
	 * first, so a change is never left without it.
	 *
	 * @param string       $option  Option name.
	 * @param string       $version Version the caller loaded.
	 * @param Closure      $change  Given the stored value, returns the new one.
	 * @param string       $action  Audit action.
	 * @param int          $user    Acting user.
	 * @param Closure|null $persist Stores the new value, when a store of its own must do it.
	 * @return void
	 * @throws RestError When the settings changed, or another save holds the lock.
	 */
	public function replace( string $option, string $version, Closure $change, string $action, int $user, ?Closure $persist = null ): void {
		global $wpdb;

		$lock = 'aiw_' . md5( $wpdb->dbname . $wpdb->prefix . $option );

		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_SECONDS ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
			$this->conflict();
		}

		try {
			list( $before, $current ) = $this->read( $option );

			if ( $current !== $version ) {
				$this->conflict();
			}

			$next = $change( $before );
			$this->audit->record( $user, $action, new ObjectRef( 'option', $option ), $before, $next );

			if ( null === $persist ) {
				update_option( $option, $next, false );
			} else {
				$persist( $next );
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		}
	}

	/**
	 * Refuses a save.
	 *
	 * @return never
	 * @throws RestError Always.
	 */
	private function conflict(): never {
		throw new RestError( 'aiw_conflict', __( 'The settings changed since they were loaded. Load them again and repeat your change.', 'aiw-platform' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
	}
}
