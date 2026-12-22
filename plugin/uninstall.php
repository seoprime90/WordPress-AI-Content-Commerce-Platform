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
	delete_option( 'aiw_disabled_modules' );
	delete_option( 'aiw_remove_data_on_uninstall' );
}
