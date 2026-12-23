<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recognises another SMTP plugin already installed on the site.
 *
 * When one of these plugins is active it owns delivery: this plugin steps
 * aside (never applies its own credentials) and the screens show a notice
 * telling the administrator to finish the configuration there or deactivate
 * that plugin to configure the credentials here instead.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthSmtpPlugins {

	/**
	 * Known SMTP plugins: plugin folder => display name.
	 *
	 * Matched by the folder of the active plugin (not by file name), because a
	 * plugin may rename its main file between versions.
	 *
	 * @return array<string,string>
	 */
	public static function known(): array {
		$known = array(
			'wp-mail-smtp'                 => 'WP Mail SMTP',
			'wp-mail-smtp-pro'             => 'WP Mail SMTP',
			'wp-smtp'                      => 'WP SMTP',
			'fluent-smtp'                  => 'Fluent SMTP',
			'post-smtp'                    => 'Post SMTP',
			'easy-wp-smtp'                 => 'Easy WP SMTP',
			'smtp-mailer'                  => 'SMTP Mailer',
			'wp-mail-bank'                 => 'WP Mail Bank',
			'sendinblue'                   => 'Brevo',
			'mailgun'                      => 'Mailgun',
			'smtp2go'                      => 'SMTP2GO',
			'amazon-ses-and-sns'           => 'Amazon SES',
			'wp-offload-ses'               => 'WP Offload SES',
			'elastic-email-sender'         => 'Elastic Email Sender',
			'sparkpost-wordpress-plugin'   => 'SparkPost',
		);

		/**
		 * Filter the SMTP plugins this plugin recognises.
		 *
		 * @param array<string,string> $known plugin folder => display name.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public filter, prefixed with the plugin slug.
		return (array) apply_filters( 'wc_force_auth_smtp_plugins', $known );
	}

	/**
	 * Active SMTP plugins found on the site.
	 *
	 * @return array<int,array{file:string,name:string}>
	 */
	public static function detected(): array {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active  = array_merge( $active, array_keys( $network ) );
		}

		$known    = self::known();
		$detected = array();

		foreach ( array_unique( $active ) as $file ) {
			if ( ! is_string( $file ) || false === strpos( $file, '/' ) ) {
				continue;
			}

			$folder = substr( $file, 0, strpos( $file, '/' ) );

			if ( ! isset( $known[ $folder ] ) ) {
				continue;
			}

			$detected[] = array(
				'file' => $file,
				'name' => (string) $known[ $folder ],
			);
		}

		return $detected;
	}

	/**
	 * Whether another SMTP plugin is already delivering the site's mail.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return ! empty( self::detected() );
	}

	/**
	 * Name(s) of the detected plugin(s), ready to print.
	 *
	 * @return string
	 */
	public static function detected_names(): string {
		$names = array();

		foreach ( self::detected() as $plugin ) {
			$names[] = $plugin['name'];
		}

		return implode( ', ', array_unique( $names ) );
	}
}
