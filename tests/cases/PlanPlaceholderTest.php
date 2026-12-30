<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * The purchase dialog shows an example on every empty field: the example has
 * to be an obvious e-mail (exemplo@email.com), not a site address that looks
 * like a real customer domain.
 */
class PlanPlaceholderTest extends WpTestCase {

	public function test_the_email_placeholder_is_a_plain_example(): void {
		foreach ( array( 'store', 'block' ) as $scope ) {
			$i18n = WcForceAuthPlanCheckout::script_data( $scope )['i18n'];

			$this->assertSame(
				'exemplo@email.com',
				(string) ( $i18n['emailPlaceholder'] ?? '' ),
				$scope . ' shows a plain example e-mail'
			);
		}
	}

	public function test_the_other_examples_are_kept(): void {
		$i18n = WcForceAuthPlanCheckout::script_data( 'store' )['i18n'];

		$this->assertSame( 'Ana', (string) ( $i18n['firstNamePlaceholder'] ?? '' ), 'first name example' );
		$this->assertSame( 'Silva', (string) ( $i18n['lastNamePlaceholder'] ?? '' ), 'last name example' );
		$this->assertSame( 'www.site.com.br', (string) ( $i18n['domainPlaceholder'] ?? '' ), 'domain example' );
	}
}
