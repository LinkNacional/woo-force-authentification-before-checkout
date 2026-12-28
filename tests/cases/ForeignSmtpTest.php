<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthMailDetector;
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

	/** @var array<int,callable> Foreign pre_wp_mail callbacks registered by the test. */
	private $pre_wp_mail_callbacks = array();

	public function tearDown(): void {
		foreach ( $this->foreign_callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback );
		}

		foreach ( $this->pre_wp_mail_callbacks as $callback ) {
			remove_filter( 'pre_wp_mail', $callback, 10 );
		}

		$this->foreign_callbacks     = array();
		$this->pre_wp_mail_callbacks = array();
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


	/**
	 * Simulates a plugin (SolidWP Mail style) that takes over delivery in
	 * `pre_wp_mail`: it swaps the global PHPMailer for a subclass and only
	 * switches it to SMTP inside send(). The `phpmailer_init` probe sees
	 * nothing, so the detector has to notice the swap itself.
	 */
	private function with_pre_wp_mail_takeover(): void {
		$base = $this->phpmailer_class();

		$callback = static function ( $pre ) {
			global $phpmailer;

			$phpmailer = new class() extends \PHPMailer\PHPMailer\PHPMailer {
			};

			return $pre;
		};

		add_filter( 'pre_wp_mail', $callback, 10, 2 );
		$this->pre_wp_mail_callbacks[] = $callback;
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
		update_option( $p . 'smtp_source', 'external' );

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
		$this->assertMatches( '/data-wcfa-warning-when="external"[^>]*>[\s\S]*Another SMTP plugin is active/', $html, 'the external warning lives in the source block' );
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

	public function test_detects_a_plugin_that_takes_over_delivery_before_phpmailer_is_built(): void {
		$this->with_pre_wp_mail_takeover();

		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertTrue( ! empty( $payload['externalSmtp']['active'] ), 'a swapped PHPMailer proves the native mailer is not in use' );
	}

	public function test_a_plugin_short_circuiting_pre_wp_mail_counts_as_an_external_delivery(): void {
		$callback = static function () {
			return true;
		};

		add_filter( 'pre_wp_mail', $callback );

		try {
			$payload = WcForceAuthBlockSmtp::payload();
		} finally {
			remove_filter( 'pre_wp_mail', $callback );
		}

		$this->assertTrue( ! empty( $payload['externalSmtp']['active'] ), 'a handled pre_wp_mail proves delivery is taken over' );

		WcForceAuthMailDetector::flush_cache();
		$clean = WcForceAuthBlockSmtp::payload();

		$this->assertFalse( ! empty( $clean['externalSmtp']['active'] ), 'the short circuit is gone once the filter is removed' );
	}

	public function test_the_pre_wp_mail_probe_does_not_leave_a_mailer_behind(): void {
		$had    = array_key_exists( 'phpmailer', $GLOBALS );
		$before = $had ? $GLOBALS['phpmailer'] : null;

		WcForceAuthBlockSmtp::payload();

		$this->assertSame( $had, array_key_exists( 'phpmailer', $GLOBALS ), 'the global is not created by the probe' );
		$this->assertSame( $before, $had ? $GLOBALS['phpmailer'] : null, 'the global is untouched by the probe' );
	}
}
