<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects whether the site already has an authenticated SMTP configured.
 *
 * Instead of matching active plugin folders, the detector asks WordPress
 * itself: it fires `phpmailer_init` on a fresh PHPMailer and checks whether
 * any plugin (or mu-plugin/theme) configured it to send through SMTP — the
 * same check that decides what wp_mail() actually uses. When nothing changes
 * the mailer, WordPress would deliver through PHP mail(), so there is no
 * SMTP configured.
 *
 * This plugin's own mailer is detached during the probe: its credentials
 * belong to this plugin and must not be mistaken for a foreign SMTP.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthMailDetector {

	/**
	 * Whether another delivery path (SMTP) is configured on the site.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$mailer = self::probe();

		return 'smtp' === strtolower( (string) $mailer->Mailer ) && '' !== trim( (string) $mailer->Host );
	}

	/**
	 * Fire `phpmailer_init` on a fresh PHPMailer without this plugin's callback.
	 *
	 * @return \PHPMailer\PHPMailer\PHPMailer
	 */
	private static function probe() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		$mailer   = new \PHPMailer\PHPMailer\PHPMailer( false );
		$self     = WcForceAuthSmtpMailer::instance();
		$callback = array( $self, 'apply' );
		$priority = has_action( 'phpmailer_init', $callback );

		if ( false !== $priority ) {
			remove_action( 'phpmailer_init', $callback, $priority );
		}

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, probed on purpose.
			do_action_ref_array( 'phpmailer_init', array( &$mailer ) );
		} finally {
			if ( false !== $priority ) {
				add_action( 'phpmailer_init', $callback, $priority );
			}
		}

		return $mailer;
	}
}
