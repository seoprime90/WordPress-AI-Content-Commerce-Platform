<?php
/**
 * Plugin Name:       AI Content and Commerce Platform (working name)
 * Description:       AI-powered content and commerce tools for WordPress and WooCommerce.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      8.2
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       aiw-platform
 * Domain Path:       /languages
 *
 * This file and requirements.php must stay parseable by old PHP versions, so that an
 * unsupported site gets a notice instead of a fatal error.
 *
 * @package Aiw
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AIW_VERSION', '0.1.0' );
define( 'AIW_PLUGIN_FILE', __FILE__ );
define( 'AIW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once AIW_PLUGIN_DIR . 'requirements.php';

/**
 * Makes the bundled translations available; WordPress.org does not host them.
 *
 * @return void
 */
function aiw_platform_load_translations() {
	load_plugin_textdomain( 'aiw-platform', false, dirname( plugin_basename( AIW_PLUGIN_FILE ) ) . '/languages' );
}

// Activation includes this file after init, and its refusal message must be translated too.
if ( did_action( 'init' ) ) {
	aiw_platform_load_translations();
} else {
	add_action( 'init', 'aiw_platform_load_translations', 5 );
}

/**
 * Unschedules the platform's jobs and keeps all data. Every boot schedules them again.
 *
 * @return void
 */
function aiw_platform_deactivate() {
	// shortcut: the current site only, like uninstall; revisit with multisite support.
	foreach ( array( 'aiw_run_job', 'aiw_run_recurring', 'aiw_job_sweep' ) as $hook ) {
		wp_unschedule_hook( $hook );

		// The functions load before Action Scheduler can use them.
		if ( class_exists( 'ActionScheduler', false ) && ActionScheduler::is_initialized() ) {
			as_unschedule_all_actions( $hook );
		}
	}
}

register_activation_hook( __FILE__, 'aiw_platform_activate' );
register_deactivation_hook( __FILE__, 'aiw_platform_deactivate' );

aiw_platform_run();
