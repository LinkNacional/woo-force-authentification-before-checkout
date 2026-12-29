<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * "Finish purchase" asks for confirmation before leaving the site: the customer
 * is about to be redirected to the Link Nacional environment.
 */
class PlanFinishConfirmTest extends WpTestCase {

	public function test_script_data_carries_the_redirect_confirmation_text(): void {
		foreach ( array( 'store', 'block' ) as $scope ) {
			$data = WcForceAuthPlanCheckout::script_data( $scope );

			$this->assertNotEmpty(
				(string) ( $data['i18n']['confirmFinish'] ?? '' ),
				$scope . ' carries the text of the redirect confirmation'
			);
		}
	}

	public function test_the_confirmation_names_the_link_nacional_environment(): void {
		$text = strtolower( (string) ( WcForceAuthPlanCheckout::script_data( 'store' )['i18n']['confirmFinish'] ?? '' ) );

		$this->assertContains( 'link nacional', $text, 'the confirmation names the destination' );
		$this->assertContains( 'secure', $text, 'the confirmation reassures that the redirect is secure' );
	}

	public function test_both_surfaces_ask_before_submitting_the_checkout(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'confirmFinish', $admin, 'the admin dialog uses the confirmation text' );
		$this->assertContains( 'window.confirm', $admin, 'the admin dialog asks for confirmation' );
		$this->assertContains( 'confirmFinish', $block, 'the block dialog uses the confirmation text' );
		$this->assertContains( 'window.confirm', $block, 'the block dialog asks for confirmation' );

		$this->assertMatches(
			'/if \([^)]*windows?\.confirm\([^)]*\)[^)]*\)\s*\{?[^}]*return;/s',
			$admin . $block,
			'a declined confirmation stops the checkout'
		);
	}
}
