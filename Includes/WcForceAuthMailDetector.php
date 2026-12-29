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
	 * Option that caches the last probe result (never autoloaded).
	 */
	public const CACHE_OPTION = 'wc_force_auth_smtp_probe';

	/**
	 * How long a probe result is trusted: three probes a day, no matter how
	 * many times the screen is opened.
	 */
	public const CACHE_TTL = 8 * HOUR_IN_SECONDS;

	/**
	 * Drop the cached probe result so the next call looks at the site again.
	 */
	public static function flush_cache(): void {
		delete_option( self::CACHE_OPTION );
	}

	/**
	 * Whether another delivery path (SMTP) is configured on the site.
	 *
	 * The probe is the equivalent of a test send, so its answer is cached:
	 * opening the screen many times a day does not probe every time.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$cached = get_option( self::CACHE_OPTION );

		if ( is_array( $cached ) && ! empty( $cached['expires_at'] ) && (int) $cached['expires_at'] > time() ) {
			return ! empty( $cached['active'] );
		}

		$active = self::probe_site();

		update_option(
			self::CACHE_OPTION,
			array(
				'active'     => $active,
				'expires_at' => time() + self::CACHE_TTL,
			),
			false
		);

		return $active;
	}

	/**
	 * Run both probes and decide whether SMTP is configured.
	 *
	 * @return bool
	 */
	private static function probe_site(): bool {
		$mailer = self::probe();

		if ( 'smtp' === strtolower( (string) $mailer->Mailer ) && '' !== trim( (string) $mailer->Host ) ) {
			return true;
		}

		return self::takes_over_delivery();
	}

	/**
	 * Whether a plugin took over mail delivery before PHPMailer is built.
	 *
	 * Plugins such as SolidWP Mail intercept `pre_wp_mail`, swap the global
	 * PHPMailer for their own subclass and only switch it to SMTP inside
	 * `send()` — the `phpmailer_init` probe sees nothing. A swapped mailer (or a
	 * short-circuited `pre_wp_mail` return) proves that WordPress is not falling
	 * back to the native PHP mailer.
	 *
	 * @return bool
	 */
	private static function takes_over_delivery(): bool {
		$had_global = array_key_exists( 'phpmailer', $GLOBALS );
		$previous   = $had_global ? $GLOBALS['phpmailer'] : null;

		$GLOBALS['phpmailer'] = null;

		// The probe must see the site as it is: this plugin's own pre_wp_mail
		// filter would undo the foreign swap it is trying to detect.
		$self     = WcForceAuthSmtpMailer::instance();
		$callback = array( $self, 'restore_core_mailer' );
		$priority = has_filter( 'pre_wp_mail', $callback );

		if ( false !== $priority ) {
			remove_filter( 'pre_wp_mail', $callback, $priority );
		}

		try {
			$atts = array(
				'to'          => array( 'probe@example.com' ),
				'subject'     => 'probe',
				'message'     => 'probe',
				'headers'     => array(),
				'attachments' => array(),
				'embeds'      => array(),
			);

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, probed on purpose.
			$handled = apply_filters( 'pre_wp_mail', null, $atts );

			if ( null !== $handled ) {
				return true;
			}

			$instance = $GLOBALS['phpmailer'];

			if ( ! $instance instanceof \PHPMailer\PHPMailer\PHPMailer ) {
				return false;
			}

			$class = get_class( $instance );

			return ! in_array( $class, array( 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ), true );
		} finally {
			if ( false !== $priority ) {
				add_filter( 'pre_wp_mail', $callback, $priority, 2 );
			}

			if ( $had_global ) {
				$GLOBALS['phpmailer'] = $previous;
			} else {
				unset( $GLOBALS['phpmailer'] );
			}
		}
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
