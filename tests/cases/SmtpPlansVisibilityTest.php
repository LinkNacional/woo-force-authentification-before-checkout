<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Cloud SMTP plans" block belongs to the authenticated SMTP scenario: it
 * stays hidden while the native PHP mailer (WordPress default) is selected.
 */
class SmtpPlansVisibilityTest extends WpTestCase {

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

	private function plans_wrapper( string $html ): string {
		if ( preg_match( '/<div class="admin-layout-field-parent-flex[^"]*"[^>]*data-wcfa-show-when="smtp"[^>]*>/', $html, $matches ) ) {
			return $matches[0];
		}

		return '';
	}

	public function test_wordpress_default_keeps_the_cloud_smtp_plans_block_hidden(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;
		update_option( $p . 'mail_delivery', 'php' );

		$html    = $this->render_smtp_tab();
		$wrapper = $this->plans_wrapper( $html );

		$this->assertTrue( '' !== $wrapper, 'the plans block carries the delivery condition' );
		$this->assertContains( 'data-wcfa-controlled-by="' . $p . 'mail_delivery"', $wrapper, 'the plans block follows the delivery choice' );
		$this->assertContains( 'display: none', $wrapper, 'the plans block ships hidden on the native mailer' );
		$this->assertContains( 'wcfa-plans', $html, 'the plan cards are still rendered for the switch' );
	}

	public function test_authenticated_smtp_shows_the_cloud_smtp_plans_block(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;
		update_option( $p . 'mail_delivery', 'smtp' );

		$html    = $this->render_smtp_tab();
		$wrapper = $this->plans_wrapper( $html );

		$this->assertTrue( '' !== $wrapper, 'the plans block carries the delivery condition' );
		$this->assertNotContains( 'display: none', $wrapper, 'the plans block is visible on authenticated SMTP' );
	}

	public function test_the_plans_field_declares_the_delivery_condition(): void {
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();
		$field  = $fields[ $p . 'plans' ];

		$this->assertSame( $p . 'mail_delivery', (string) ( $field['controlled_by'] ?? '' ), 'the plans block is controlled by the delivery choice' );
		$this->assertSame( 'smtp', (string) ( $field['show_when'] ?? '' ), 'the plans block only shows on authenticated SMTP' );
	}

	public function test_the_block_modal_only_renders_the_plans_for_authenticated_smtp(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches( '/isSmtp\s*&&\s*\(\s*!\s*foreignActive\s*\|\|\s*isCloud\s*\)\s*&&\s*el\(\s*DeliveryPlans/', $js, 'the block modal gates the plans on the SMTP delivery and cloud source' );
	}
}
