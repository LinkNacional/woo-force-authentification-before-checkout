<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * With an external SMTP already configured, the settings screen shows a source
 * block: external SMTP (keeps the existing warning) or Cloud SMTP (reveals the
 * details button that scrolls to the plans, and releases the WHMCS checkout).
 *
 * The "Import Cloud SMTP" button and its parser are gone.
 */
class SmtpSourceTest extends WpTestCase {

	/** @var array<int,callable> */
	private $foreign_callbacks = array();

	/** Test AES-256-GCM key (64 hex chars). */
	private const TEST_KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

	public function tearDown(): void {
		foreach ( $this->foreign_callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback );
		}

		$this->foreign_callbacks = array();
		remove_all_filters( 'wc_force_auth_plan_key' );
		parent::tearDown();
	}

	private function with_foreign_smtp(): void {
		$callback = static function ( $phpmailer ) {
			$phpmailer->isSMTP();
			$phpmailer->Host = 'smtp.foreign.test';
		};

		add_action( 'phpmailer_init', $callback );
		$this->foreign_callbacks[] = $callback;
	}

	private function plan_key(): void {
		add_filter(
			'wc_force_auth_plan_key',
			static function () {
				return self::TEST_KEY;
			}
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function fields(): array {
		return ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();
	}

	private function render_smtp_tab(): string {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		return $html;
	}

	public function test_external_smtp_shows_the_source_block_after_the_delivery_block(): void {
		$this->with_foreign_smtp();
		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'external' );

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_source', $fields, 'the source block exists when an external SMTP is detected' );
		$this->assertSame( 'radio', $fields[ $p . 'smtp_source' ]['type'], 'the source is a radio' );
		$this->assertSame( array( 'external', 'cloud' ), array_keys( (array) $fields[ $p . 'smtp_source' ]['options'] ), 'two options: external and cloud' );
		$this->assertFalse( array_key_exists( $p . 'smtp_host', $fields ), 'the manual credential fields stay hidden' );

		$keys = array_keys( $fields );
		$pos  = static function ( string $key ) use ( $keys ) {
			$i = array_search( $key, $keys, true );

			return false === $i ? -1 : (int) $i;
		};

		$this->assertTrue( $pos( $p . 'smtp_source' ) > $pos( $p . 'mail_delivery' ), 'the source block opens below the delivery block' );
	}

	public function test_cloud_source_reveals_the_details_button_and_the_plans(): void {
		$this->with_foreign_smtp();

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_details', $fields, 'the details button exists' );
		$this->assertSame( $p . 'smtp_cloud', (string) $fields[ $p . 'smtp_details' ]['join'], 'the details button belongs to the cloud block' );
		$this->assertSame( 'cloud', (string) $fields[ $p . 'smtp_details' ]['show_when'], 'the details button only shows for Cloud SMTP' );
		$this->assertSame( WcForceAuthSmtpCopy::view_details(), (string) $fields[ $p . 'smtp_details' ]['label'], 'the button carries the view details label' );
		$this->assertSame( $p . 'smtp_source', (string) $fields[ $p . 'plans' ]['controlled_by'], 'the plans follow the source choice' );
		$this->assertSame( 'cloud', (string) $fields[ $p . 'plans' ]['show_when'], 'the plans only show for Cloud SMTP' );
	}

	public function test_external_source_keeps_the_existing_warning_message(): void {
		$this->with_foreign_smtp();

		$p     = WcForceAuthOtp::OPTION_PREFIX;
		$field = $this->fields()[ $p . 'smtp_source' ];
		$warn  = (string) ( $field['input_warnings']['external'] ?? '' );

		$this->assertContains( WcForceAuthSmtpCopy::external_title(), $warn, 'the external warning title is printed' );
		$this->assertContains( WcForceAuthSmtpCopy::external_text(), $warn, 'the external warning body is printed' );
	}

	public function test_the_details_button_scrolls_smoothly_to_the_plans(): void {
		$this->with_foreign_smtp();

		$html = $this->render_smtp_tab();

		$this->assertContains( 'data-wcfa-cloud-details', $html, 'the button carries its hook' );

		$admin_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$this->assertContains( 'data-wcfa-cloud-details', $admin_js, 'the screen script listens to the details button' );
		$this->assertMatches( '/scrollIntoView\(\s*\{[^}]*behavior:\s*.smooth./', $admin_js, 'the scroll is smooth' );
		$this->assertContains( 'wcfa-plans', $admin_js, 'the scroll targets the plans block' );

		$block_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$this->assertContains( 'wcfa-block-smtp__source', $block_js, 'the block dialog carries the source radios' );
		$this->assertContains( 'wcfa-block-smtp__details', $block_js, 'the block dialog carries the details action' );
		$this->assertMatches( '/scrollIntoView\(\s*\{[^}]*behavior:\s*.smooth./', $block_js, 'the block scroll is smooth too' );
	}

	public function test_the_import_cloud_smtp_feature_is_gone(): void {
		$this->with_foreign_smtp();

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();
		$html   = $this->render_smtp_tab();

		$this->assertFalse( array_key_exists( $p . 'smtp_import', $fields ), 'the import field is gone' );
		$this->assertNotContains( 'data-wcfa-smtp-import', $html, 'the import button is gone from the markup' );
		$this->assertNotContains( 'Import Cloud SMTP', $html, 'the import label is gone' );

		$admin_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$this->assertNotContains( 'smtp-import', $admin_js, 'the admin import handler is gone' );

		$block_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$this->assertNotContains( 'parseImport', $block_js, 'the block import parser is gone' );
		$this->assertNotContains( 'wcfa-block-smtp__import', $block_js, 'the block import button is gone' );
	}

	public function test_plan_checkout_is_released_while_an_external_smtp_is_active(): void {
		$this->with_foreign_smtp();
		$this->plan_key();

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site.com.br', 'wcfa-release@wpengine.local', 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $result['success'] ), 'the plan checkout is released for sites with an external SMTP' );
		$this->assertNotEmpty( (string) ( $result['token'] ?? '' ), 'the checkout token is issued' );
	}

	public function test_rest_route_saves_credentials_while_an_external_smtp_is_active(): void {
		$this->with_foreign_smtp();
		$this->plan_key();

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site2.com.br', 'wcfa-release2@wpengine.local', 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $result['success'] ), 'the token was issued' );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'         => (string) ( $result['token'] ?? '' ),
				'domain'        => 'www.site2.com.br',
				'email'         => 'wcfa-release2@wpengine.local',
				'product_id'    => '51920',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'no-reply@www.site2.com.br',
				'smtp_password' => 'segredo',
				'smtp_port'     => '465',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the webhook delivery is accepted' );
		$this->assertTrue( ! empty( $response->get_data()['smtpSaved'] ), 'the credentials are saved' );
	}

	public function test_the_source_block_only_shows_with_authenticated_smtp_selected(): void {
		$this->with_foreign_smtp();

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertSame( $p . 'mail_delivery', (string) ( $fields[ $p . 'smtp_source' ]['controlled_by'] ?? '' ), 'the source block belongs to the delivery choice' );
		$this->assertSame( 'smtp', (string) ( $fields[ $p . 'smtp_source' ]['show_when'] ?? '' ), 'the source block only shows with Authenticated SMTP marked' );

		update_option( $p . 'mail_delivery', 'php' );

		$html = $this->render_smtp_tab();

		$this->assertMatches(
			'/<div class="admin-layout-field-parent-flex" data-wcfa-controlled-by="wc_force_auth_otp_mail_delivery" data-wcfa-show-when="smtp" style="display: none">/',
			$html,
			'the server prints the source block hidden while WordPress default is marked'
		);
	}

	public function test_the_source_block_exists_without_an_external_smtp_too(): void {
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_source', $fields, 'the source block exists even when no external SMTP is detected' );
		$this->assertSame( $p . 'mail_delivery', (string) ( $fields[ $p . 'smtp_source' ]['controlled_by'] ?? '' ), 'it follows the delivery choice' );
		$this->assertSame( 'smtp', (string) ( $fields[ $p . 'smtp_source' ]['show_when'] ?? '' ), 'it only shows with Authenticated SMTP marked' );
		$this->assertArrayHasKey( $p . 'smtp_details', $fields, 'the details button exists too' );
	}

	public function test_the_source_block_carries_its_descriptions(): void {
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();
		$field  = $fields[ $p . 'smtp_source' ];

		$this->assertSame( WcForceAuthSmtpCopy::source_desc(), (string) ( $field['description'] ?? '' ), 'the block explains what the choice is' );
		$this->assertSame( WcForceAuthSmtpCopy::source_desc(), (string) ( $field['block_sub_title'] ?? '' ), 'the block header carries the same explanation' );

		$descs = (array) ( $field['options_input_description'] ?? array() );

		$this->assertSame( WcForceAuthSmtpCopy::external_source_desc(), (string) ( $descs['external'] ?? '' ), 'the external option is described' );
		$this->assertSame( WcForceAuthSmtpCopy::cloud_source_desc(), (string) ( $descs['cloud'] ?? '' ), 'the cloud option is described' );

		$html = $this->render_smtp_tab();

		$this->assertContains( WcForceAuthSmtpCopy::source_desc(), $html, 'the block explanation is printed' );
		$this->assertContains( WcForceAuthSmtpCopy::external_source_desc(), $html, 'the external option description is printed' );
		$this->assertContains( WcForceAuthSmtpCopy::cloud_source_desc(), $html, 'the cloud option description is printed' );

		$block_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 't.sourceDesc', $block_js, 'the block dialog prints the source explanation' );
		$this->assertContains( 't.sourceExternalDesc', $block_js, 'the block dialog prints the external description' );
		$this->assertContains( 't.sourceCloudDesc', $block_js, 'the block dialog prints the cloud description' );
	}

	public function test_cloud_source_opens_the_cloud_smtp_credentials_block(): void {
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_cloud', $fields, 'the cloud block exists' );

		$cloud = $fields[ $p . 'smtp_cloud' ];

		$this->assertSame( $p . 'smtp_source', (string) ( $cloud['controlled_by'] ?? '' ), 'the cloud block follows the source choice' );
		$this->assertSame( 'cloud', (string) ( $cloud['show_when'] ?? '' ), 'the cloud block only shows for Cloud SMTP' );
		$this->assertSame( WcForceAuthSmtpCopy::cloud_source_label(), (string) ( $cloud['block_title'] ?? '' ), 'the block is titled Cloud SMTP' );
		$this->assertSame( 2, (int) ( $cloud['children_columns'] ?? 0 ), 'the credentials sit two per row' );

		foreach ( array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_test' ) as $child ) {
			$this->assertSame( $p . 'smtp_cloud', (string) ( $fields[ $p . $child ]['join'] ?? '' ), $child . ' belongs to the cloud block' );
		}

		$keys = array_keys( $fields );
		$pos  = static function ( string $key ) use ( $keys ) {
			$i = array_search( $key, $keys, true );

			return false === $i ? -1 : (int) $i;
		};

		$this->assertTrue( $pos( $p . 'smtp_cloud' ) > $pos( $p . 'smtp_source' ), 'the cloud block opens below the source block' );
		$this->assertTrue( $pos( $p . 'smtp_cloud' ) < $pos( $p . 'plans' ), 'the cloud block opens above the plans' );
	}

	public function test_the_cloud_block_follows_the_source_choice_in_the_markup(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'external' );

		$html = $this->render_smtp_tab();

		$this->assertContains( 'data-wcfa-show-when="cloud" style="display: none"', $html, 'the cloud block ships hidden on External SMTP' );

		update_option( $p . 'smtp_source', 'cloud' );

		$html = $this->render_smtp_tab();

		$this->assertMatches(
			'/<div class="admin-layout-field-parent-flex" data-wcfa-controlled-by="wc_force_auth_otp_smtp_source" data-wcfa-show-when="cloud">/',
			$html,
			'the cloud block is visible on Cloud SMTP'
		);
		$this->assertContains( 'id="wc_force_auth_otp_smtp_host"', $html, 'the host field is printed in the cloud block' );
	}

	public function test_cloud_source_keeps_the_fields_with_a_foreign_smtp_active(): void {
		$this->with_foreign_smtp();

		$p = WcForceAuthOtp::OPTION_PREFIX;
		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_host', $fields, 'the cloud credentials are available with a foreign SMTP active' );
	}

	public function test_the_block_dialog_prints_the_cloud_credentials_when_cloud_is_marked(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches(
			'/isSmtp\s*&&\s*\(\s*!\s*foreignActive\s*\|\|\s*isCloud\s*\)\s*&&\s*hasChosen\s*&&\s*el\(\s*\n?\s*\'div\',\s*\n?\s*\{\s*className:\s*\'wcfa-block-smtp__form\'/',
			$js,
			'the credentials block opens for the cloud source'
		);
	}

	public function test_cloud_block_offers_the_details_link_instead_of_the_fields_before_a_purchase(): void {
		WcForceAuthPlanCheckout::cancel( 'store' );

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertArrayHasKey( $p . 'smtp_details', $fields, 'the details link exists' );
		$this->assertFalse( ! empty( $fields[ $p . 'smtp_details' ]['hidden'] ), 'the link is visible without a chosen plan' );

		foreach ( array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_test' ) as $child ) {
			$this->assertTrue( ! empty( $fields[ $p . $child ]['hidden'] ), $child . ' starts hidden without a chosen plan' );
		}

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		$html = $this->render_smtp_tab();

		$this->assertMatches(
			'/<div class="admin-layout-joined-child"[^>]*data-wcfa-field="wc_force_auth_otp_smtp_host"[^>]*style="display: none"/',
			$html,
			'the host ships hidden while no purchase was started'
		);
		$this->assertContains( 'data-wcfa-cloud-details', $html, 'the details link is on the page' );
	}

	public function test_cloud_block_shows_the_fields_after_a_purchase_attempt(): void {
		WcForceAuthPlanCheckout::cancel( 'store' );
		$this->plan_key();
		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site3.com.br', 'wcfa-cloud-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = $this->fields();

		$this->assertTrue( ! empty( $fields[ $p . 'smtp_details' ]['hidden'] ), 'the details link hides once a plan is chosen' );

		foreach ( array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_test' ) as $child ) {
			$this->assertFalse( ! empty( $fields[ $p . $child ]['hidden'] ), $child . ' is visible once a plan is chosen' );
		}

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		$html = $this->render_smtp_tab();

		$this->assertNotContains(
			'data-wcfa-field="wc_force_auth_otp_smtp_host" data-wcfa-show-when="cloud" style="display: none"',
			$html,
			'the host is visible after the purchase attempt'
		);
	}

	public function test_the_block_dialog_offers_the_details_link_before_the_cloud_fields(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'hasChosen', $js, 'the block dialog knows whether a plan was chosen' );
		$this->assertContains( "flow.chosen", $js, 'the chosen plan comes from the purchase flow' );
	}

	public function test_the_cloud_block_prints_no_empty_input_wrapper(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		$html = $this->render_smtp_tab();

		$this->assertFalse(
			(bool) preg_match( '/<div class="admin-layout-field-input-wrapper">\s*<\/div>/', $html ),
			'an empty wrapper leaves a dead gap under the card title'
		);
	}
}
