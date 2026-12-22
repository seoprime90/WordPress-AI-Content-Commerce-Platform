<?php
/**
 * Version requirements and the guard around them.
 *
 * Keep this file parseable by old PHP versions: no namespaces, type declarations or
 * short array syntax beyond what PHP 5.6 accepts.
 *
 * @package Aiw
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the requirements a site does not meet.
 *
 * @param string $php_version Running PHP version.
 * @param string $wp_version  Running WordPress version.
 * @return array<string, string> Unmet requirement ("php" or "wp") mapped to the minimum version.
 */
function aiw_platform_unmet_requirements( $php_version, $wp_version ) {
	$unmet = array();

	if ( version_compare( $php_version, '8.2', '<' ) ) {
		$unmet['php'] = '8.2';
	}

	// Treat "7.0-beta1" or "7.0-alpha-123" as 7.0, as WordPress core does.
	$wp_release = (string) preg_replace( '/-.*$/', '', $wp_version );

	if ( version_compare( $wp_release, '7.0', '<' ) ) {
		$unmet['wp'] = '7.0';
	}

	return $unmet;
}

/**
 * Unmet requirements of the running site.
 *
 * @return array<string, string>
 */
function aiw_platform_site_unmet_requirements() {
	global $wp_version;

	return aiw_platform_unmet_requirements( PHP_VERSION, (string) $wp_version );
}

/**
 * Human-readable explanation of unmet requirements.
 *
 * @param array<string, string> $unmet Result of aiw_platform_unmet_requirements().
 * @return string Plain text.
 */
function aiw_platform_requirements_message( $unmet ) {
	$parts = array();

	if ( isset( $unmet['php'] ) ) {
		/* translators: %s: minimum PHP version. */
		$parts[] = sprintf( __( 'PHP %s or newer', 'aiw-platform' ), $unmet['php'] );
	}

	if ( isset( $unmet['wp'] ) ) {
		/* translators: %s: minimum WordPress version. */
		$parts[] = sprintf( __( 'WordPress %s or newer', 'aiw-platform' ), $unmet['wp'] );
	}

	return sprintf(
		/* translators: %s: list of requirements. */
		__( 'AI Content and Commerce Platform is not running. It requires: %s.', 'aiw-platform' ),
		implode( ', ', $parts )
	);
}

/**
 * Starts the plugin, or explains why it cannot start.
 *
 * @return void
 */
function aiw_platform_run() {
	if ( aiw_platform_site_unmet_requirements() ) {
		add_action( 'admin_notices', 'aiw_platform_requirements_notice' );
		add_action( 'network_admin_notices', 'aiw_platform_requirements_notice' );
		return;
	}

	try {
		// Registers itself on plugins_loaded priority 0, so it cannot be loaded from a later hook.
		require_once AIW_PLUGIN_DIR . 'libraries/action-scheduler/action-scheduler.php';
		require_once AIW_PLUGIN_DIR . 'src/Autoloader.php';
		call_user_func( array( 'Aiw\\Autoloader', 'register' ), AIW_PLUGIN_DIR . 'src/' );
		call_user_func( array( 'Aiw\\Kernel', 'start' ) );
	} catch ( Throwable $error ) {
		// The message is left out on purpose: it could contain sensitive values.
		error_log( sprintf( 'aiw-platform failed to start: %s at %s:%d', get_class( $error ), $error->getFile(), $error->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		add_action( 'admin_notices', 'aiw_platform_start_failure_notice' );
	}
}

/**
 * Refuses activation on an unsupported site.
 *
 * WordPress itself checks the plugin headers first; this covers other activation paths.
 *
 * @return void
 */
function aiw_platform_activate() {
	$unmet = aiw_platform_site_unmet_requirements();

	if ( ! $unmet ) {
		if ( class_exists( 'Aiw\\Kernel' ) ) {
			call_user_func( array( 'Aiw\\Kernel', 'activate' ) );
		}
		return;
	}

	deactivate_plugins( plugin_basename( AIW_PLUGIN_FILE ) );
	wp_die(
		esc_html( aiw_platform_requirements_message( $unmet ) ),
		'',
		array( 'back_link' => true )
	);
}

/**
 * Prints an error notice for users who can manage plugins.
 *
 * @param string $message Plain text.
 * @return void
 */
function aiw_platform_print_notice( $message ) {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
}

/**
 * Notice shown when requirements are not met.
 *
 * @return void
 */
function aiw_platform_requirements_notice() {
	aiw_platform_print_notice( aiw_platform_requirements_message( aiw_platform_site_unmet_requirements() ) );
}

/**
 * Notice shown when the plugin failed while starting.
 *
 * @return void
 */
function aiw_platform_start_failure_notice() {
	aiw_platform_print_notice( __( 'AI Content and Commerce Platform could not start. Details are in the server error log.', 'aiw-platform' ) );
}
