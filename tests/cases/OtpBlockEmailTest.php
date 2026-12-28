<?php

namespace WcfaTests\Cases;

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtpEmail;
use WcfaTests\Lib\WpTestCase;

/**
 * The OTP e-mail on the Gutenberg/WooCommerce block e-mail path.
 *
 * When WooCommerce's block e-mail editor is enabled, the initial block content
 * must leave the `wp:woocommerce/email-content` placeholder for the dynamic
 * content (with the code) to be injected, and the per-page subject stored in a
 * block must follow the same default copy as the store.
 */
class OtpBlockEmailTest extends WpTestCase {

	/**
	 * Run a callback with WooCommerce's block e-mail editor toggled, restoring
	 * the original option value afterwards.
	 *
	 * @param string   $value    'yes'|'no'.
	 * @param callable $callback Assertions to run.
	 */
	private function withBlockEmailEditor( string $value, callable $callback ): void {
		$original = get_option( 'woocommerce_feature_block_email_editor_enabled', null );

		update_option( 'woocommerce_feature_block_email_editor_enabled', $value, false );

		try {
			$callback();
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_feature_block_email_editor_enabled' );
			} else {
				update_option( 'woocommerce_feature_block_email_editor_enabled', $original, false );
			}
		}
	}

	public function test_the_block_email_template_keeps_the_code(): void {
		$this->withBlockEmailEditor(
			'yes',
			function () {
				$email = new WcForceAuthOtpEmail();
				$ref   = new \ReflectionProperty( $email, 'otp_code' );
				$ref->setAccessible( true );
				$ref->setValue( $email, '654321' );

				$block_template = \Automattic\WooCommerce\Internal\EmailEditor\WCTransactionalEmails\WCTransactionalEmailPostsGenerator::render_block_template_html( $email );

				$this->assertContains( '##WOO_CONTENT##', $block_template, 'the editor template carries the WooCommerce content placeholder' );

				$content = $email->get_block_editor_email_template_content();

				$this->assertContains( '654321', $content, 'the dynamic content carries the code' );
				$this->assertTrue( false !== stripos( $content, 'verific' ), 'the dynamic content carries the verification heading' );
			}
		);
	}

	public function test_a_page_subject_stored_with_the_old_default_follows_the_new_copy(): void {
		$otp = new WcForceAuthOtp( 'x', '2' );

		$otp->use_context( array( 'email_subject' => 'Your access code: {code}' ) );
		$this->assertSame(
			WcForceAuthOtp::default_for( 'email_subject' ),
			$otp->option( 'email_subject' ),
			'a legacy default subject stored on the page migrates to the new copy'
		);
		$otp->clear_context();

		$otp->use_context( array( 'email_subject' => 'My code: {code}' ) );
		$this->assertSame( 'My code: {code}', $otp->option( 'email_subject' ), 'a custom page subject is kept' );
		$otp->clear_context();
	}
}
