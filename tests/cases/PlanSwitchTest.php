<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Cancel plan" control became a switch: it only shows or hides the SMTP
 * plan cards, without touching the stored choice.
 */
class PlanSwitchTest extends WpTestCase {

	public function setUp(): void {
		parent::setUp();

		WcForceAuthPlanCheckout::cancel( 'store' );
		WcForceAuthPlanCheckout::cancel( 'block' );
	}

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	private function page_html(): string {
		$this->as_admin();

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		return $html;
	}

	public function test_the_detail_block_has_a_switch_instead_of_the_cancel_button(): void {
		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', 'wcfa-switch-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$html = $this->page_html();

		$this->assertContains( 'data-wcfa-plan-switch', $html, 'the switch is rendered' );
		$this->assertNotContains( 'type="checkbox"', $html, 'the switch has no checkbox knob' );
		$this->assertMatches(
			'/<button[^>]*data-wcfa-plan-switch[^>]*>/',
			$html,
			'the switch is a text button'
		);
		$this->assertContains( 'wcfa-plans__sep', $html, 'the detail items are separated by a bar' );
		$this->assertMatches( '/<span[^>]*class="wcfa-plans__sep"[^>]*>\|</', $html, 'the bar itself is rendered' );
		$this->assertNotContains( 'data-wcfa-plan-cancel', $html, 'the cancel button is gone' );
		$this->assertTrue(
			method_exists( WcForceAuthSmtpCopy::class, 'switch_plans' ),
			'the copy helper exposes the switch label'
		);
		$this->assertContains( WcForceAuthSmtpCopy::switch_plans(), $html, 'the switch carries its label' );
		$this->assertMatches( '/<div class="wcfa-plans" hidden>/', $html, 'the cards stay hidden with a chosen plan' );
	}

	public function test_without_a_chosen_plan_the_switch_is_hidden_with_the_detail(): void {
		$html = $this->page_html();

		$this->assertMatches( '/<div class="wcfa-plans__detail"[^>]*hidden/', $html, 'the detail block starts hidden' );
		$this->assertMatches( '/<div class="wcfa-plans">/', $html, 'the cards are visible without a choice' );
	}

	public function test_script_data_carries_the_switch_label(): void {
		$data = WcForceAuthPlanCheckout::script_data( 'store' );

		$this->assertNotEmpty( $data['i18n']['switchPlans'] ?? '', 'the switch has a label in the payload' );
		$this->assertNotEmpty( $data['i18n']['switchPlansHide'] ?? '', 'the switch has a label for the visible state' );
	}

	public function test_the_switch_label_flips_between_show_and_hide(): void {
		$this->assertTrue(
			method_exists( WcForceAuthSmtpCopy::class, 'hide_plans' ),
			'the copy helper exposes the visible-state label'
		);
		$this->assertTrue(
			WcForceAuthSmtpCopy::switch_plans() !== WcForceAuthSmtpCopy::hide_plans(),
			'show and hide are different sentences'
		);

		$admin_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin_js, 'block' => $block_js ) as $name => $js ) {
			$this->assertContains( 'switchPlansHide', $js, $name . ' reads the visible-state label' );
		}
	}

	public function test_scripts_toggle_the_cards_and_never_call_cancel(): void {
		$admin_js  = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block_js  = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin_js, 'block' => $block_js ) as $name => $js ) {
			$this->assertContains( 'data-wcfa-plan-switch', $js, $name . ' wires the switch' );
			$this->assertNotContains( 'data-wcfa-plan-cancel', $js, $name . ' no longer wires a cancel button' );
			$this->assertNotContains( 'cancelAction', $js, $name . ' no longer calls the cancel action' );
		}
	}

	public function test_the_block_renders_the_detail_separators(): void {
		$block_js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'wcfa-block-smtp__sep', $block_js, 'block renders the detail separators' );
		$this->assertSame( 2, substr_count( $block_js, "'wcfa-block-smtp__sep'" ), 'a bar separates the link and the switch, and the finish order control' );
	}

	public function test_styles_exist_for_the_switch_on_both_surfaces(): void {
		$admin_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertContains( 'wcfa-plans__switch', $admin_css, 'admin switch has styles' );
		$this->assertContains( 'wcfa-block-smtp__switch', $block_css, 'block switch has styles' );
		$this->assertNotContains( 'input[type="checkbox"]', $admin_css, 'admin has no checkbox knob left' );
		$this->assertNotContains( 'input[type="checkbox"]', $block_css, 'block has no checkbox knob left' );
		$this->assertNotContains( 'wcfa-plans__cancel', $admin_css, 'the admin cancel styles are gone' );
		$this->assertNotContains( 'wcfa-block-smtp__cancel', $block_css, 'the block cancel styles are gone' );
	}
}
