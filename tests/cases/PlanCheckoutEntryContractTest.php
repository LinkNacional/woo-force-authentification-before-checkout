<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * Contract of the SMTP purchase entry: form POST to the WHMCS entry route,
 * shared server key, AES-256-GCM payload and single-use jti per click.
 */
class PlanCheckoutEntryContractTest extends WpTestCase {

	/** Server key shared with WHMCS (prod and homolog). */
	private const SERVER_KEY = 'f17b0f25995e0ea18db674831faf81bf156a49adbf86f0438da5f917931a93fb';

	/** Fixed AEAD context required by the token contract. */
	private const AAD = 'lkn-smtp-checkout:v1';

	/** Entry route that receives the form POST. */
	private const ENTRY = 'https://cliente.linknacional.com.br/modules/addons/wpcheckoutsmtp/public/api/checkout/entry';

	public function setUp(): void {
		parent::setUp();

		remove_all_filters( 'wc_force_auth_plan_key' );
	}

	public function tearDown(): void {
		remove_all_filters( 'wc_force_auth_plan_key' );

		parent::tearDown();
	}

	/**
	 * Issue a token through the public flow with the server key.
	 *
	 * @param string $pid Product id.
	 * @param string $email E-mail.
	 * @return array<string,mixed>
	 */
	private function issue( string $pid = '51920', string $email = '' ): array {
		$email = '' === $email ? 'wcfa-entry-' . uniqid() . '@wpengine.local' : $email;

		return WcForceAuthPlanCheckout::validate_email( 'store', $pid, 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );
	}

	/**
	 * Decrypt a token with the contract key, AAD and layout (iv || cipher || tag).
	 *
	 * @param string $token Token.
	 * @return array<string,mixed>|null
	 */
	private function decrypt_with_contract( string $token ): ?array {
		$b64 = strtr( $token, '-_', '+/' );
		$pad = strlen( $b64 ) % 4;

		if ( $pad ) {
			$b64 .= str_repeat( '=', 4 - $pad );
		}

		$raw = base64_decode( $b64, true );

		if ( false === $raw || strlen( $raw ) < 29 ) {
			return null;
		}

		$iv     = substr( $raw, 0, 12 );
		$tag    = substr( $raw, -16 );
		$cipher = substr( $raw, 12, strlen( $raw ) - 28 );

		$plain = openssl_decrypt( $cipher, 'aes-256-gcm', hex2bin( self::SERVER_KEY ), OPENSSL_RAW_DATA, $iv, $tag, self::AAD );

		if ( false === $plain ) {
			return null;
		}

		$data = json_decode( (string) $plain, true );

		return is_array( $data ) ? $data : null;
	}

	public function test_the_entry_route_is_the_checkout_action(): void {
		$this->assertSame( self::ENTRY, WcForceAuthPlanCheckout::CHECKOUT_ACTION, 'the form posts to the WHMCS entry route' );

		$result = $this->issue();

		$this->assertTrue( ! empty( $result['success'] ), 'the flow issues the token' );
		$this->assertSame( self::ENTRY, $result['action'] ?? '', 'the returned action is the entry route, not the SPA URL' );
	}

	public function test_the_shared_server_key_is_the_source_of_truth(): void {
		// A stale local key in the option must never override the server key.
		update_option( WcForceAuthPlanCheckout::KEY_OPTION, str_repeat( 'ab', 32 ), false );

		$this->assertSame(
			hex2bin( self::SERVER_KEY ),
			WcForceAuthPlanCheckout::token_key(),
			'the key is the shared server key even when the option holds another value'
		);
	}

	public function test_the_token_roundtrips_with_the_contract_key_and_aad(): void {
		$email  = 'wcfa-roundtrip-' . uniqid() . '@wpengine.local';
		$result = $this->issue( '51920', $email );
		$token  = (string) ( $result['token'] ?? '' );

		$this->assertMatches( '/^[A-Za-z0-9_-]+$/', $token, 'the token is base64url without padding' );
		$this->assertFalse( false !== strpos( $token, '=' ), 'the token carries no padding' );

		$payload = $this->decrypt_with_contract( $token );

		$this->assertTrue( is_array( $payload ), 'the token decrypts with the server key and the fixed AAD' );

		$this->assertSame(
			array( 'v', 'pid', 'domain', 'email', 'firstname', 'lastname', 'country', 'iat', 'exp', 'jti' ),
			array_keys( (array) $payload ),
			'the payload has exactly the contract fields'
		);
		$this->assertSame( 1, $payload['v'], 'payload version is 1' );
		$this->assertSame( 192, $payload['pid'], 'the 50k card maps to pid 192' );
		$this->assertSame( 'www.site1.com.br', $payload['domain'], 'domain is lowercase and normalized' );
		$this->assertSame( $email, $payload['email'], 'email is lowercase' );
		$this->assertSame( 'Ana', $payload['firstname'], 'firstname travels in the token' );
		$this->assertSame( 'Silva', $payload['lastname'], 'lastname travels in the token' );
		$this->assertSame( 'BR', $payload['country'], 'country is the ISO-2 code' );
		$this->assertSame( 1800, (int) $payload['exp'] - (int) $payload['iat'], 'exp is iat + 1800' );
		$this->assertMatches( '/^[a-f0-9]{32,64}$/', (string) $payload['jti'], 'jti is 32-64 hex characters' );
	}

	public function test_each_click_issues_a_new_jti_and_token(): void {
		$first  = $this->issue();
		$second = $this->issue();

		$first_payload  = $this->decrypt_with_contract( (string) $first['token'] );
		$second_payload = $this->decrypt_with_contract( (string) $second['token'] );

		$this->assertTrue( is_array( $first_payload ) && is_array( $second_payload ), 'both tokens decrypt' );
		$this->assertTrue( $first_payload['jti'] !== $second_payload['jti'], 'each token has its own jti' );
		$this->assertTrue( $first['token'] !== $second['token'], 'each token is different' );
	}

	public function test_a_pid_outside_the_whitelist_is_refused(): void {
		$token = WcForceAuthPlanCheckout::encrypt_token(
			array(
				'v'         => 1,
				'pid'       => 199,
				'domain'    => 'www.site1.com.br',
				'email'     => 'ana@site1.com.br',
				'firstname' => 'Ana',
				'lastname'  => 'Silva',
				'country'   => 'BR',
				'iat'       => time(),
				'exp'       => time() + 1800,
				'jti'       => bin2hex( random_bytes( 16 ) ),
			)
		);

		$this->assertSame( '', $token, 'only pids 192, 193 and 195 are signed' );
	}

	public function test_both_scripts_post_to_the_entry_and_never_reuse_a_token(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertFalse( false !== strpos( $js, '/solicitar/smtp' ), $name . ' no longer sends the browser to the SPA URL' );
			$this->assertFalse( false !== strpos( $js, "window.open('', 'wcfaPlanCheckout')" ), $name . ' no longer opens a new tab' );
			$this->assertFalse( false !== strpos( $js, "window.open( '', 'wcfaPlanCheckout' )" ), $name . ' no longer opens a new tab' );
			$this->assertFalse( (bool) preg_match( "/target:\s*'_blank'/", $js ), $name . ' the form posts in the same tab' );
			$this->assertFalse( false !== strpos( $js, 'function checkoutUrl' ), $name . ' no longer puts domain/email/token in the query string' );
			$this->assertTrue(
				false !== stripos( $js, 'referrerPolicy' ) || false !== stripos( $js, 'referrerpolicy' ),
				$name . ' sets referrerpolicy no-referrer on the form'
			);
		}

		// The admin dialog must not resubmit a token kept from a previous click.
		$this->assertFalse( false !== strpos( $admin, 'if (state.token) {' ), 'admin never resubmits a stored token' );
		$this->assertFalse( false !== strpos( $admin, 'token: (stored' ), 'admin does not store the token in sessionStorage' );

		// The block dialog must not resubmit a token kept from a previous click.
		$this->assertFalse( false !== strpos( $block, 'if ( ! token ) {' ), 'block never resubmits a stored token' );
	}

	public function test_the_page_and_the_token_response_carry_no_store(): void {
		$this->assertTrue(
			method_exists( WcForceAuthPlanCheckout::class, 'cache_control_header' ),
			'the flow exposes the no-store header value'
		);

		$value = (string) WcForceAuthPlanCheckout::cache_control_header();

		$this->assertContains( 'no-store', $value, 'the token page and response are never cached' );
	}
}
