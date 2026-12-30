<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * The purchase dialog shows an example on every empty field.
 *
 * The examples follow the language of the interface: an English screen (John /
 * Doe / john@example.com) and a Portuguese one (Ana / Silva) never see a name
 * from another language, and the domain hint repeats the same example.
 */
class PlanPlaceholderTest extends WpTestCase {

	public function test_the_email_placeholder_is_a_plain_example(): void {
		foreach ( array( 'store', 'block' ) as $scope ) {
			$i18n = WcForceAuthPlanCheckout::script_data( $scope )['i18n'];

			$this->assertSame(
				__( 'john@example.com', 'woo-force-authentification-before-checkout' ),
				(string) ( $i18n['emailPlaceholder'] ?? '' ),
				$scope . ' shows a plain example e-mail'
			);
		}
	}

	public function test_the_other_examples_are_kept(): void {
		$i18n = WcForceAuthPlanCheckout::script_data( 'store' )['i18n'];

		$this->assertSame( __( 'John', 'woo-force-authentification-before-checkout' ), (string) ( $i18n['firstNamePlaceholder'] ?? '' ), 'first name example' );
		$this->assertSame( __( 'Doe', 'woo-force-authentification-before-checkout' ), (string) ( $i18n['lastNamePlaceholder'] ?? '' ), 'last name example' );
		$this->assertSame( __( 'www.example.com', 'woo-force-authentification-before-checkout' ), (string) ( $i18n['domainPlaceholder'] ?? '' ), 'domain example' );
	}

	public function test_the_examples_are_translatable(): void {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthPlanCheckout.php' );

		foreach ( array( 'John', 'Doe', 'john@example.com', 'www.example.com' ) as $example ) {
			$this->assertMatches(
				"/__\\(\\s*'" . preg_quote( $example, '/' ) . "'/",
				$source,
				'the example ' . $example . ' goes through the text domain'
			);
		}
	}

	public function test_the_domain_copy_uses_the_same_example(): void {
		$this->assertMatches(
			'/www\.example\.com/',
			(string) ( WcForceAuthPlanCheckout::script_data( 'store' )['i18n']['domainHint'] ?? '' ),
			'the domain hint repeats the example of the field'
		);
		$this->assertNotContains(
			'www.site.com.br',
			(string) ( WcForceAuthPlanCheckout::script_data( 'store' )['i18n']['domainHint'] ?? '' ),
			'the hint does not point at another host'
		);
	}
}
