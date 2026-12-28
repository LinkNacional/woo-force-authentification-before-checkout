<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * Detection is behavioural: the plugin asks WordPress' PHPMailer hook whether
 * some delivery path (SMTP plugin, mu-plugin, theme) configured SMTP, instead
 * of matching plugin folders.
 *
 * When another delivery path owns SMTP, this plugin steps aside and the screens
 * show the notice instead of the fields.
 */
class ForeignSmtpTest extends WpTestCase {

	/** @var array<int,callable> Foreign callbacks registered by the test. */
	private $foreign_callbacks = array();

	public function tearDown(): void {
		foreach ( $this->foreign_callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback );
		}

		$this->foreign_callbacks = array();
		parent::tearDown();
	}

	/**
	 * Simulates any plugin configuring SMTP through the PHPMailer hook.
	 */
	private function with_foreign_smtp( string $mailer = 'smtp', string $host = 'smtp.foreign.test' ): void {
		$callback = static function ( $phpmailer ) use ( $mailer, $host ) {
			if ( 'smtp' === $mailer ) {
				$phpmailer->isSMTP();
			}

			$phpmailer->Host = $host;
		};

		add_action( 'phpmailer_init', $callback );
		$this->foreign_callbacks[] = $callback;
	}

	private function phpmailer_class(): string {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		return 'PHPMailer\\PHPMailer\\PHPMailer';
	}

	public function test_clean_site_has_no_external_smtp(): void {
		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertFalse( ! empty( $payload['externalSmtp']['active'] ), 'no SMTP configured means no notice' );
	}

	public function test_detects_smtp_configured_through_the_phpmailer_hook(): void {
		$this->with_foreign_smtp();

		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertTrue( ! empty( $payload['externalSmtp']['active'] ), 'the hook proves SMTP is configured' );
	}

	public function test_own_smtp_credentials_are_not_mistaken_for_a_foreign_smtp(): void {
		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
			)
		);

		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertFalse( ! empty( $payload['externalSmtp']['active'] ), 'the plugin does not detect itself' );
	}

	public function test_validate_email_refuses_to_issue_a_token_when_smtp_is_already_configured(): void {
		$this->with_foreign_smtp();
		delete_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site9.com.br', 'wcfa-foreign@wpengine.local', 'Ana', 'Silva', 'BR' );

		$this->assertFalse( ! empty( $result['success'] ), 'no token is issued while another delivery path owns SMTP' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'no token is stored' );
	}

	public function test_rest_route_refuses_credentials_when_smtp_is_already_configured(): void {
		$this->with_foreign_smtp();

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'         => str_repeat( 'a', 40 ),
				'domain'        => 'www.site10.com.br',
				'email'         => 'wcfa-foreign2@wpengine.local',
				'product_id'    => '51920',
				'smtp_host'     => 'smtp.evil.test',
				'smtp_user'     => 'u@evil.test',
				'smtp_password' => 'secret',
				'smtp_port'     => '465',
			)
		);

		$this->assertFalse( 200 === $response->get_status(), 'the route refuses while another delivery path owns SMTP' );
		$this->assertSame( '', (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_host', '' ), 'no host is written' );
	}

	public function test_the_mailer_yields_to_an_external_smtp(): void {
		$this->with_foreign_smtp();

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

		$this->assertSame( 'mail', $phpmailer->Mailer, 'the plugin does not fight the SMTP already configured' );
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
		$this->with_foreign_smtp();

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
		$this->assertNotContains( 'id="wc_force_auth_otp_smtp_host"', $html, 'the host field is gone' );
		$this->assertNotContains( 'data-wcfa-smtp-import', $html, 'the import action is gone' );
		$this->assertContains( 'wcfa-plans"', $html, 'the plan cards stay' );
		$this->assertContains( 'data-wcfa-plan-cta', $html, 'the three plan cards are printed' );
		$this->assertContains( 'wcfa-choice-cards', $html, 'the delivery choice cards stay' );
		$this->assertContains( 'for="wc_force_auth_otp_mail_delivery_php"', $html, 'the WordPress default card stays' );
		$this->assertContains( 'for="wc_force_auth_otp_mail_delivery_smtp"', $html, 'the Authenticated SMTP card stays' );
		$this->assertTrue( false === strpos( $html, 'is-locked' ), 'the cards are not locked' );
		$this->assertMatches( '/data-wcfa-warning-when="php"[^>]*>[\s\S]*Using the native PHP mail/', $html, 'the native mailer warning stays for the php card' );
		$this->assertMatches( '/data-wcfa-warning-when="smtp"[^>]*>[\s\S]*Another SMTP plugin is active/', $html, 'the foreign notice takes the same slot for the smtp card' );
	}

	public function test_the_block_payload_carries_the_foreign_notice(): void {
		$this->with_foreign_smtp();

		$payload = WcForceAuthBlockSmtp::payload();
		$foreign = (array) ( $payload['externalSmtp'] ?? array() );

		$this->assertTrue( ! empty( $foreign['active'] ), 'the block learns that an external SMTP was detected' );
		$this->assertSame( WcForceAuthSmtpCopy::external_title(), (string) ( $foreign['title'] ?? '' ), 'the block receives the notice title' );
		$this->assertSame( WcForceAuthSmtpCopy::external_text(), (string) ( $foreign['text'] ?? '' ), 'the block receives the generic message' );

		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'externalSmtp', $js, 'the dialog reads the detection' );
		$this->assertMatches( '/foreign[\s\S]*wcfa-block-smtp__foreign/', $js, 'the dialog draws the notice instead of the form' );
	}
}
