<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpPlugins;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * Another SMTP plugin already delivering the site's mail: the plugin recognises
 * it, leaves delivery to it and shows only a notice instead of the fields.
 *
 * The plugin's own SMTP, when chosen, applies to every message the store sends
 * (not only the OTP e-mail).
 */
class ForeignSmtpTest extends WpTestCase {

	/** @var array<int|string,mixed> */
	private $plugins_backup = array();

	public function setUp(): void {
		parent::setUp();
		$this->plugins_backup = (array) get_option( 'active_plugins', array() );
	}

	public function tearDown(): void {
		update_option( 'active_plugins', $this->plugins_backup );
		parent::tearDown();
	}

	private function activate( string $plugin ): void {
		$active = (array) get_option( 'active_plugins', array() );
		$active[] = $plugin;
		update_option( 'active_plugins', array_values( array_unique( $active ) ) );
	}

	private function phpmailer_class(): string {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		return 'PHPMailer\\PHPMailer\\PHPMailer';
	}

	public function test_detects_a_known_active_smtp_plugin(): void {
		$this->assertSame( array(), WcForceAuthSmtpPlugins::detected(), 'nothing is detected on a clean site' );

		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );
		$this->activate( 'fluent-smtp/fluent-smtp.php' );

		$detected = WcForceAuthSmtpPlugins::detected();
		$names    = implode( ',', array_column( $detected, 'name' ) );

		$this->assertContains( 'WP Mail SMTP', $names, 'WP Mail SMTP is recognized' );
		$this->assertContains( 'Fluent SMTP', $names, 'Fluent SMTP is recognized' );
	}

	public function test_detects_the_wp_smtp_plugin_too(): void {
		$this->activate( 'wp-smtp/wp-smtp.php' );

		$names = implode( ',', array_column( WcForceAuthSmtpPlugins::detected(), 'name' ) );

		$this->assertContains( 'WP SMTP', $names, 'WP SMTP (Solid Mail) is recognized' );
	}

	public function test_detects_the_most_used_smtp_plugins(): void {
		$expected = array(
			'wp-mail-smtp/wp_mail_smtp.php'                    => 'WP Mail SMTP',
			'fluent-smtp/fluent-smtp.php'                      => 'Fluent SMTP',
			'easy-wp-smtp/easy-wp-smtp.php'                    => 'Easy WP SMTP',
			'gosmtp/gosmtp.php'                                => 'GoSMTP',
			'post-smtp/postman-smtp.php'                       => 'Post SMTP',
			'wp-smtp/wp-smtp.php'                              => 'WP SMTP',
			'smtp2go/smtp2go.php'                              => 'SMTP2GO',
			'smtp-mailer/main.php'                             => 'SMTP Mailer',
			'yaysmtp/yaysmtp.php'                              => 'YaySMTP',
			'site-mailer/site-mailer.php'                      => 'Site Mailer',
			'suremails/suremails.php'                          => 'SureMail',
			'wp-mail-smtp-mailer/wp-mail-smtp-mailer.php'      => 'WP SMTP Mailer (SMTP7)',
			'wp-ses/wp-ses.php'                                => 'WP Offload SES',
			'gmail-smtp/gmail-smtp.php'                        => 'Gmail SMTP',
			'zoho-mail/zoho-mail.php'                          => 'Zoho Mail',
			'sendwp/sendwp.php'                                => 'SendWP',
			'welcome-email-editor/welcome-email-editor.php'    => 'Swift SMTP',
			'bit-smtp/bit-smtp.php'                            => 'Bit SMTP',
			'smart-smtp/smart-smtp.php'                        => 'SmartSMTP',
			'simple-smtp/simple-smtp.php'                      => 'Simple SMTP',
			'icegram-mailer/icegram-mailer.php'                => 'Icegram Mailer',
			'mailhawk/mailhawk.php'                            => 'MailHawk',
			'bws-smtp/bws-smtp.php'                            => 'SMTP by BestWebSoft',
			'meow-mailer/meow-mailer.php'                      => 'Meow Mailer',
		);

		foreach ( array_keys( $expected ) as $file ) {
			$this->activate( $file );
		}

		$names = implode( ',', array_column( WcForceAuthSmtpPlugins::detected(), 'name' ) );

		foreach ( array_unique( $expected ) as $name ) {
			$this->assertContains( $name, $names, $name . ' is recognized' );
		}
	}

	public function test_inactive_smtp_plugins_are_not_detected(): void {
		$this->assertSame( array(), WcForceAuthSmtpPlugins::detected(), 'only active plugins count' );
	}

	public function test_the_mailer_yields_to_a_foreign_smtp_plugin(): void {
		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );

		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
			)
		);

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		$mailer->apply( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer, 'the plugin does not fight the SMTP plugin already installed' );
		$this->assertSame( 'localhost', $phpmailer->Host, 'the plugin host is not applied' );
	}

	public function test_the_store_smtp_applies_to_every_message_of_the_site(): void {
		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
				'smtp_port'     => '587',
			)
		);

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		// Not armed: the message is an ordinary WooCommerce/WooCommerce email.
		$mailer->apply( $phpmailer );

		$this->assertSame( 'smtp', $phpmailer->Mailer, 'the configured SMTP carries every message' );
		$this->assertSame( 'smtp.linknacional.com.br', $phpmailer->Host, 'host applied globally' );
		$this->assertSame( 'usuario@seudominio.com', $phpmailer->Username, 'user applied globally' );
		$this->assertSame( 'segredo', $phpmailer->Password, 'password applied globally' );
	}

	public function test_the_admin_replaces_the_fields_with_the_foreign_notice(): void {
		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );

		$p = WcForceAuthOtp::OPTION_PREFIX;
		update_option( $p . 'mail_delivery', 'smtp' );

		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$this->assertContains( WcForceAuthSmtpCopy::external_title(), $html, 'the notice title is printed' );
		$this->assertContains( 'WP Mail SMTP', $html, 'the detected plugin is named' );
		$this->assertNotContains( 'id="wc_force_auth_otp_smtp_host"', $html, 'the host field is gone' );
		$this->assertNotContains( 'wcfa-choice-cards', $html, 'the delivery choice cards are gone too' );
		$this->assertNotContains( 'data-wcfa-smtp-import', $html, 'the import action is gone' );
		$this->assertNotContains( 'wcfa-plans"', $html, 'the plan cards are hidden' );
	}

	public function test_the_block_payload_carries_the_foreign_notice(): void {
		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );

		$payload = WcForceAuthBlockSmtp::payload();
		$foreign = (array) ( $payload['externalSmtp'] ?? array() );

		$this->assertTrue( ! empty( $foreign['active'] ), 'the block learns that a foreign plugin was detected' );
		$this->assertSame( 'WP Mail SMTP', (string) ( $foreign['name'] ?? '' ), 'the block learns the plugin name' );
		$this->assertSame( WcForceAuthSmtpCopy::external_title(), (string) ( $foreign['title'] ?? '' ), 'the block receives the notice title' );
		$this->assertContains( 'WP Mail SMTP', (string) ( $foreign['text'] ?? '' ), 'the block receives a message naming the plugin' );

		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'externalSmtp', $js, 'the dialog reads the detection' );
		$this->assertMatches( '/foreign[\s\S]*wcfa-block-smtp__foreign/', $js, 'the dialog draws the notice instead of the form' );
	}
}
