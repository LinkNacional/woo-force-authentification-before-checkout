<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The Cloud SMTP blocks hang off the source choice, and the source choice only
 * exists while Authenticated SMTP is marked. Switching back to WordPress
 * default must therefore leave a clean screen: the stored `smtp_source` is
 * still "cloud" in the database, so the condition has to chain through the
 * delivery choice instead of reading the source alone.
 */
class SmtpDeliveryVisibilityTest extends WpTestCase {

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

	/**
	 * Every wrapper whose visibility depends on the Cloud source choice.
	 *
	 * @param string $html Rendered screen.
	 * @return array<int,string> Opening tags of those wrappers.
	 */
	private function cloud_wrappers( string $html ): array {
		preg_match_all(
			'/<div class="admin-layout-field-parent-flex[^"]*"[^>]*data-wcfa-controlled-by="wc_force_auth_otp_smtp_source" data-wcfa-show-when="cloud"[^>]*>/',
			$html,
			$matches
		);

		return $matches[0] ?? array();
	}

	public function test_wordpress_default_hides_the_cloud_blocks_even_with_cloud_saved(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'php' );
		update_option( $p . 'smtp_source', 'cloud' );

		$html     = $this->render_smtp_tab();
		$wrappers = $this->cloud_wrappers( $html );

		$this->assertTrue( count( $wrappers ) >= 2, 'the cloud block and the plans carry the cloud condition' );

		foreach ( $wrappers as $wrapper ) {
			$this->assertContains( 'display: none', $wrapper, 'WordPress default ships the cloud blocks hidden' );
		}
	}

	public function test_authenticated_smtp_shows_the_cloud_blocks(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		$html     = $this->render_smtp_tab();
		$wrappers = $this->cloud_wrappers( $html );

		$this->assertTrue( count( $wrappers ) >= 2, 'the cloud block and the plans carry the cloud condition' );

		foreach ( $wrappers as $wrapper ) {
			$this->assertNotContains( 'display: none', $wrapper, 'the cloud blocks open on Authenticated SMTP + Cloud' );
		}
	}

	public function test_the_controller_check_ignores_an_inactive_tab_pane(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-save-fields.js' );

		$this->assertNotContains(
			"is(':visible')",
			$js,
			'a controller inside the inactive tab pane must not count as hidden'
		);
	}

	public function test_the_probe_never_touches_the_saved_delivery_choices(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_source', 'cloud' );

		// Force a real probe run: the cache is expired.
		update_option(
			\Lkn\WcForceAuth\Includes\WcForceAuthMailDetector::CACHE_OPTION,
			array( 'active' => false, 'expires_at' => time() - 10 ),
			false
		);

		\Lkn\WcForceAuth\Includes\WcForceAuthMailDetector::is_active();

		$this->assertSame( 'smtp', (string) get_option( $p . 'mail_delivery' ), 'the probe keeps the saved delivery' );
		$this->assertSame( 'cloud', (string) get_option( $p . 'smtp_source' ), 'the probe keeps the saved source' );
	}

	public function test_the_script_checks_the_controlling_block_visibility(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-save-fields.js' );

		$this->assertContains(
			"closest('.admin-layout-field-parent-flex')",
			$js,
			'a dependent block stays hidden while its controller is hidden by another choice'
		);
	}
}
