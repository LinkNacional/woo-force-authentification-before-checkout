<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * Once a plan is chosen the three cards give room to one block: the acquired
 * plan and a "View details" link to the Link Nacional account.
 */
class PlanDetailTest extends WpTestCase {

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

	public function test_chosen_plan_hides_the_cards_and_shows_the_detail_block(): void {
		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', 'wcfa-detail-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$html = $this->page_html();

		$this->assertMatches(
			'/<div class="wcfa-plans" hidden>/',
			$html,
			'the three cards are hidden once a plan is chosen'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__detail"[^>]*>/',
			$html,
			'the detail block is rendered'
		);
		$this->assertContains( 'Starter SMTP 50k', $html, 'the detail block names the acquired plan' );
		$this->assertContains( 'https://cliente.linknacional.com.br/', $html, 'the detail link points to the Link Nacional account' );
		$this->assertContains( 'View details', $html, 'the detail link has its own label' );
		$this->assertContains( 'data-wcfa-plan-cancel', $html, 'the cancel control is still offered' );
	}

	public function test_without_a_chosen_plan_the_cards_stay_and_the_detail_is_hidden(): void {
		$html = $this->page_html();

		$this->assertMatches(
			'/<div class="wcfa-plans">/',
			$html,
			'the cards are visible without a choice'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__detail"[^>]*hidden/',
			$html,
			'the detail block starts hidden'
		);
	}

	public function test_script_data_carries_the_detail_url_and_label(): void {
		$data = WcForceAuthPlanCheckout::script_data( 'store' );

		$this->assertSame( 'https://cliente.linknacional.com.br/', $data['detailsUrl'] ?? '', 'the script knows where the detail link goes' );
		$this->assertNotEmpty( $data['i18n']['viewDetails'] ?? '', 'the detail link has a label' );
	}

	public function test_both_surfaces_implement_the_detail_block(): void {
		$admin_js  = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block_js  = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$admin_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertContains( 'wcfa-plans__detail', $admin_js, 'admin script toggles the detail block' );
		$this->assertContains( 'wcfa-block-smtp__detail', $block_js, 'block script renders the detail block' );
		$this->assertContains( 'wcfa-plans__detail', $admin_css, 'admin detail block has styles' );
		$this->assertContains( 'wcfa-block-smtp__detail', $block_css, 'block detail block has styles' );
	}
}
