<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use WcfaTests\Lib\WpTestCase;

/**
 * "Finish purchase" must never leave the site with missing fields: the button
 * is disabled while anything is missing (no click, no keyboard submit) and the
 * server refuses an incomplete form before any token is issued for WHMCS.
 */
class PlanFinishGuardTest extends WpTestCase {

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	public function test_an_empty_form_never_gets_a_checkout_token(): void {
		$this->as_admin();

		WcForceAuthPlanCheckout::cancel( 'store' );

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '120093', '', '', '', '', '' );

		$this->assertTrue( empty( $result['success'] ), 'the server refuses the empty form' );
		$this->assertTrue( empty( $result['token'] ), 'no token is issued for the WHMCS redirect' );
		$this->assertSame( array(), WcForceAuthPlanCheckout::chosen( 'store' ), 'the plan is not marked as chosen' );
	}

	public function test_every_missing_field_alone_blocks_the_token(): void {
		$this->as_admin();

		$fields = array(
			'plan'    => array( '', 'www.site1.com.br', 'a@b.com', 'Ana', 'Silva', 'BR' ),
			'domain'  => array( '120093', '', 'a@b.com', 'Ana', 'Silva', 'BR' ),
			'email'   => array( '120093', 'www.site1.com.br', '', 'Ana', 'Silva', 'BR' ),
			'first'   => array( '120093', 'www.site1.com.br', 'a@b.com', '', 'Silva', 'BR' ),
			'last'    => array( '120093', 'www.site1.com.br', 'a@b.com', 'Ana', '', 'BR' ),
			'country' => array( '120093', 'www.site1.com.br', 'a@b.com', 'Ana', 'Silva', '' ),
		);

		foreach ( $fields as $label => $values ) {
			$result = WcForceAuthPlanCheckout::validate_email( 'store', $values[0], $values[1], $values[2], $values[3], $values[4], $values[5] );

			$this->assertTrue( empty( $result['success'] ), 'missing ' . $label . ' blocks the token' );
		}
	}

	public function test_an_incomplete_form_is_never_remembered(): void {
		$this->as_admin();

		WcForceAuthPlanCheckout::remember(
			'store',
			array(
				'product_id' => '120093',
				'plan_name'  => 'Growth SMTP 200K',
				'firstname'  => 'Ana',
				'lastname'   => 'Silva',
				'email'      => 'wcfa-remember-' . uniqid() . '@wpengine.local',
				'domain'     => 'www.site9.com.br',
				'country'    => 'BR',
			)
		);

		$stored = WcForceAuthPlanCheckout::resumed( 'store' );

		$this->assertSame( 'Ana', (string) ( $stored['firstname'] ?? '' ), 'a complete form is remembered' );

		// An incomplete submit must never clobber the stored form with blanks.
		$partial = WcForceAuthPlanCheckout::remember( 'store', array( 'product_id' => '120093' ) );

		$this->assertSame( 'Ana', (string) ( WcForceAuthPlanCheckout::resumed( 'store' )['firstname'] ?? '' ), 'a partial record never overwrites the stored one' );
		$this->assertSame( 'Ana', (string) ( $partial['firstname'] ?? '' ), 'the stored form is handed back instead' );
	}

	public function test_the_admin_finish_button_is_disabled_while_the_form_is_incomplete(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'planComplete', $admin, 'the screen knows when the form is complete' );
		$this->assertMatches(
			'/planComplete[\s\S]{0,400}checkout-submit[\s\S]{0,200}disabled/',
			$admin,
			'the finish button is disabled while a field is missing'
		);
		$this->assertMatches(
			'/\$modal\.on\(\s*\'submit\'[\s\S]{0,200}preventDefault/',
			$admin,
			'a native submit of the dialog form does not leave the page'
		);
	}

	public function test_the_block_finish_button_is_disabled_while_the_form_is_incomplete(): void {
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'canFinish', $block, 'the block knows when the form is complete' );
		$this->assertMatches(
			'/disabled:\s*!\s*canFinish/',
			$block,
			'the block finish button is disabled while a field is missing'
		);
		$this->assertMatches(
			'/planFormComplete\(\s*\{[\s\S]{0,240}?country:\s*country/',
			$block,
			'every field of the form feeds the completeness check'
		);
		$this->assertMatches(
			'/onSubmit:\s*function[\s\S]{0,400}?event\.preventDefault\(\)/',
			$block,
			'the block form does not submit natively'
		);
	}

	public function test_both_styles_gray_the_disabled_finish_button(): void {
		$base = WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/';

		foreach ( array( 'wc-force-auth-admin-settings.css', 'wc-force-auth-block-panel.css' ) as $file ) {
			$css = (string) file_get_contents( $base . $file );

			$this->assertMatches(
				'/wcfa-plan-modal__finish\[disabled\][\s\S]{0,200}(opacity|background)/',
				$css,
				$file . ' grays the disabled finish button'
			);
		}
	}
}
