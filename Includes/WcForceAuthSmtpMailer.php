<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated SMTP delivery for the whole site.
 *
 * Once the store chooses authenticated SMTP, the credentials apply to every
 * message WordPress sends (orders, WooCommerce e-mails, password resets, not
 * just this plugin's OTP). The block editor's own code flow can still arm a
 * separate set of credentials around its send, and an OTP send arms the set
 * that belongs to the surface that asked for the code.
 *
 * When another SMTP plugin is active the mailer steps aside: that plugin owns
 * delivery.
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
	 * Which set of credentials the armed send belongs to.
	 *
	 * `store` is this plugin's own OTP screen; the `WcForceAuthBlockSmtp::SCOPE`
	 * value is the login page built with the Gutenberg block. The two never read
	 * each other's options.
	 *
	 * @var string
	 */
	private $scope = 'store';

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
	 *
	 * @param string $scope Which credential set the send belongs to.
	 */
	public function arm( $scope = 'store' ) {
		$this->depth++;
		$this->scope = ( 'block' === $scope ) ? 'block' : 'store';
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
		// An external SMTP already delivers the site's mail: never fight it, unless
		// the store chose Cloud SMTP and its credentials were delivered.
		if ( WcForceAuthMailDetector::is_active() && 'cloud' !== (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'external' ) ) {
			return;
		}

		// Armed sends follow their own scope (the block editor's flow or this
		// plugin's screen); everything else uses the store's SMTP, so the whole
		// site goes through the configured server.
		$config = self::config( $this->is_armed() ? $this->scope : 'store' );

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
	 * @param string $scope `store` for this plugin's own screen, `block` for the
	 *                      login page built with the Gutenberg block.
	 * @return array{delivery:string,host:string,user:string,password:string,port:int}
	 */
	public static function config( $scope = 'store' ) {
		$prefix = ( 'block' === $scope )
			? WcForceAuthBlockSmtp::OPTION_PREFIX
			: WcForceAuthOtp::OPTION_PREFIX;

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
