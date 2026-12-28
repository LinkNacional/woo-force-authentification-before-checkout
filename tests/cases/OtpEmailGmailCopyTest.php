<?php

namespace WcfaTests\Cases;

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use WcfaTests\Lib\Mailpit;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * Gmail's "Copy code" heuristics: the OTP email must say "verification code"
 * around the code and go out as multipart/alternative with a text/plain part
 * that carries the code on its own line.
 */
class OtpEmailGmailCopyTest extends WpTestCase {

	private const TEST_EMAIL = 'dev-email@wpengine.local';

	public function test_default_copy_names_a_verification_code(): void {
		delete_option( WcForceAuthOtp::OPTION_PREFIX . 'email_subject' );
		delete_option( WcForceAuthOtp::OPTION_PREFIX . 'email_heading' );

		$subject = (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'email_subject' );
		$heading = (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'email_heading' );

		$this->assertTrue( false !== stripos( $subject, 'verific' ), 'default subject carries the verification keyword' );
		$this->assertTrue( false !== stripos( $heading, 'verific' ), 'default heading carries the verification keyword' );
		$this->assertContains( '{code}', $subject, 'subject keeps the {code} token' );
	}

	public function test_a_stored_legacy_default_follows_the_new_copy(): void {
		$legacy_subject = 'Your access code: {code}';
		$legacy_heading = 'Your access code';

		$this->assertSame(
			WcForceAuthOtp::default_for( 'email_subject' ),
			WcForceAuthOtp::normalize_stored_value( 'email_subject', $legacy_subject ),
			'legacy subject default migrates to the new copy'
		);
		$this->assertSame(
			WcForceAuthOtp::default_for( 'email_heading' ),
			WcForceAuthOtp::normalize_stored_value( 'email_heading', $legacy_heading ),
			'legacy heading default migrates to the new copy'
		);

		update_option( WcForceAuthOtp::OPTION_PREFIX . 'email_subject', $legacy_subject, false );
		$this->assertSame(
			WcForceAuthOtp::default_for( 'email_subject' ),
			get_option( WcForceAuthOtp::OPTION_PREFIX . 'email_subject' ),
			'the stored legacy subject reads back as the new default'
		);
	}

	public function test_the_email_is_sent_as_multipart_alternative_with_a_plain_part(): void {
		$subject = $this->useUniqueSubject();

		Wp::setOtpConfig(
			array(
				'enable_type'   => 'register_and_login',
				'code_length'   => '6',
				'email_subject' => $subject,
			)
		);

		$this->assertSame( 200, $this->sendCode( self::TEST_EMAIL )->get_status(), 'send-code 200' );

		$received = Mailpit::waitFor( static fn() => null !== Mailpit::find( $subject ) );
		$this->assertTrue( $received, 'the OTP email arrived' );

		$message = Mailpit::find( $subject );
		$this->assertNotEmpty( $message, 'the OTP email is present in Mailpit' );

		$headers = Mailpit::headers( $message['ID'] );
		$ctype   = $headers['Content-Type'][0] ?? '';

		$this->assertTrue(
			(bool) preg_match( '/^multipart\/alternative\b/i', $ctype ),
			'the OTP email is multipart/alternative, got: ' . $ctype
		);

		$code = Mailpit::code( $message, 6 );
		$this->assertNotEmpty( $code, 'the code is present in the email' );

		$this->assertMatches(
			'/(?m)^\s*' . preg_quote( (string) $code, '/' ) . '\s*$/',
			Mailpit::text( $message ),
			'the plain-text part carries the code on its own line'
		);
		$this->assertContains( (string) $code, (string) ( $message['HTML'] ?? '' ), 'the HTML part carries the code' );
	}
}
