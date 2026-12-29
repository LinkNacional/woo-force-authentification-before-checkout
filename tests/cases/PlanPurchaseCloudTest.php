<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * A Cloud SMTP purchase leaves the surface marked as authenticated SMTP with the
 * Cloud origin: a refresh after "Finish purchase" must not drop the screen back
 * to WordPress default, and the shortcut back to the checkout stays available
 * while the credentials have not arrived.
 */
class PlanPurchaseCloudTest extends WpTestCase {

	/** Test AES-256-GCM key (64 hex chars). */
	private const TEST_KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

	public function setUp(): void {
		parent::setUp();

		add_filter(
			'wc_force_auth_plan_key',
			static function () {
				return self::TEST_KEY;
			}
		);
	}

	public function tearDown(): void {
		remove_all_filters( 'wc_force_auth_plan_key' );

		parent::tearDown();
	}

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	public function test_starting_the_purchase_marks_cloud_smtp_on_both_surfaces(): void {
		$this->as_admin();

		foreach ( array( 'store' => WcForceAuthOtp::OPTION_PREFIX, 'block' => WcForceAuthBlockSmtp::OPTION_PREFIX ) as $scope => $prefix ) {
			update_option( $prefix . 'mail_delivery', 'php' );
			update_option( $prefix . 'smtp_source', 'external' );
			WcForceAuthPlanCheckout::cancel( $scope );

			$email = 'wcfa-cloudbuy-' . uniqid() . '@wpengine.local';

			$result = WcForceAuthPlanCheckout::validate_email( $scope, '51920', 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );

			$this->assertTrue( ! empty( $result['success'] ), $scope . ' starts the purchase' );
			$this->assertSame( 'smtp', (string) get_option( $prefix . 'mail_delivery' ), $scope . ' marks authenticated SMTP' );
			$this->assertSame( 'cloud', (string) get_option( $prefix . 'smtp_source' ), $scope . ' marks the Cloud SMTP origin' );
		}
	}

	public function test_delivering_the_credentials_keeps_the_cloud_source(): void {
		$this->as_admin();

		$prefix = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $prefix . 'smtp_source', 'external' );

		$email = 'wcfa-cloudcreds-' . uniqid() . '@wpengine.local';

		$issued = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site2.com.br', $email, 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $issued['success'] ), 'the token is issued' );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'         => (string) ( $issued['token'] ?? '' ),
				'domain'        => 'www.site2.com.br',
				'email'         => $email,
				'product_id'    => '51920',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'no-reply@www.site2.com.br',
				'smtp_password' => 'secret-smtp',
				'smtp_port'     => '465',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the webhook delivery is accepted' );
		$this->assertSame( 'smtp', (string) get_option( $prefix . 'mail_delivery' ), 'the delivery stays on authenticated SMTP' );
		$this->assertSame( 'cloud', (string) get_option( $prefix . 'smtp_source' ), 'the source stays on Cloud SMTP' );
	}

	public function test_a_refresh_keeps_the_source_block_open_after_the_purchase(): void {
		$this->as_admin();

		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'php' );
		update_option( $p . 'smtp_source', 'external' );

		$email = 'wcfa-cloudrefresh-' . uniqid() . '@wpengine.local';

		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site3.com.br', $email, 'Ana', 'Silva', 'BR' );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$this->assertMatches(
			'/<div class="admin-layout-field-parent-flex"[^>]*data-wcfa-controlled-by="wc_force_auth_otp_smtp_source"[^>]*data-wcfa-show-when="cloud"(?![^>]*display: none)/',
			$html,
			'the Cloud SMTP block is open right after the refresh'
		);
	}

	public function test_the_block_stops_polling_once_the_watch_is_over(): void {
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches(
			'/if \( state\.active \) \{[\s\S]{0,200}setInterval[\s\S]{0,300}clearInterval/',
			$block,
			'the block stops polling once the watch is no longer active'
		);
	}

	public function test_the_shortcut_back_to_the_checkout_outlives_an_inactive_watch(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'purchasePending', $admin, 'the script knows when a purchase is still pending' );
		$this->assertContains( 'refreshShortcuts', $admin, 'the shortcuts follow the pending purchase' );
		$this->assertFalse(
			(bool) preg_match( '/! ?data\.active[\s\S]{0,240}?setReopenVisible\( ?false ?\)/', $admin ),
			'an inactive watch no longer hides the way back to the checkout'
		);
	}
}
