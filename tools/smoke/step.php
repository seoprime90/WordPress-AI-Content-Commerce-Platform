<?php
/**
 * One step of the activation smoke test, run in its own PHP process.
 *
 * Usage: php step.php <site dir> <step>. Must parse on PHP 7.4.
 *
 * @package Aiw
 */

list( , $aiw_wp_dir, $aiw_step ) = $argv;

$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';

if ( 'install' === $aiw_step ) {
	define( 'WP_INSTALLING', true );
}

require $aiw_wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

/**
 * Stops the run when a check fails.
 *
 * @param bool   $ok    Result.
 * @param string $label What was checked.
 * @return void
 */
function aiw_smoke_check( $ok, $label ) {
	echo ( $ok ? '  ok    ' : '  FAIL  ' ) . $label . "\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}

/**
 * Admin notices as the given user sees them.
 *
 * @param string $login User login.
 * @return string
 */
function aiw_smoke_notices( $login ) {
	// Other plugins' notices expect a real admin screen.
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	set_current_screen( 'dashboard' );
	wp_set_current_user( get_user_by( 'login', $login )->ID );
	ob_start();
	do_action( 'admin_notices' );
	return ob_get_clean();
}

/**
 * How many of the plugin's tables exist.
 *
 * @return int
 */
function aiw_smoke_tables() {
	global $wpdb;

	$found = 0;

	foreach ( array( 'jobs', 'audit_log', 'diagnostic_log', 'ai_requests', 'ai_counters' ) as $name ) {
		$table  = $wpdb->prefix . 'aiw_' . $name;
		$found += (int) ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	return $found;
}

$aiw_plugin = 'aiw-platform/aiw-platform.php';

switch ( $aiw_step ) {
	case 'install':
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		wp_install( 'Smoke', 'smokeadmin', 'admin@example.test', false, '', wp_generate_password() );
		wp_create_user( 'smokereader', wp_generate_password(), 'reader@example.test' );
		aiw_smoke_check( is_blog_installed(), 'WordPress ' . $GLOBALS['wp_version'] . ' installed on PHP ' . PHP_VERSION );
		break;

	case 'activate-woocommerce':
		$result = activate_plugin( 'woocommerce/woocommerce.php' );
		aiw_smoke_check( null === $result, 'WooCommerce activation succeeds' );
		break;

	case 'activate':
		$result = activate_plugin( $aiw_plugin );
		aiw_smoke_check( null === $result, 'activation succeeds' );
		aiw_smoke_check( get_role( 'administrator' )->has_cap( 'aiw_manage' ), 'activation grants capabilities' );
		aiw_smoke_check( 5 === aiw_smoke_tables(), 'activation creates the tables' );
		break;

	case 'check-active':
		aiw_smoke_check( is_plugin_active( $aiw_plugin ), 'plugin is active' );
		aiw_smoke_check( class_exists( 'Aiw\\Kernel', false ) && call_user_func( array( 'Aiw\\Kernel', 'is_started' ) ), 'kernel started' );
		aiw_smoke_check( null !== call_user_func( array( 'Aiw\\Kernel', 'container' ) ), 'container built' );
		aiw_smoke_check( class_exists( 'ActionScheduler', false ) && ActionScheduler::is_initialized(), 'Action Scheduler ' . ActionScheduler_Versions::instance()->latest_version() . ' ready' );
		aiw_smoke_check( array_key_exists( '4.2.0', ActionScheduler_Versions::instance()->get_versions() ), 'bundled copy registered' );
		aiw_smoke_check( as_enqueue_async_action( 'aiw_smoke_action' ) > 0, 'an action can be queued' );
		aiw_smoke_check( false === strpos( aiw_smoke_notices( 'smokeadmin' ), 'AI Content and Commerce' ), 'no notice' );
		break;

	case 'deactivate':
		deactivate_plugins( $aiw_plugin );
		aiw_smoke_check( ! is_plugin_active( $aiw_plugin ), 'deactivation succeeds' );
		aiw_smoke_check( 5 === aiw_smoke_tables(), 'deactivation keeps the tables' );
		break;

	case 'keep-data':
	case 'remove-data':
		update_option( 'aiw_remove_data_on_uninstall', 'remove-data' === $aiw_step ? 1 : 0 );
		uninstall_plugin( $aiw_plugin );
		$exists = false !== get_option( 'aiw_remove_data_on_uninstall' );
		aiw_smoke_check( 'remove-data' === $aiw_step ? ! $exists : $exists, 'uninstall: ' . $aiw_step );
		$granted = get_role( 'administrator' )->has_cap( 'aiw_manage' );
		aiw_smoke_check( 'remove-data' === $aiw_step ? ! $granted : $granted, 'uninstall: capabilities follow the data choice' );
		aiw_smoke_check( ( 'remove-data' === $aiw_step ? 0 : 5 ) === aiw_smoke_tables(), 'uninstall: tables follow the data choice' );
		break;

	case 'activate-unsupported':
		$result = activate_plugin( $aiw_plugin );
		aiw_smoke_check( is_wp_error( $result ), 'WordPress refuses activation' );
		aiw_smoke_check( ! is_plugin_active( $aiw_plugin ), 'plugin stays inactive' );
		// Simulate a site downgraded while the plugin was active.
		update_option( 'active_plugins', array( $aiw_plugin ) );
		break;

	case 'check-unsupported':
		aiw_smoke_check( is_plugin_active( $aiw_plugin ), 'plugin forced active' );
		aiw_smoke_check( ! class_exists( 'Aiw\\Kernel', false ), 'no plugin code beyond the guard loaded' );
		aiw_smoke_check( false !== strpos( aiw_smoke_notices( 'smokeadmin' ), 'is not running' ), 'administrator sees the reason' );
		aiw_smoke_check( '' === trim( aiw_smoke_notices( 'smokereader' ) ) || false === strpos( aiw_smoke_notices( 'smokereader' ), 'AI Content and Commerce' ), 'other users do not' );
		// The plugin's own activation guard, for paths that skip the header check.
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message ) {
					throw new RuntimeException( wp_strip_all_tags( $message ) );
				};
			}
		);
		try {
			aiw_platform_activate();
			aiw_smoke_check( false, 'activation hook refuses' );
		} catch ( RuntimeException $e ) {
			aiw_smoke_check( false !== strpos( $e->getMessage(), 'requires' ), 'activation hook refuses with a message' );
		}
		break;

	default:
		aiw_smoke_check( false, 'unknown step ' . $aiw_step );
}
