<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * Inside the chosen-plan block the customer sees the details they filled in
 * the purchase flow: first name, last name, e-mail, domain and country.
 */
class PlanDetailFieldsTest extends WpTestCase {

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

	public function test_the_chosen_plan_keeps_the_filled_identity_fields(): void {
		$email = 'wcfa-fields-' . uniqid() . '@wpengine.local';

		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );

		$chosen = WcForceAuthPlanCheckout::chosen( 'store' );

		$this->assertSame( 'Ana', (string) ( $chosen['firstname'] ?? '' ), 'the chosen plan keeps the first name' );
		$this->assertSame( 'Silva', (string) ( $chosen['lastname'] ?? '' ), 'the chosen plan keeps the last name' );
		$this->assertSame( $email, (string) ( $chosen['email'] ?? '' ), 'the chosen plan keeps the e-mail' );
		$this->assertSame( 'www.site1.com.br', (string) ( $chosen['domain'] ?? '' ), 'the chosen plan keeps the domain' );
		$this->assertSame( 'BR', (string) ( $chosen['country'] ?? '' ), 'the chosen plan keeps the country' );
	}

	public function test_the_admin_detail_block_lists_the_filled_fields(): void {
		$email = 'wcfa-fields-' . uniqid() . '@wpengine.local';
		$countries = WcForceAuthPlanCheckout::countries();
		$br        = (string) ( $countries['BR'] ?? 'BR' );

		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );

		$html = $this->page_html();

		$this->assertMatches( '/<div class="wcfa-plans__fields"[^>]*>/', $html, 'the detail block renders the fields container' );
		$this->assertMatches(
			'/<div class="wcfa-plans__field">\s*<span class="wcfa-plans__field-label">First name<\/span>\s*<span class="wcfa-plans__field-value"[^>]*data-field="chosen-firstname"[^>]*>Ana</',
			$html,
			'the first name is shown with its label'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__field">\s*<span class="wcfa-plans__field-label">Last name<\/span>\s*<span class="wcfa-plans__field-value"[^>]*data-field="chosen-lastname"[^>]*>Silva</',
			$html,
			'the last name is shown with its label'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__field">\s*<span class="wcfa-plans__field-label">E-mail<\/span>\s*<span class="wcfa-plans__field-value"[^>]*data-field="chosen-email"[^>]*>' . preg_quote( $email, '/' ) . '</',
			$html,
			'the e-mail is shown with its label'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__field">\s*<span class="wcfa-plans__field-label">Domain<\/span>\s*<span class="wcfa-plans__field-value"[^>]*data-field="chosen-domain"[^>]*>www\.site1\.com\.br</',
			$html,
			'the domain is shown with its label'
		);
		$this->assertMatches(
			'/<div class="wcfa-plans__field">\s*<span class="wcfa-plans__field-label">Country<\/span>\s*<span class="wcfa-plans__field-value"[^>]*data-field="chosen-country"[^>]*>' . preg_quote( $br, '/' ) . '</',
			$html,
			'the country is shown with its label'
		);
	}

	public function test_the_admin_script_updates_the_fields_after_the_purchase(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'chosen-firstname', $js, 'admin script fills the first name' );
		$this->assertContains( 'chosen-lastname', $js, 'admin script fills the last name' );
		$this->assertContains( 'chosen-email', $js, 'admin script fills the e-mail' );
		$this->assertContains( 'chosen-domain', $js, 'admin script fills the domain' );
		$this->assertContains( 'chosen-country', $js, 'admin script fills the country' );
	}

	public function test_the_block_panel_lists_the_filled_fields(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'wcfa-block-smtp__fields', $js, 'the block detail block renders the fields container' );
		$this->assertContains( 'wcfa-block-smtp__field-label', $js, 'each block field carries its label' );
		$this->assertContains( 'labelFirstName', $js, 'the block reads the first name label from the flow' );
		$this->assertContains( 'labelCountry', $js, 'the block reads the country label from the flow' );
		$this->assertContains( 'chosen-firstname', $js, 'the block shows the first name' );
		$this->assertContains( 'chosen-lastname', $js, 'the block shows the last name' );
		$this->assertContains( 'chosen-email', $js, 'the block shows the e-mail' );
		$this->assertContains( 'chosen-domain', $js, 'the block shows the domain' );
		$this->assertContains( 'chosen-country', $js, 'the block shows the country' );
	}

	public function test_the_fields_are_stacked_one_per_line_with_labels(): void {
		$admin_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block_css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches(
			'/\.wcfa-plans__fields\s*\{[^}]*flex-direction:\s*column/s',
			$admin_css,
			'the admin fields stack one per line'
		);
		$this->assertContains( '.wcfa-plans__field-label', $admin_css, 'the admin fields have a label style' );
		$this->assertMatches(
			'/\.wcfa-block-smtp__fields\s*\{[^}]*flex-direction:\s*column/s',
			$block_css,
			'the block fields stack one per line'
		);
		$this->assertContains( '.wcfa-block-smtp__field-label', $block_css, 'the block fields have a label style' );
	}
}
