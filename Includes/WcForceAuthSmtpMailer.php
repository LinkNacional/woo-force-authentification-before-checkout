<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated SMTP delivery, scoped to this plugin's OTP e-mail.
 *
 * The store keeps using the WordPress mailer for everything else. The SMTP
 * settings are only applied to a PHPMailer instance while this mailer is
 * "armed", and the OTP send path arms it around its own wp_mail() call.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthSmtpMailer {

	/**
	 * Shared instance (the one hooked to `phpmailer_init`).
	 *
	 * @var WcForceAuthSmtpMailer|null
	 */
	private static $instance = null;

	/**
	 * How many nested OTP sends are currently in flight.
	 *
	 * @var int
	 */
	private $depth = 0;

	/**
	 * Shared instance.
	 *
	 * @return WcForceAuthSmtpMailer
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hook the mailer into WordPress.
	 */
	public function register() {
		add_action( 'phpmailer_init', array( $this, 'apply' ) );
	}

	/**
	 * Allow the SMTP settings to be applied to the next PHPMailer instance.
	 */
	public function arm() {
		$this->depth++;
	}

	/**
	 * Stop applying the SMTP settings.
	 */
	public function disarm() {
		if ( $this->depth > 0 ) {
			$this->depth--;
		}
	}

	/**
	 * Whether the SMTP settings are currently allowed to be applied.
	 *
	 * @return bool
	 */
	public function is_armed() {
		return $this->depth > 0;
	}

	/**
	 * Apply the saved SMTP settings to a PHPMailer instance.
	 *
	 * Hook: phpmailer_init.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer instance.
	 */
	public function apply( $phpmailer ) {
		if ( ! $this->is_armed() ) {
			return;
		}

		$config = self::config();

		if ( 'smtp' !== $config['delivery'] || '' === $config['host'] ) {
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host    = $config['host'];
		$phpmailer->Port    = $config['port'];
		$phpmailer->Timeout = 15;

		$has_auth = ( '' !== $config['user'] || '' !== $config['password'] );

		$phpmailer->SMTPAuth = $has_auth;
		$phpmailer->Username = $config['user'];
		$phpmailer->Password = $config['password'];

		// 465 is implicit TLS; 587 upgrades with STARTTLS. Anything else is left
		// to PHPMailer's own negotiation.
		if ( 465 === $config['port'] ) {
			$phpmailer->SMTPSecure = 'ssl';
		} elseif ( 587 === $config['port'] ) {
			$phpmailer->SMTPSecure = 'tls';
		}

		$phpmailer->SMTPDebug = 0;
	}

	/**
	 * The current SMTP configuration, normalized.
	 *
	 * @return array{delivery:string,host:string,user:string,password:string,port:int}
	 */
	public static function config() {
		$prefix = WcForceAuthOtp::OPTION_PREFIX;

		$delivery = (string) get_option( $prefix . 'mail_delivery', 'php' );
		$port     = (int) get_option( $prefix . 'smtp_port', '587' );

		return array(
			'delivery' => ( 'smtp' === $delivery ) ? 'smtp' : 'php',
			'host'     => trim( (string) get_option( $prefix . 'smtp_host', '' ) ),
			'user'     => trim( (string) get_option( $prefix . 'smtp_user', '' ) ),
			'password' => (string) get_option( $prefix . 'smtp_password', '' ),
			'port'     => ( $port > 0 && $port <= 65535 ) ? $port : 587,
		);
	}
}
