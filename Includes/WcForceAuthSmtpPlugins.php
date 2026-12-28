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
			// Most installed SMTP plugins (wordpress.org directory, Dec 2026).
			'wp-mail-smtp'                          => 'WP Mail SMTP',
			'wp-mail-smtp-pro'                      => 'WP Mail SMTP',
			'fluent-smtp'                           => 'Fluent SMTP',
			'easy-wp-smtp'                          => 'Easy WP SMTP',
			'gosmtp'                                => 'GoSMTP',
			'post-smtp'                             => 'Post SMTP',
			'wp-smtp'                               => 'WP SMTP',
			'smtp2go'                               => 'SMTP2GO',
			'smtp-mailer'                           => 'SMTP Mailer',
			'site-mailer'                           => 'Site Mailer',
			'suremails'                             => 'SureMail',
			'yaysmtp'                               => 'YaySMTP',
			'smtp-amazon-ses'                       => 'SMTP for Amazon SES',
			'smtp-sendgrid'                         => 'SMTP for SendGrid',
			'smtp-sendinblue'                       => 'Brevo SMTP',
			'wp-mail-smtp-mailer'                   => 'WP SMTP Mailer (SMTP7)',
			'wp-ses'                                => 'WP Offload SES',
			'wp-offload-ses'                        => 'WP Offload SES',
			'amazon-ses-and-sns'                    => 'Amazon SES',
			'gmail-smtp'                            => 'Gmail SMTP',
			'zoho-mail'                             => 'Zoho Mail',
			'sendwp'                                => 'SendWP',
			'welcome-email-editor'                  => 'Swift SMTP',
			'wpo365-msgraphmailer'                  => 'WPO365 | Microsoft 365 Graph Mailer',
			'send-emails-with-resend'               => 'Send Emails with Resend',
			'send-emails-with-mandrill'             => 'Send Emails with Mandrill',
			'mailersend-official-smtp-integration'  => 'MailerSend',
			'bit-smtp'                              => 'Bit SMTP',
			'smart-smtp'                            => 'SmartSMTP',
			'simple-smtp'                           => 'Simple SMTP',
			'pro-mail-smtp'                         => 'Pro Mail SMTP',
			'custom-smtp'                           => 'Custom SMTP',
			'sar-friendly-smtp'                     => 'SAR Friendly SMTP',
			'pinnys-simple-smtp'                    => 'Pinny\'s Simple SMTP',
			'simple-smtp-by-maileroo'               => 'Simple SMTP by Maileroo',
			'icegram-mailer'                        => 'Icegram Mailer',
			'mailhawk'                              => 'MailHawk',
			'bws-smtp'                              => 'SMTP by BestWebSoft',
			'meow-mailer'                           => 'Meow Mailer',
			'mail-baby-smtp'                        => 'Mail Baby SMTP',
			'vulomail'                              => 'VuloMail',
			'smtp-connector'                        => 'SMTP Connector',
			'smtpcom'                               => 'SMTP.com',
			// Provider-specific / legacy folders.
			'wp-mail-bank'                          => 'WP Mail Bank',
			'sendinblue'                            => 'Brevo',
			'mailgun'                               => 'Mailgun',
			'elastic-email-sender'                  => 'Elastic Email Sender',
			'sparkpost-wordpress-plugin'            => 'SparkPost',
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

			// Installed AND active: an entry left in the option without the
			// plugin files on disk is not a plugin that can deliver anything.
			if ( ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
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
