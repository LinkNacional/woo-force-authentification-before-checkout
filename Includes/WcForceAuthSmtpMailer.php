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
	 * Priority of the delivery hooks: runs after every other SMTP plugin
	 * (SolidWP Mail registers on 9999), so Cloud SMTP is the one that delivers.
	 */
	public const HOOK_PRIORITY = 99999;

	/**
	 * Hook the mailer into WordPress.
	 */
	public function register() {
		add_action( 'phpmailer_init', array( $this, 'apply' ), self::HOOK_PRIORITY );
		add_filter( 'pre_wp_mail', array( $this, 'restore_core_mailer' ), self::HOOK_PRIORITY, 2 );
	}

	/**
	 * Undo a mailer swap when Cloud SMTP is ready to deliver.
	 *
	 * Plugins such as SolidWP Mail replace the global PHPMailer with their own
	 * subclass inside `pre_wp_mail` and only pick the connection inside
	 * `send()`; touching `phpmailer_init` is not enough there, because their
	 * send ignores the host set on the instance. With complete Cloud SMTP
	 * credentials the core mailer is restored, so Cloud delivers instead.
	 *
	 * Hook: pre_wp_mail.
	 *
	 * @param null|bool $pre  Short-circuit value from another plugin.
	 * @param array     $atts wp_mail() arguments.
	 * @return null|bool Untouched short-circuit value.
	 */
	public function restore_core_mailer( $pre, $atts = array() ) {
		if ( null !== $pre || null === self::cloud_config() ) {
			return $pre;
		}

		if ( ! array_key_exists( 'phpmailer', $GLOBALS ) ) {
			return $pre;
		}

		$instance = $GLOBALS['phpmailer'];

		if ( ! $instance instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			return $pre;
		}

		if ( in_array( get_class( $instance ), array( 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ), true ) ) {
			return $pre;
		}

		if ( ! class_exists( 'WP_PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
		}

		$fresh             = new \WP_PHPMailer( true );
		$fresh::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the core mailer on purpose.
		$GLOBALS['phpmailer'] = $fresh;

		return $pre;
	}

	/**
	 * Complete Cloud SMTP credentials, block first then the plugin screen.
	 *
	 * Only a set with every field filled and a sane host is returned: an
	 * incomplete one must never take over from a working external SMTP.
	 *
	 * @return array{delivery:string,host:string,user:string,password:string,port:int}|null
	 */
	private static function cloud_config() {
		foreach ( array( 'block', 'store' ) as $scope ) {
			$prefix = ( 'block' === $scope )
				? WcForceAuthBlockSmtp::OPTION_PREFIX
				: WcForceAuthOtp::OPTION_PREFIX;

			if ( 'cloud' !== (string) get_option( $prefix . 'smtp_source', 'external' ) ) {
				continue;
			}

			$config = self::config( $scope );

			if ( 'smtp' !== $config['delivery'] || '' === $config['host'] || '' === $config['user'] || '' === $config['password'] ) {
				continue;
			}

			if ( ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $config['host'] ) ) {
				continue;
			}

			return $config;
		}

		return null;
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
		// Another delivery path already owns the site's mail: only complete Cloud
		// SMTP credentials take over from it (block first, then the store).
		if ( WcForceAuthMailDetector::is_active() ) {
			$config = self::cloud_config();

			if ( null === $config ) {
				return;
			}
		} else {
			// Armed sends follow their own scope (the block editor's flow or this
			// plugin's screen); everything else uses the store's SMTP, so the whole
			// site goes through the configured server.
			$config = self::config( $this->is_armed() ? $this->scope : 'store' );
		}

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
