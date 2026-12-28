<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The old "Email delivery" notice above the save button was replaced by the
 * SMTP delivery/source blocks, so the screen no longer prints it.
 */
class NoDeliveryNoticeTest extends WpTestCase {

	public function test_the_screen_prints_no_email_delivery_notice(): void {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = ob_get_clean();

		$this->assertNotContains( 'admin-layout-save-notice', $html, 'the old delivery notice is gone' );
		$this->assertNotContains( 'Fluent SMTP', $html, 'the SMTP plugin recommendation is gone' );
	}
}
