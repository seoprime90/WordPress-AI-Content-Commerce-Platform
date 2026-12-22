<?php
/**
 * Runs when the plugin is deleted.
 *
 * Data is removed only if the site owner chose that. Keep this file parseable by old PHP.
 *
 * @package Aiw
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( get_option( 'aiw_remove_data_on_uninstall' ) ) {
	$aiw_grants = get_option( 'aiw_capability_grants' );

	if ( is_array( $aiw_grants ) ) {
		foreach ( array_keys( $aiw_grants ) as $aiw_capability ) {
			foreach ( wp_roles()->role_objects as $aiw_role ) {
				$aiw_role->remove_cap( $aiw_capability );
			}
		}
	}

	delete_option( 'aiw_capability_grants' );
	delete_option( 'aiw_disabled_modules' );
	delete_option( 'aiw_remove_data_on_uninstall' );
}
