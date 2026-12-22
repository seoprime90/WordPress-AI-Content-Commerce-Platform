<?php
/**
 * Gives default roles their capabilities, once.
 *
 * @package Aiw
 */

namespace Aiw\Core\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Each role and capability pair is granted once. A grant the site owner removes afterwards is not
 * put back.
 *
 * The record and the roles live in two options that cannot be written together, so a pair is first
 * recorded as pending, then added to the role, then confirmed once the stored role holds it. A run
 * that stops part way leaves the pair pending and a later run finishes it.
 *
 * One case cannot be told apart: the role was saved, the confirmation was not, and the capability
 * was removed before any later run loaded the plugin. That pair is granted once more.
 */
final class CapabilityGrants {

	/**
	 * Option recording the pairs: capability mapped to role slug mapped to state.
	 */
	public const OPTION = 'aiw_capability_grants';

	/**
	 * Intended, not yet seen on the stored role.
	 */
	public const PENDING = 'pending';

	/**
	 * Seen on the stored role. Never granted again.
	 */
	public const GRANTED = 'granted';

	/**
	 * Grants or finishes what is outstanding. With nothing outstanding it writes nothing. A role
	 * that does not exist yet is left for later.
	 *
	 * @param array<string, string[]> $matrix Capability mapped to default roles.
	 * @return void
	 */
	public function apply( array $matrix ): void {
		$record = get_option( self::OPTION, array() );

		// Without a readable record we cannot tell what the owner removed, so grant nothing.
		if ( ! is_array( $record ) ) {
			return;
		}

		$outstanding = array();
		$unrecorded  = false;

		foreach ( $matrix as $capability => $roles ) {
			$entry = $record[ $capability ] ?? array();

			if ( ! is_array( $entry ) ) {
				continue;
			}

			foreach ( $roles as $slug ) {
				if ( self::PENDING !== ( $entry[ $slug ] ?? self::PENDING ) || null === get_role( $slug ) ) {
					continue;
				}

				if ( ! isset( $entry[ $slug ] ) ) {
					$entry[ $slug ]        = self::PENDING;
					$record[ $capability ] = $entry;
					$unrecorded            = true;
				}

				$outstanding[] = array( $slug, $capability );
			}
		}

		// Nothing is added to a role unless the intention is on record.
		if ( array() === $outstanding || ( $unrecorded && ! update_option( self::OPTION, $record, true ) ) ) {
			return;
		}

		foreach ( $outstanding as list( $slug, $capability ) ) {
			// A role that already says yes or no to this capability keeps its answer.
			if ( ! $this->is_stored( $slug, $capability ) ) {
				get_role( $slug )?->add_cap( $capability );
			}
		}

		$confirmed = false;

		foreach ( $outstanding as list( $slug, $capability ) ) {
			if ( $this->is_stored( $slug, $capability ) ) {
				$record[ $capability ][ $slug ] = self::GRANTED;
				$confirmed                      = true;
			}
		}

		if ( $confirmed ) {
			update_option( self::OPTION, $record, true );
		}
	}

	/**
	 * Whether the saved role has an answer for the capability. The role object in memory is not
	 * enough: it changes even when saving fails.
	 *
	 * @param string $slug       Role slug.
	 * @param string $capability Capability.
	 * @return bool
	 */
	private function is_stored( string $slug, string $capability ): bool {
		$roles = wp_roles();

		// Roles defined in code are never saved; memory is all there is.
		$stored = $roles->use_db ? get_option( $roles->role_key ) : $roles->roles;

		return isset( $stored[ $slug ]['capabilities'][ $capability ] );
	}
}
