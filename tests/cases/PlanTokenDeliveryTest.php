<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * Delivery contract of the plan token: the WHMCS plan ids map to the right
 * cards, the token survives the payment window, a failed credential save does
 * not burn the token and a retry of an already delivered token is reported as
 * such.
 */
class PlanTokenDeliveryTest extends WpTestCase {

	/** Test AES-256-GCM key (64 hex chars). */
	private const TEST_KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

	public function setUp(): void {
		parent::setUp();

		add_filter(
			'wc_force_auth_plan_key',
			static function () {
				return self::TEST_KEY;
			}
		);
	}

	public function tearDown(): void {
		remove_all_filters( 'wc_force_auth_plan_key' );

		parent::tearDown();
	}

	/**
	 * Issue a token through the public flow.
	 *
	 * @param string $scope  store|block.
	 * @param string $pid    Card product id.
	 * @param string $domain Domain.
	 * @return array{token:string,email:string}
	 */
	private function issue( string $scope, string $pid, string $domain = 'www.site1.com.br' ): array {
		$email = $this->trackEmail( 'wcfa-delivery-' . uniqid() . '@wpengine.local' );

		$validated = WcForceAuthPlanCheckout::validate_email( $scope, $pid, $domain, $email, 'Ana', 'Silva', 'BR' );

		return array(
			'token' => (string) ( $validated['token'] ?? '' ),
			'email' => $email,
		);
	}

	/**
	 * Build a complete plan-token body.
	 *
	 * @param string $token Token.
	 * @param string $email Email.
	 * @param string $pid   Product id.
	 * @return array<string,string>
	 */
	private function body( string $token, string $email, string $pid ): array {
		return array(
			'token'         => $token,
			'domain'        => 'www.site1.com.br',
			'email'         => $email,
			'product_id'    => $pid,
			'smtp_host'     => 'smtp.linknacional.com.br',
			'smtp_user'     => 'no-reply@www.site1.com.br',
			'smtp_password' => 'secret-smtp',
			'smtp_port'     => '465',
		);
	}

	public function test_the_card_pids_follow_the_whmcs_products(): void {
		$expected = array(
			'51920'  => 192,
			'110095' => 195,
			'120093' => 193,
		);

		foreach ( $expected as $card => $pid ) {
			$issued  = $this->issue( 'store', (string) $card );
			$payload = WcForceAuthPlanCheckout::decrypt_token( $issued['token'] );

			$this->assertTrue( is_array( $payload ), 'card ' . $card . ' decrypts' );
			$this->assertSame( $pid, (int) ( $payload['pid'] ?? 0 ), 'card ' . $card . ' maps to WHMCS pid ' . $pid );
		}
	}

	public function test_the_token_lives_long_enough_for_the_payment(): void {
		$issued  = $this->issue( 'store', '51920' );
		$payload = WcForceAuthPlanCheckout::decrypt_token( $issued['token'] );
		$stored  = get_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

		$this->assertTrue( is_array( $payload ), 'the token decrypts' );
		$this->assertSame(
			WcForceAuthPlanCheckout::TOKEN_TTL_MINUTES * 60,
			(int) ( $payload['exp'] ?? 0 ) - (int) ( $payload['iat'] ?? 0 ),
			'the payload keeps the contract window'
		);
		$this->assertGreaterThan(
			time() + 6 * 24 * 60 * 60,
			(int) ( $stored['expires_at'] ?? 0 ),
			'the stored token outlives a boleto payment'
		);
	}

	public function test_a_failed_credential_save_does_not_consume_the_token(): void {
		$issued = $this->issue( 'store', '51920' );
		$body   = $this->body( $issued['token'], $issued['email'], '51920' );

		// A password made only of line breaks sanitizes to empty, so the save
		// fails after the route already matched the token.
		$body['smtp_password'] = "\r\n";

		$request = new \WP_REST_Request( 'POST', '/' . WcForceAuthOtp::REST_NAMESPACE . '/plan-token' );

		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$failed = ( new WcForceAuthPlanCheckout() )->rest_validate_token( $request );

		$this->assertSame( 500, $failed->get_status(), 'a failed save is an error' );
		$this->assertSame( 'smtp_save_failed', (string) ( $failed->get_data()['code'] ?? '' ), 'the route reports the save failure' );
		$this->assertTrue( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'the token survives the failed save' );

		$ok = Wp::rest( '/plan-token', $this->body( $issued['token'], $issued['email'], '51920' ) );

		$this->assertSame( 200, $ok->get_status(), 'the token can still deliver the credentials' );
		$this->assertTrue( ! empty( $ok->get_data()['smtpSaved'] ), 'the credentials are saved on the retry' );
	}

	public function test_a_delivered_token_reports_already_delivered_on_retry(): void {
		$issued = $this->issue( 'store', '51920' );

		$first = Wp::rest( '/plan-token', $this->body( $issued['token'], $issued['email'], '51920' ) );

		$this->assertSame( 200, $first->get_status(), 'the first delivery succeeds' );

		$again = Wp::rest( '/plan-token', $this->body( $issued['token'], $issued['email'], '51920' ) );

		$this->assertSame( 409, $again->get_status(), 'the retry is a conflict, not an invalid token' );
		$this->assertSame( 'already_delivered', (string) ( $again->get_data()['code'] ?? '' ), 'the retry says the token was already delivered' );
	}

	public function test_an_expired_token_reports_its_own_code(): void {
		$issued = $this->issue( 'store', '51920' );
		$option = WcForceAuthPlanCheckout::token_option( 'store' );
		$stored = get_option( $option );

		$stored['expires_at'] = time() - 10;
		update_option( $option, $stored, false );

		$response = Wp::rest( '/plan-token', $this->body( $issued['token'], $issued['email'], '51920' ) );

		$this->assertSame( 403, $response->get_status(), 'an expired token is refused' );
		$this->assertSame( 'token_expired', (string) ( $response->get_data()['code'] ?? '' ), 'the refusal names the expiry' );
	}
}
