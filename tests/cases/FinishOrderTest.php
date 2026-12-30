<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Finish Order" control sits next to "Show SMTP plans" once the customer
 * clicked "Finish purchase": the last form is stored in an option, so a refresh
 * keeps the way back to the checkout, and the button steps out when the three
 * Cloud SMTP credentials arrive.
 */
class FinishOrderTest extends WpTestCase {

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

	public function test_the_copy_helper_exposes_the_finish_order_label(): void {
		$this->assertTrue(
			method_exists( WcForceAuthSmtpCopy::class, 'finish_order' ),
			'the copy helper exposes the label'
		);
		$this->assertSame( 'Finish Order', WcForceAuthSmtpCopy::finish_order(), 'the label matches the copy' );
		$this->assertSame(
			WcForceAuthSmtpCopy::finish_order(),
			WcForceAuthPlanCheckout::script_data( 'store' )['i18n']['finishOrder'] ?? '',
			'the site screen payload carries the label'
		);
		$this->assertSame(
			WcForceAuthSmtpCopy::finish_order(),
			WcForceAuthSmtpCopy::for_block()['finishOrder'] ?? '',
			'the block payload carries the label'
		);
	}

	public function test_the_last_form_is_stored_per_surface(): void {
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'remember' ), 'the flow stores the last form' );
		$this->assertTrue(
			WcForceAuthPlanCheckout::resume_option( 'store' ) !== WcForceAuthPlanCheckout::resume_option( 'block' ),
			'each surface keeps its own form'
		);

		WcForceAuthPlanCheckout::remember(
			'store',
			array(
				'product_id' => '51920',
				'plan_name'  => 'Starter SMTP 50k',
				'firstname'  => 'Ana',
				'lastname'   => 'Silva',
				'email'      => 'ana@wpengine.local',
				'domain'     => 'www.site1.com.br',
				'country'    => 'br',
			)
		);

		$stored = WcForceAuthPlanCheckout::resumed( 'store' );

		$this->assertSame( '51920', (string) ( $stored['product_id'] ?? '' ), 'the product id is kept' );
		$this->assertSame( 'Starter SMTP 50k', (string) ( $stored['plan_name'] ?? '' ), 'the plan name is kept' );
		$this->assertSame( 'Ana', (string) ( $stored['firstname'] ?? '' ), 'the first name is kept' );
		$this->assertSame( 'Silva', (string) ( $stored['lastname'] ?? '' ), 'the last name is kept' );
		$this->assertSame( 'ana@wpengine.local', (string) ( $stored['email'] ?? '' ), 'the e-mail is kept' );
		$this->assertSame( 'www.site1.com.br', (string) ( $stored['domain'] ?? '' ), 'the domain is kept' );
		$this->assertSame( 'BR', (string) ( $stored['country'] ?? '' ), 'the country is stored uppercase' );
		$this->assertSame( array(), WcForceAuthPlanCheckout::resumed( 'block' ), 'the block surface stays untouched' );
	}

	public function test_the_payload_hands_the_remembered_form_to_the_scripts(): void {
		WcForceAuthPlanCheckout::remember(
			'store',
			array(
				'product_id' => '51920',
				'plan_name'  => 'Starter SMTP 50k',
				'firstname'  => 'Ana',
				'lastname'   => 'Silva',
				'email'      => 'ana@wpengine.local',
				'domain'     => 'www.site1.com.br',
				'country'    => 'BR',
			)
		);

		$data = WcForceAuthPlanCheckout::script_data( 'store' );

		$this->assertNotEmpty( (string) ( $data['resumeAction'] ?? '' ), 'the payload carries the resume action' );
		$this->assertNotEmpty( (string) ( $data['resumeNonce'] ?? '' ), 'the payload carries the resume nonce' );
		$this->assertSame( '51920', (string) ( $data['resumed']['product_id'] ?? '' ), 'the payload carries the stored form' );
		$this->assertSame( 'ana@wpengine.local', (string) ( $data['resumed']['email'] ?? '' ), 'the payload carries the stored e-mail' );
	}

	public function test_the_detail_bar_renders_the_finish_order_button_with_its_separator(): void {
		WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', 'wcfa-finish-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$html = $this->page_html();

		$this->assertContains( 'data-wcfa-plan-finish-order', $html, 'the detail bar has the finish order button' );
		$this->assertMatches(
			'/data-wcfa-plan-switch[\s\S]{0,400}data-wcfa-plan-finish-order|data-wcfa-plan-finish-order[\s\S]{0,400}data-wcfa-plan-switch/',
			$html,
			'the button sits next to the plans switch'
		);
		$this->assertContains( WcForceAuthSmtpCopy::finish_order(), $html, 'the button carries its label' );
		$this->assertMatches(
			'/<span[^>]*class="wcfa-plans__sep"[^>]*data-wcfa-plan-finish-sep[^>]*>\|</',
			$html,
			'the button has its own bar'
		);
	}

	public function test_a_chosen_plan_alone_keeps_the_shortcuts_available(): void {
		$base  = WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/';
		$admin = (string) file_get_contents( $base . 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( $base . 'Admin/js/wc-force-auth-block-panel.js' );

		// A purchase attempt writes the chosen plan; the last form is a second
		// record that can be missing (another tab, a cleared option). The way
		// back to the checkout cannot depend on it alone.
		$this->assertMatches(
			'/function purchasePending\([^)]*\) \{[\s\S]{0,500}?chosen/',
			$admin,
			'the site screen treats a chosen plan as a pending purchase'
		);
		$this->assertMatches(
			'/pendingPurchase[\s\S]{0,200}chosen|chosen[\s\S]{0,200}pendingPurchase/',
			$block,
			'the block editor treats a chosen plan as a pending purchase'
		);
	}

	public function test_the_shortcut_reads_the_chosen_plan_when_the_form_is_missing(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertMatches(
			'/cfg\.resumed[\s\S]{0,600}cfg\.chosen/',
			$admin,
			'the dialog falls back to the chosen plan when no form was remembered'
		);
	}

	public function test_both_surfaces_save_the_form_on_finish_purchase_and_hide_after_the_credentials(): void {
		$base  = WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/';
		$admin = (string) file_get_contents( $base . 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( $base . 'Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'resumeAction', $js, $name . ' saves the form on finish purchase' );
			$this->assertContains( 'resumeNonce', $js, $name . ' sends the nonce of the resume action' );
			$this->assertContains( 'data-wcfa-plan-finish-order', $js, $name . ' renders the finish order control' );
			$this->assertContains( 'data-wcfa-plan-finish-sep', $js, $name . ' toggles the bar with the control' );
			$this->assertContains( 'finishOrder', $js, $name . ' reads the label from the payload' );
		}

		$this->assertContains( 'data-wcfa-password-length', $admin, 'the site screen treats a stored password as filled' );
		$this->assertContains( 'hasPassword', $block, 'the block treats a stored password as filled' );
	}
}
