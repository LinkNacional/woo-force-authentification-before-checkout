<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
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

	/** @var string[] Stub plugin files created to simulate an installed plugin. */
	private $created_files = array();

	public function setUp(): void {
		parent::setUp();
		$this->plugins_backup = (array) get_option( 'active_plugins', array() );

		// The real site may have a third-party SMTP plugin installed for a manual
		// check; the suite starts from a clean slate so the stubs decide the result.
		$known = WcForceAuthSmtpPlugins::known();
		$clean = array();

		foreach ( $this->plugins_backup as $plugin ) {
			$folder = is_string( $plugin ) ? substr( $plugin, 0, (int) strpos( $plugin, '/' ) ) : '';

			if ( isset( $known[ $folder ] ) ) {
				continue;
			}

			$clean[] = $plugin;
		}

		update_option( 'active_plugins', array_values( $clean ) );
	}

	public function tearDown(): void {
		update_option( 'active_plugins', $this->plugins_backup );

		foreach ( $this->created_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}

			$dir = dirname( $file );

			// Only removes a folder the test itself created and left empty.
			if ( is_dir( $dir ) && 0 === count( scandir( $dir ) ) - 2 ) {
				rmdir( $dir );
			}
		}

		$this->created_files = array();
		parent::tearDown();
	}

	/**
	 * Simulates a plugin that is installed (file on disk) and active.
	 *
	 * @param string $plugin Plugin basename, e.g. wp-mail-smtp/wp_mail_smtp.php.
	 */
	private function activate( string $plugin ): void {
		$active = (array) get_option( 'active_plugins', array() );
		$active[] = $plugin;
		update_option( 'active_plugins', array_values( array_unique( $active ) ) );

		$path = WP_PLUGIN_DIR . '/' . $plugin;

		if ( ! file_exists( $path ) ) {
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, "<?php
// test stub
" );
			$this->created_files[] = $path;
		}
	}

	/**
	 * Simulates a plugin that is active in the option but has no files (removed
	 * from disk without deactivating): it must not count as installed.
	 *
	 * @param string $plugin Plugin basename.
	 */
	private function activate_ghost( string $plugin ): void {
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

	public function test_a_plugin_without_files_is_not_detected(): void {
		$this->activate_ghost( 'wp-mail-smtp/wp_mail_smtp.php' );

		$this->assertSame( array(), WcForceAuthSmtpPlugins::detected(), 'an active entry without plugin files does not count' );
	}

	public function test_validate_email_refuses_to_issue_a_token_when_a_foreign_smtp_plugin_is_active(): void {
		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );
		delete_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site9.com.br', 'wcfa-foreign@wpengine.local', 'Ana', 'Silva', 'BR' );

		$this->assertFalse( ! empty( $result['success'] ), 'no token is issued while another SMTP plugin owns delivery' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'no token is stored' );
	}

	public function test_rest_route_refuses_credentials_when_a_foreign_smtp_plugin_is_active(): void {
		$this->activate( 'wp-mail-smtp/wp_mail_smtp.php' );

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

		$this->assertFalse( 200 === $response->get_status(), 'the route refuses while another SMTP plugin is active' );
		$this->assertSame( '', (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_host', '' ), 'no host is written' );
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
		$this->assertNotContains( 'data-wcfa-smtp-import', $html, 'the import action is gone' );
		// The plan cards belong to the Authenticated SMTP choice and show up
		// whichever plugin is delivering the mail.
		$this->assertContains( 'wcfa-plans"', $html, 'the plan cards stay' );
		$this->assertContains( 'data-wcfa-plan-cta', $html, 'the three plan cards are printed' );

		// The delivery block stays exactly as usual: both cards render and are
		// selectable; the notice takes the warning slot when SMTP is chosen.
		$this->assertContains( 'wcfa-choice-cards', $html, 'the delivery choice cards stay' );
		$this->assertContains( 'for="wc_force_auth_otp_mail_delivery_php"', $html, 'the WordPress default card stays' );
		$this->assertContains( 'for="wc_force_auth_otp_mail_delivery_smtp"', $html, 'the Authenticated SMTP card stays' );
		$this->assertTrue( false === strpos( $html, 'is-locked' ), 'the cards are not locked' );
		$this->assertMatches( '/data-wcfa-warning-when="php"[^>]*>[\s\S]*Using the native PHP mail/', $html, 'the native mailer warning stays for the php card' );
		$this->assertMatches( '/data-wcfa-warning-when="smtp"[^>]*>[\s\S]*Another SMTP plugin is active/', $html, 'the foreign notice takes the same slot for the smtp card' );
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
