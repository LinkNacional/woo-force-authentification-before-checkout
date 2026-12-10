<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockPanel;
use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use WcfaTests\Lib\WpTestCase;

/**
 * The SMTP section this plugin adds to the "LKN Forms" block editor.
 *
 * The page built in Gutenberg gets its own delivery configuration: it can send
 * the code through authenticated SMTP while the store's own OTP screen still
 * uses the PHP mailer, and the other way round. The two sets never read each
 * other.
 */
class BlockSmtpTest extends WpTestCase {

	/**
	 * Load WordPress' bundled PHPMailer (wp_mail() loads it lazily).
	 *
	 * @return string Fully qualified class name.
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
	 * Call the block sanitizer.
	 *
	 * @param string $key Option key (without prefix).
	 * @param mixed  $in  Raw input.
	 * @return mixed
	 */
	private function sanitize( string $key, $in ) {
		$ref = new \ReflectionMethod( new WcForceAuthBlockSmtp(), 'sanitize_option' );
		$ref->setAccessible( true );

		return $ref->invoke( new WcForceAuthBlockSmtp(), $key, $in );
	}

	public function test_block_defaults_are_php_and_empty(): void {
		foreach ( array_keys( WcForceAuthBlockSmtp::defaults() ) as $key ) {
			delete_option( WcForceAuthBlockSmtp::OPTION_PREFIX . $key );
		}

		$config = WcForceAuthSmtpMailer::config( 'block' );

		$this->assertSame( 'php', $config['delivery'], 'the block starts on the PHP mailer' );
		$this->assertSame( '', $config['host'], 'no host by default' );
		$this->assertSame( 587, $config['port'], 'default port is 587' );
	}

	public function test_block_credentials_never_read_the_store_ones(): void {
		$store = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $store . 'mail_delivery', 'smtp' );
		update_option( $store . 'smtp_host', 'smtp.store.test' );
		update_option( $store . 'smtp_user', 'store@test.dev' );
		update_option( $store . 'smtp_password', 'store-secret' );

		$block = WcForceAuthSmtpMailer::config( 'block' );

		$this->assertSame( 'php', $block['delivery'], 'the store SMTP does not leak into the block' );
		$this->assertSame( '', $block['host'], 'the store host does not leak into the block' );

		$this->assertSame( 'smtp.store.test', WcForceAuthSmtpMailer::config()['host'], 'the store keeps its own settings' );
	}

	public function test_block_sanitizer_accepts_only_known_values(): void {
		$this->assertSame( 'smtp', $this->sanitize( 'mail_delivery', 'smtp' ), 'smtp accepted' );
		$this->assertSame( 'php', $this->sanitize( 'mail_delivery', 'nope' ), 'unknown falls back to php' );

		$this->assertSame( 'smtp.linknacional.com.br', $this->sanitize( 'smtp_host', '  SMTP.LinkNacional.com.br  ' ), 'host is trimmed and lowercased' );
		$this->assertSame( '', $this->sanitize( 'smtp_host', '<script>alert(1)</script>' ), 'a non-host is dropped' );

		$this->assertSame( 'p@ss:w/rd!#$%&*()+', $this->sanitize( 'smtp_password', 'p@ss:w/rd!#$%&*()+' ), 'password keeps special characters' );
		$this->assertSame( 'abc', $this->sanitize( 'smtp_password', "ab\nc" ), 'line breaks are stripped' );

		$this->assertSame( '465', $this->sanitize( 'smtp_port', '465' ), 'a valid port is kept' );
		$this->assertSame( '587', $this->sanitize( 'smtp_port', '99999' ), 'an impossible port falls back to 587' );
	}

	public function test_armed_block_send_uses_the_block_credentials(): void {
		WcForceAuthBlockSmtp::save(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.block.test',
				'smtp_user'     => 'block@test.dev',
				'smtp_password' => 'block-secret',
				'smtp_port'     => '465',
			)
		);

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class();

		$mailer->arm( 'block' );
		$mailer->apply( $phpmailer );
		$mailer->disarm();

		$this->assertSame( 'smtp', $phpmailer->Mailer, 'the block send goes through SMTP' );
		$this->assertSame( 'smtp.block.test', $phpmailer->Host, 'the block host is used' );
		$this->assertSame( 'block@test.dev', $phpmailer->Username, 'the block user is used' );
		$this->assertSame( 'block-secret', $phpmailer->Password, 'the block password is used' );
		$this->assertTrue( (bool) $phpmailer->SMTPAuth, 'authentication is on' );
	}

	public function test_block_send_stays_on_php_mailer_when_so_chosen(): void {
		WcForceAuthBlockSmtp::save( array( 'mail_delivery' => 'php', 'smtp_host' => 'smtp.block.test' ) );

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class();

		$mailer->arm( 'block' );
		$mailer->apply( $phpmailer );
		$mailer->disarm();

		$this->assertSame( 'mail', $phpmailer->Mailer, 'the native mailer is kept' );
	}

	public function test_store_send_ignores_the_block_credentials(): void {
		WcForceAuthBlockSmtp::save(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.block.test',
				'smtp_user'     => 'block@test.dev',
				'smtp_password' => 'block-secret',
			)
		);

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class();

		$mailer->arm();
		$mailer->apply( $phpmailer );
		$mailer->disarm();

		$this->assertSame( 'mail', $phpmailer->Mailer, 'the store keeps the PHP mailer' );
	}

	public function test_panel_exposes_the_smtp_slot_above_layout(): void {
		$this->assertSame( 'lknform-smtp-panel', WcForceAuthBlockPanel::SMTP_SLOT, 'the block declares this slot' );

		$panel = new WcForceAuthBlockPanel( 'x', '2', new WcForceAuthSettings( 'x', '2' ) );
		$ref   = new \ReflectionMethod( $panel, 'config' );
		$ref->setAccessible( true );
		$config = (array) $ref->invoke( $panel );

		$this->assertSame( 'lknform-smtp-panel', $config['smtpSlot'] ?? '', 'the editor is told where to render' );
		$this->assertArrayHasKey( 'smtp', $config, 'the editor receives the SMTP payload' );

		$smtp = (array) $config['smtp'];

		$this->assertSame( WcForceAuthBlockSmtp::AJAX_SAVE, $smtp['saveAction'] ?? '', 'the payload carries the save action' );
		$this->assertSame( WcForceAuthBlockSmtp::AJAX_TEST, $smtp['testAction'] ?? '', 'the payload carries the test action' );
		$this->assertFalse( array_key_exists( 'password', (array) ( $smtp['values'] ?? array() ) ), 'the stored password never reaches the editor' );
		$this->assertArrayHasKey( 'hasPassword', $smtp, 'only the fact that a password exists travels' );
		$this->assertNotEmpty( $smtp['plans'] ?? array(), 'the plans travel as data' );
		$this->assertArrayHasKey( 'delivery', $smtp['values'] ?? array(), 'the current delivery choice travels' );
	}

	public function test_block_save_endpoint_requires_capability(): void {		$signal = static function () {
			return static function ( $message ) {
				throw new WpdfExitSignal( (string) $message );
			};
		};

		add_filter( 'wp_die_handler', $signal );
		add_filter( 'wp_die_ajax_handler', $signal );
		add_filter( 'wp_doing_ajax', '__return_true' );

		wp_set_current_user( 0 );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthBlockSmtp::AJAX_SAVE );

		ob_start();
		try {
			( new WcForceAuthBlockSmtp() )->ajax_save();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );
		unset( $_REQUEST['_ajax_nonce'] );

		$response = (array) json_decode( (string) $output, true );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot save the block SMTP' );
		$this->assertSame( '', (string) get_option( WcForceAuthBlockSmtp::OPTION_PREFIX . 'smtp_host', '' ), 'nothing was written' );
	}

	public function test_block_test_endpoint_requires_capability(): void {
		$signal = static function () {
			return static function ( $message ) {
				throw new WpdfExitSignal( (string) $message );
			};
		};

		add_filter( 'wp_die_handler', $signal );
		add_filter( 'wp_die_ajax_handler', $signal );
		add_filter( 'wp_doing_ajax', '__return_true' );

		wp_set_current_user( 0 );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthBlockSmtp::AJAX_TEST );

		ob_start();
		try {
			( new WcForceAuthBlockSmtp() )->ajax_test();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );
		unset( $_REQUEST['_ajax_nonce'] );

		$response = (array) json_decode( (string) $output, true );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot send a test' );
	}

	public function test_plan_cards_show_the_same_features_as_the_admin_screen(): void {
		foreach ( WcForceAuthSettings::smtp_plans() as $plan ) {
			$this->assertNotEmpty( $plan['feats'], 'every plan carries its feature list' );
		}

		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'plan.feats', $js, 'the dialog renders the feature list of each plan' );
		$this->assertContains( 'wcfa-block-smtp__plan-features', $js, 'the list carries its own class' );
	}

	public function test_the_dialog_scrolls_instead_of_clipping_its_content(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__modal\s*\{[^}]*width:/', $css, 'the dialog is widened to fit the three plans' );
		$this->assertMatches( '/\.wcfa-block-smtp__modal\s+\.components-modal__content\s*\{[^}]*max-height:/', $css, 'the dialog body is bounded to the viewport' );
		$this->assertMatches( '/\.wcfa-block-smtp__modal\s+\.components-modal__content\s*\{[^}]*overflow-y:\s*auto/', $css, 'the body scrolls on the y axis' );
	}

	public function test_import_button_carries_the_cloud_icon(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'wcfa-block-smtp__import-icon', $js, 'the import button draws its icon' );
		$this->assertContains( "'svg',", $js, 'the icon is inline, not a font dependency' );

		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__import-icon\s*\{[^}]*flex-shrink:\s*0/', $css, 'the icon keeps its size next to the text' );
	}

	public function test_plan_badge_is_a_pill_like_the_admin_screen(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__plan-badge\s*\{[^}]*padding:/', $css, 'the badge is padded, not bare text' );
		$this->assertMatches( '/\.wcfa-block-smtp__plan-badge\s*\{[^}]*border-radius:/', $css, 'the badge is rounded into a pill' );
		$this->assertMatches( '/\.wcfa-block-smtp__plan-badge\s*\{[^}]*background:/', $css, 'the badge has the light blue fill' );
	}

	public function test_plan_action_is_outlined_not_filled(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__plan-cta\s*\{[^}]*border:\s*1px\s+solid/', $css, 'the plan action is outlined' );
		$this->assertMatches( '/\.wcfa-block-smtp__plan-cta\s*\{[^}]*background:\s*#fff/', $css, 'the plan action keeps a white body' );
	}

	public function test_card_rows_start_on_the_same_baseline(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__field\s*\{[^}]*min-width:\s*0/', $css, 'a narrow grid column does not squeeze its label' );
		$this->assertMatches( '/\.wcfa-block-smtp__grid\s*\{[^}]*align-items:\s*start/', $css, 'both columns start at the same line' );
	}

	public function test_assets_are_versioned_by_their_content(): void {
		$php = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthBlockPanel.php' );

		$this->assertContains( 'filemtime', $php, 'the cache-buster follows the file, so a new build is never served from cache' );
	}

	public function test_the_dialog_header_keeps_the_core_placement(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		// The core frame is a flex row and places its header absolutely, leaving
		// room through the content's own top margin. Turning the header into a
		// flow item squeezes the body beside it and doubles that space.
		$this->assertNotContains( 'position: sticky', $css, 'the header must not be taken out of the core placement' );
	}
}
