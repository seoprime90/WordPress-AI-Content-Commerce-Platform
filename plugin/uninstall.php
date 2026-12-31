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

// Only an exact yes: a stored "false" or "no" is truthy.
if ( in_array( get_option( 'aiw_remove_data_on_uninstall' ), array( true, 1, '1' ), true ) ) {
	$aiw_grants = get_option( 'aiw_capability_grants' );

	if ( is_array( $aiw_grants ) ) {
		foreach ( array_keys( $aiw_grants ) as $aiw_capability ) {
			// A damaged record must not take away anyone else's capability.
			if ( ! preg_match( '/^aiw_[a-z0-9_]+$/D', (string) $aiw_capability ) ) {
				continue;
			}

			foreach ( wp_roles()->role_objects as $aiw_role ) {
				$aiw_role->remove_cap( $aiw_capability );
			}
		}
	}

	global $wpdb;

	// One option per module; modules are not loaded here, so find them by name.
	$aiw_settings = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One lookup during uninstall.
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'aiw_' ) . '%' . $wpdb->esc_like( '_settings' )
		)
	);

	foreach ( $aiw_settings as $aiw_option ) {
		delete_option( $aiw_option );
	}

	// The Skill posts and their post meta; the module is not loaded here.
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, 'aiw_skill' ) ) as $aiw_skill ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One lookup during uninstall.
		wp_delete_post( (int) $aiw_skill, true );
	}

	foreach ( array( 'jobs', 'audit_log', 'diagnostic_log', 'ai_requests', 'ai_counters', 'skill_versions' ) as $aiw_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'aiw_' . $aiw_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removal the owner chose.
	}

	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key IN (%s, %s)', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'aiw_ai_disclosure', $wpdb->get_blog_prefix() . 'aiw_ai_disclosures' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removal the owner chose.

	delete_option( 'aiw_ai_policy' );
	delete_option( 'aiw_ai_prices' );
	delete_option( 'aiw_ai_budgets' );
	delete_transient( 'aiw_ai_models' );
	delete_option( 'aiw_capability_grants' );
	delete_option( 'aiw_disabled_modules' );
	delete_option( 'aiw_pending_erasures' );
	delete_option( 'aiw_schema_state' );
	delete_option( 'aiw_remove_data_on_uninstall' );
}
