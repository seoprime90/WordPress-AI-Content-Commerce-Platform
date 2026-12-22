<?php
/**
 * Gives default roles their capabilities, once.
 *
 * @package Aiw
 */

namespace Aiw\Core\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Each role and capability pair is granted at most once and then recorded, so a grant the site
 * owner removes is never put back.
 */
final class CapabilityGrants {

	/**
	 * Option recording what was granted: capability mapped to role slugs.
	 */
	public const OPTION = 'aiw_capability_grants';

	/**
	 * Grants the pairs not granted before. A role that does not exist yet is left for later.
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

		$new = array();

		foreach ( $matrix as $capability => $roles ) {
			foreach ( $roles as $slug ) {
				$granted = $record[ $capability ] ?? array();

				if ( ! is_array( $granted ) || in_array( $slug, $granted, true ) ) {
					continue;
				}

				$role = get_role( $slug );

				if ( null === $role ) {
					continue;
				}

				$granted[]             = $slug;
				$record[ $capability ] = $granted;
				$new[]                 = array( $role, $capability );
			}
		}

		// Recorded first: a failure here leaves a grant missing rather than one that can come back.
		if ( array() === $new || ! update_option( self::OPTION, $record ) ) {
			return;
		}

		foreach ( $new as list( $role, $capability ) ) {
			// A role that already says yes or no to this capability keeps its answer.
			if ( ! isset( $role->capabilities[ $capability ] ) ) {
				$role->add_cap( $capability );
			}
		}
	}
}
