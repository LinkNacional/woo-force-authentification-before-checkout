<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * The "SMTP Autenticado" tab: delivery choice, the SMTP credentials, and the
 * rule that authenticated SMTP only ever carries this plugin's OTP e-mail.
 */
class SmtpDeliveryTest extends WpTestCase {

	/**
	 * Load WordPress' bundled PHPMailer (wp_mail() loads it lazily, but the CLI
	 * suite inspects instances directly).
	 *
	 * @return string Fully qualified PHPMailer class name.
	 */
	private function phpmailer_class(): string {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		return 'PHPMailer\\PHPMailer\\PHPMailer';
	}

	/**
	 * Call a protected method on a settings page.
	 *
	 * @param WcForceAuthSettings $page Settings page.
	 * @param string              $key  Option key (without prefix).
	 * @param mixed               $in   Raw input.
	 * @return mixed
	 */
	private function sanitize( WcForceAuthSettings $page, string $key, $in ) {
		$ref = new \ReflectionMethod( $page, 'sanitize_option' );
		$ref->setAccessible( true );

		return $ref->invoke( $page, $key, $in );
	}

	public function test_smtp_defaults_keep_php_delivery(): void {
		$defaults = WcForceAuthOtp::defaults();

		$this->assertSame( 'php', $defaults['mail_delivery'], 'delivery defaults to the PHP mailer' );
		$this->assertSame( '587', $defaults['smtp_port'], 'default SMTP port is 587' );
		$this->assertSame( '', $defaults['smtp_host'], 'no host is stored by default' );
		$this->assertSame( '', $defaults['smtp_user'], 'no user is stored by default' );
		$this->assertSame( '', $defaults['smtp_password'], 'no password is stored by default' );
	}

	public function test_mail_delivery_allowlist(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( 'smtp', $this->sanitize( $page, 'mail_delivery', 'smtp' ), 'smtp accepted' );
		$this->assertSame( 'php', $this->sanitize( $page, 'mail_delivery', 'php' ), 'php accepted' );
		$this->assertSame( 'php', $this->sanitize( $page, 'mail_delivery', 'garbage' ), 'unknown falls back to php' );
	}

	public function test_smtp_port_is_clamped_and_falls_back(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '587' ), 'valid port kept' );
		$this->assertSame( '465', $this->sanitize( $page, 'smtp_port', '465' ), 'valid port kept' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '' ), 'empty port falls back to 587' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '0' ), 'zero port falls back to 587' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', 'abc' ), 'non-numeric port falls back to 587' );
	}

	public function test_smtp_host_and_user_are_sanitized(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( 'smtp.linknacional.com.br', $this->sanitize( $page, 'smtp_host', '  smtp.linknacional.com.br  ' ), 'host trimmed' );
		$this->assertSame( '', $this->sanitize( $page, 'smtp_host', '<script>alert(1)</script>' ), 'host stripped of markup' );
		$this->assertSame( 'usuario@seudominio.com', $this->sanitize( $page, 'smtp_user', 'usuario@seudominio.com' ), 'user kept' );
	}

	public function test_smtp_password_keeps_special_characters(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame(
			'p@ss:w/rd!#$%&*()+',
			$this->sanitize( $page, 'smtp_password', 'p@ss:w/rd!#$%&*()+' ),
			'a password is stored verbatim so the SMTP login keeps working'
		);
		$this->assertSame(
			'abc123',
			$this->sanitize( $page, 'smtp_password', "abc\r\n123" ),
			'line breaks are removed'
		);
	}

	public function test_mailer_applies_smtp_only_while_armed(): void {
		$mailer = new WcForceAuthSmtpMailer();

		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
				'smtp_port'     => '587',
			)
		);

		$class = $this->phpmailer_class();

		$idle = new $class( true );
		$mailer->apply( $idle );
		$this->assertSame( 'mail', $idle->Mailer, 'an unarmed mailer leaves the site on the PHP mailer' );

		$mailer->arm();
		$armed = new $class( true );
		$mailer->apply( $armed );
		$mailer->disarm();

		$this->assertSame( 'smtp', $armed->Mailer, 'armed mailer switches to SMTP' );
		$this->assertSame( 'smtp.linknacional.com.br', $armed->Host, 'host applied' );
		$this->assertSame( 587, (int) $armed->Port, 'port applied' );
		$this->assertSame( 'usuario@seudominio.com', $armed->Username, 'user applied' );
		$this->assertSame( 'segredo', $armed->Password, 'password applied' );
		$this->assertTrue( $armed->SMTPAuth, 'authentication on when credentials exist' );
	}

	public function test_mailer_ignores_smtp_when_php_delivery_is_chosen(): void {
		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'php',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
			)
		);

		$mailer = new WcForceAuthSmtpMailer();
		$mailer->arm();

		$class     = $this->phpmailer_class();
		$phpmailer = new $class( true );
		$mailer->apply( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer, 'saved credentials do not hijack the PHP mailer' );
	}

	public function test_settings_fields_expose_the_smtp_tab(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$this->assertTrue( isset( $fields[ $p . 'smtp_host' ] ), 'host field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_user' ] ), 'user field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_password' ] ), 'password field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_port' ] ), 'port field exists' );
		$this->assertSame( $p . 'mail_delivery', $fields[ $p . 'smtp_host' ]['join'], 'host joins the delivery choice' );
		$this->assertSame( 'smtp', $fields[ $p . 'smtp_host' ]['show_when'], 'host shows only for SMTP' );

		$blocks = array();
		foreach ( $fields as $field ) {
			if ( 'title' === $field['type'] && ! empty( $field['block_id'] ) ) {
				$blocks[] = $field['block_id'];
			}
		}

		$this->assertTrue( in_array( 'smtp', $blocks, true ), 'the page gets an SMTP tab' );
	}

	public function test_test_email_endpoint_requires_capability(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		wp_set_current_user( 0 );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_force_auth_test_email' );

		$signal = static function () {
			return static function ( $message ) {
				throw new WpdfExitSignal( (string) $message );
			};
		};

		add_filter( 'wp_die_handler', $signal );
		add_filter( 'wp_die_ajax_handler', $signal );
		add_filter( 'wp_doing_ajax', '__return_true' );

		ob_start();
		try {
			$page->ajax_test_email();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );
		unset( $_REQUEST['_ajax_nonce'] );

		$response = (array) json_decode( (string) $output, true );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot send a test email' );
		$this->assertNotEmpty( $response['data']['message'] ?? '', 'the refusal carries a message' );
	}
}
