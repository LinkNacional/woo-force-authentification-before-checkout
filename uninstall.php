<?php

/**
 * Uninstall the plugin: remove every option the plugin created.
 *
 * The plugin has no custom tables. All state lives in wp_options under its own
 * prefixes: settings (wc_force_auth_*), OTP records (wc_force_auth_otp_auth_*),
 * the plan purchase tokens/watches/chosen plan and the per-IP throttle
 * transients (wcfa_otp_ip_*). Nothing outside those prefixes is touched.
 *
 * @package Lkn\WcForceAuth
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete the plugin's option rows, by prefix.
 */
function wc_force_auth_uninstall_options() {
	global $wpdb;

	$prefixes = array(
		'wc_force_auth_',
		'_transient_wcfa_otp_ip_',
		'_transient_timeout_wcfa_otp_ip_',
	);

	foreach ( $prefixes as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}
}

wc_force_auth_uninstall_options();
