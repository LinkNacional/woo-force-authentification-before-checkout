<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use WcfaTests\Lib\WpTestCase;

/**
 * The label column of the SMTP tab carries the description of both blocks, the
 * same sentence the card header shows on the other surfaces.
 */
class SmtpBlockDescriptionTest extends WpTestCase {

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

	public function test_both_smtp_blocks_declare_their_description(): void {
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$fields = ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();

		$this->assertSame(
			WcForceAuthSmtpCopy::delivery_desc(),
			(string) ( $fields[ $p . 'mail_delivery' ]['description'] ?? '' ),
			'the delivery block carries its description'
		);
		$this->assertSame(
			WcForceAuthSmtpCopy::plans_desc(),
			(string) ( $fields[ $p . 'plans' ]['description'] ?? '' ),
			'the plans block carries its description'
		);
	}

	public function test_the_label_column_prints_the_description_of_both_blocks(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;
		update_option( $p . 'mail_delivery', 'smtp' );

		$html = $this->render_smtp_tab();

		$this->assertMatches(
			'/<div class="admin-layout-field-label-desc">\\s*<span class="admin-layout-label">\\s*Delivery options\\s*<\\/span>\\s*<span class="admin-layout-description">\\s*' . preg_quote( WcForceAuthSmtpCopy::delivery_desc(), '/' ) . '\\s*<\\/span>/s',
			$html,
			'the delivery label column shows its description'
		);
		$this->assertMatches(
			'/<div class="admin-layout-field-label-desc">\\s*<span class="admin-layout-label">\\s*Cloud SMTP plans\\s*<\\/span>\\s*<span class="admin-layout-description">\\s*' . preg_quote( WcForceAuthSmtpCopy::plans_desc(), '/' ) . '\\s*<\\/span>/s',
			$html,
			'the plans label column shows its description'
		);
	}
}
