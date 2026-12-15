<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\Mailpit;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Choose plan" purchase flow: domain, e-mail, OTP code, token and the
 * signed checkout link, with one independent token store per surface.
 */
class PlanCheckoutTest extends WpTestCase {

	/** @var string Subject of the last purchase code e-mail sent by a test. */
	private $last_subject = '';

	/**
	 * Invoke an AJAX callback and decode what it printed.
	 *
	 * @param callable $callback Callback.
	 * @return array<string,mixed>
	 */
	private function invoke_ajax( callable $callback ): array {
		$signal = static function () {
			return static function ( $message ) {
				throw new WpdfExitSignal( (string) $message );
			};
		};

		add_filter( 'wp_die_handler', $signal );
		add_filter( 'wp_die_ajax_handler', $signal );
		add_filter( 'wp_doing_ajax', '__return_true' );

		ob_start();
		try {
			$callback();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );

		return (array) json_decode( (string) $output, true );
	}

	/**
	 * Authenticate as an administrator.
	 *
	 * @return int User id.
	 */
	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	/**
	 * Send a purchase code and remember the subject of the e-mail.
	 *
	 * @param string $scope  store|block.
	 * @param string $email  E-mail.
	 * @param string $domain Domain, raw.
	 * @param string $pid    Product id.
	 * @return array<string,mixed>
	 */
	private function send_plan_code( string $scope, string $email, string $domain = 'https://www.site1.com.br/loja?x=1', string $pid = '192' ): array {
		$this->last_subject = 'WC-FA-PLAN ' . uniqid();
		$subject            = $this->last_subject;
		$filter             = static function () use ( $subject ) {
			return $subject;
		};

		add_filter( 'wc_force_auth_plan_code_subject', $filter );

		try {
			return WcForceAuthPlanCheckout::send_code( $scope, $pid, $domain, $email );
		} finally {
			remove_filter( 'wc_force_auth_plan_code_subject', $filter );
		}
	}

	/**
	 * Read the code from the e-mail just sent.
	 *
	 * @param string $subject Subject used for the send.
	 * @return string
	 */
	private function emailed_code( string $subject ): string {
		$code = '';

		Mailpit::waitFor(
			static function () use ( $subject, &$code ) {
				$message = Mailpit::find( $subject );

				if ( null === $message ) {
					return false;
				}

				$found = Mailpit::code( $message, 6 );

				if ( null === $found ) {
					return false;
				}

				$code = $found;

				return true;
			}
		);

		return $code;
	}

	public function test_each_plan_exposes_a_unique_product_id(): void {
		$ids = array();

		foreach ( WcForceAuthSettings::smtp_plans() as $plan ) {
			$id = (string) ( $plan['product_id'] ?? '' );

			$this->assertMatches( '/^\d+$/', $id, 'the plan carries a numeric product id' );
			$ids[] = $id;
		}

		$this->assertSame( count( $ids ), count( array_unique( $ids ) ), 'product ids are unique per card' );
	}

	public function test_domain_is_normalized_to_the_root_host(): void {
		$this->assertSame( 'www.site1.com.br', WcForceAuthPlanCheckout::sanitize_domain( 'https://www.site1.com.br/loja?x=1' ), 'scheme, path and query are dropped' );
		$this->assertSame( 'site1.com.br', WcForceAuthPlanCheckout::sanitize_domain( 'http://site1.com.br/' ), 'http and trailing slash are dropped' );
		$this->assertSame( 'www.site1.com.br', WcForceAuthPlanCheckout::sanitize_domain( '  www.site1.com.br  ' ), 'whitespace is dropped' );
		$this->assertSame( '', WcForceAuthPlanCheckout::sanitize_domain( 'not a domain' ), 'invalid hosts are rejected' );
		$this->assertSame( '', WcForceAuthPlanCheckout::sanitize_domain( '' ), 'empty is rejected' );
	}

	public function test_send_code_requires_an_authorized_user(): void {
		wp_set_current_user( 0 );
		$_POST                   = array( 'scope' => 'store', 'product_id' => '192', 'domain' => 'site.com.br', 'email' => 'a@b.com' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthPlanCheckout::AJAX_SEND );

		$response = $this->invoke_ajax(
			static function () {
				( new WcForceAuthPlanCheckout() )->ajax_send_code();
			}
		);

		$_POST = array();
		unset( $_REQUEST['_ajax_nonce'] );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot start the flow' );
		$this->assertContains( 'Permission denied', (string) ( $response['data']['message'] ?? '' ), 'it explains the permission failure' );
	}

	public function test_send_code_stores_a_hashed_code_and_emails_it(): void {
		$email = $this->trackEmail( 'wcfa-plan-' . uniqid() . '@wpengine.local' );

		$result = $this->send_plan_code( 'store', $email );

		$this->assertTrue( ! empty( $result['success'] ), 'the code was sent' );
		$this->assertSame( 'www.site1.com.br', $result['domain'] ?? '', 'the normalized domain comes back' );

		$stored = get_option( WcForceAuthPlanCheckout::code_option( 'store', $email ) );

		$this->assertTrue( is_array( $stored ), 'the pending code is stored' );
		$this->assertSame( 'www.site1.com.br', $stored['domain'] ?? '', 'the normalized domain is stored' );
		$this->assertSame( '192', (string) ( $stored['product_id'] ?? '' ), 'the chosen card is stored' );
		$this->assertFalse( array_key_exists( 'code', $stored ), 'the plain code is never stored' );

		$code = $this->emailed_code( $this->last_subject );

		$this->assertMatches( '/^\d{6}$/', $code, 'the e-mail carries a 6-digit code' );
		$this->assertSame( WcForceAuthPlanCheckout::hash_token( $code ), $stored['code_hash'] ?? '', 'the stored hash matches the emailed code' );

		$second = $this->send_plan_code( 'store', $email );

		$this->assertFalse( ! empty( $second['success'] ), 'a second send is rate limited' );
		$this->assertGreaterThan( 0, (int) ( $second['resend_in'] ?? 0 ), 'the rate limit reports the wait' );
	}

	public function test_verify_creates_a_signed_link_and_a_token_per_surface(): void {
		$store_email = $this->trackEmail( 'wcfa-plan-store-' . uniqid() . '@wpengine.local' );
		$block_email = $this->trackEmail( 'wcfa-plan-block-' . uniqid() . '@wpengine.local' );

		// Store surface.
		$this->send_plan_code( 'store', $store_email, 'https://www.site1.com.br/loja', '192' );
		$store_code = $this->emailed_code( $this->last_subject );

		$wrong = '000000' === $store_code ? '111111' : '000000';
		$bad   = WcForceAuthPlanCheckout::verify_code( 'store', '192', 'www.site1.com.br', $store_email, $wrong );

		$this->assertFalse( ! empty( $bad['success'] ), 'a wrong code is rejected' );

		$store = WcForceAuthPlanCheckout::verify_code( 'store', '192', 'www.site1.com.br', $store_email, $store_code );

		$this->assertTrue( ! empty( $store['success'] ), 'the right code is accepted' );

		$url = (string) ( $store['url'] ?? '' );

		$this->assertMatches( '#^https://cliente\.linknacional\.com\.br/cart\.php\?#', $url, 'the checkout link points to the Link Nacional cart' );

		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( 'checkout', $query['a'] ?? '', 'a=checkout' );
		$this->assertSame( '192', (string) ( $query['product-id'] ?? '' ), 'the chosen card product id travels in the link' );
		$this->assertSame( 'www.site1.com.br', $query['domain'] ?? '', 'the normalized domain travels in the link' );
		$this->assertSame( $store_email, $query['email'] ?? '', 'the confirmed e-mail travels in the link' );
		$this->assertMatches( '/^[a-f0-9]{32,}$/', (string) ( $query['token'] ?? '' ), 'the link carries a generated token' );

		$store_option = get_option( WcForceAuthPlanCheckout::token_option( 'store' ) );
		$block_option = get_option( WcForceAuthPlanCheckout::token_option( 'block' ) );

		$this->assertTrue( is_array( $store_option ), 'the store token is saved' );
		$this->assertFalse( is_array( $block_option ), 'the block token is not written by the store flow' );
		$this->assertSame( WcForceAuthPlanCheckout::hash_token( (string) $query['token'] ), $store_option['token_hash'] ?? '', 'only the token hash is stored' );
		$this->assertSame( 'store', $store_option['scope'] ?? '', 'the token knows its surface' );

		// Block surface, separate token store.
		$this->send_plan_code( 'block', $block_email, 'https://block-site.com.br', '195' );
		$block_code = $this->emailed_code( $this->last_subject );

		$block = WcForceAuthPlanCheckout::verify_code( 'block', '195', 'block-site.com.br', $block_email, $block_code );

		$this->assertTrue( ! empty( $block['success'] ), 'the block flow is separate and accepts its code' );

		$block_option = get_option( WcForceAuthPlanCheckout::token_option( 'block' ) );

		$this->assertTrue( is_array( $block_option ), 'the block token is saved in its own option' );
		$this->assertSame( 'block', $block_option['scope'] ?? '', 'the block token knows its surface' );
		$this->assertSame( $store_option['token_hash'] ?? '', ( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) )['token_hash'] ?? '' ), 'the store token is untouched by the block flow' );
		$this->assertTrue( WcForceAuthPlanCheckout::token_option( 'store' ) !== WcForceAuthPlanCheckout::token_option( 'block' ), 'each surface owns a separate option' );
	}

	public function test_verify_keeps_the_domain_match_when_live_link_rewrites_the_stored_host(): void {
		$email  = $this->trackEmail( 'wcfa-plan-livelink-' . uniqid() . '@wpengine.local' );
		$tunnel = 'invincible-title.localsite.io';

		$this->send_plan_code( 'store', $email, $tunnel, '192' );
		$code = $this->emailed_code( $this->last_subject );

		// Live Link rewrites the tunnel host to the local host inside every saved option.
		$option = WcForceAuthPlanCheckout::code_option( 'store', $email );
		$stored = get_option( $option );

		$this->assertSame( $tunnel, $stored['domain'] ?? '', 'the send keeps the tunnel host in the option text' );

		$stored['domain'] = 'ambiente-dev.local';
		update_option( $option, $stored, false );

		$verified = WcForceAuthPlanCheckout::verify_code( 'store', '192', $tunnel, $email, $code );

		$this->assertTrue( ! empty( $verified['success'] ), 'the tunnel domain still matches the code it requested' );

		parse_str( (string) parse_url( (string) ( $verified['url'] ?? '' ), PHP_URL_QUERY ), $query );

		$this->assertSame( $tunnel, $query['domain'] ?? '', 'the checkout link keeps the tunnel domain the customer typed' );
	}

	public function test_rest_route_accepts_the_domain_when_live_link_rewrote_the_token_option(): void {
		$domain = 'tunnel-site.localsite.io';
		$issued = $this->issue_plan_token( 'store', $domain, '192' );

		$option = WcForceAuthPlanCheckout::token_option( 'store' );
		$stored = get_option( $option );

		$stored['domain'] = 'ambiente-dev.local';
		update_option( $option, $stored, false );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'  => $issued['token'],
				'domain' => $domain,
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the token validation is not broken by the Live Link host rewrite' );
		$this->assertTrue( ! empty( $response->get_data()['success'] ), 'the token is accepted' );
	}

	public function test_rest_route_validates_and_consumes_the_token(): void {
		$email = $this->trackEmail( 'wcfa-plan-rest-' . uniqid() . '@wpengine.local' );

		$this->send_plan_code( 'store', $email, 'www.site1.com.br', '192' );
		$code = $this->emailed_code( $this->last_subject );

		$verified = WcForceAuthPlanCheckout::verify_code( 'store', '192', 'www.site1.com.br', $email, $code );
		parse_str( (string) parse_url( (string) $verified['url'], PHP_URL_QUERY ), $query );
		$token = (string) $query['token'];

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'      => $token,
				'domain'     => 'www.site1.com.br',
				'email'      => $email,
				'product_id' => '192',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the Link Nacional route accepts the token' );
		$this->assertTrue( ! empty( $response->get_data()['success'] ), 'the response says the token is valid' );
		$this->assertSame( 'store', $response->get_data()['scope'] ?? '', 'the response identifies the surface' );

		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'a successful validation consumes the token' );

		$again = Wp::rest( '/plan-token', array( 'token' => $token ) );

		$this->assertFalse( 200 === $again->get_status(), 'a consumed token cannot be used again' );
	}

	public function test_rest_route_rejects_a_foreign_origin(): void {
		$email = $this->trackEmail( 'wcfa-plan-origin-' . uniqid() . '@wpengine.local' );

		$this->send_plan_code( 'block', $email, 'www.site2.com.br', '193' );
		$code = $this->emailed_code( $this->last_subject );

		$verified = WcForceAuthPlanCheckout::verify_code( 'block', '193', 'www.site2.com.br', $email, $code );
		parse_str( (string) parse_url( (string) $verified['url'], PHP_URL_QUERY ), $query );
		$token = (string) $query['token'];

		$request = new \WP_REST_Request( 'POST', '/' . WcForceAuthOtp::REST_NAMESPACE . '/plan-token' );
		$request->set_header( 'Origin', 'https://evil.example' );
		$request->set_param( 'token', $token );

		$blocked = rest_do_request( $request );

		$this->assertFalse( 200 === $blocked->get_status(), 'a foreign origin cannot validate the token' );
		$this->assertTrue( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'block' ) ) ), 'the rejected call does not consume the token' );

		$allowed = new \WP_REST_Request( 'POST', '/' . WcForceAuthOtp::REST_NAMESPACE . '/plan-token' );
		$allowed->set_header( 'Origin', 'https://cliente.linknacional.com.br' );
		$allowed->set_param( 'token', $token );

		$ok = rest_do_request( $allowed );

		$this->assertSame( 200, $ok->get_status(), 'the Link Nacional origin is accepted' );
		$this->assertSame( 'block', $ok->get_data()['scope'] ?? '', 'the block token validates under its own scope' );
	}

	public function test_the_admin_screen_opens_the_flow_instead_of_linking_out(): void {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$expected = array();

		foreach ( WcForceAuthSettings::smtp_plans() as $plan ) {
			$expected[] = (string) $plan['product_id'];
		}

		foreach ( $expected as $pid ) {
			$this->assertContains( 'data-plan-id="' . $pid . '"', $html, 'the card carries its product id' );
		}

		$this->assertContains( 'data-wcfa-plan-cta', $html, 'the card action opens the flow' );
		$this->assertNotContains( 'cart.php?a=add&amp;pid=', $html, 'the card no longer links straight to the cart' );
	}

	public function test_the_block_payload_carries_the_flow_configuration(): void {
		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertArrayHasKey( 'planCheckout', $payload, 'the block receives the plan flow config' );

		$plan = (array) $payload['planCheckout'];

		$this->assertSame( 'block', $plan['scope'] ?? '', 'the block runs its own scope' );
		$this->assertSame( WcForceAuthPlanCheckout::AJAX_SEND, $plan['sendAction'] ?? '', 'the block knows the send action' );
		$this->assertSame( WcForceAuthPlanCheckout::AJAX_VERIFY, $plan['verifyAction'] ?? '', 'the block knows the verify action' );
		$this->assertNotEmpty( $plan['sendNonce'] ?? '', 'the send request carries a nonce' );
		$this->assertNotEmpty( $plan['verifyNonce'] ?? '', 'the verify request carries a nonce' );
	}

	public function test_both_domains_are_sanitized_before_asking_for_the_code(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'normalizeDomain', $js, $name . ' script normalizes the typed domain' );
			$this->assertContains( 'planCheckout', $js, $name . ' script reads the flow config' );
			$this->assertContains( 'data-wcfa-plan-cta', $js, $name . ' script opens the flow from the card button' );
			$this->assertContains( 'wcfa-plan-modal', $js, $name . ' script draws the multi-step dialog' );
			$this->assertContains( 'plan-id', $js, $name . ' script sends the product id of the chosen card' );
		}
	}

	public function test_the_block_card_opens_the_dialog_instead_of_linking_out(): void {
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertFalse( false !== strpos( $block, 'href: plan.url' ), 'the plan card no longer links straight to the cart' );
		$this->assertContains( 'data-plan-id', $block, 'the card button carries the product id' );
	}

	public function test_the_flow_dialog_has_styles_on_both_surfaces(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-plan-modal\s*\{/', $admin, 'the plugin screen styles the dialog' );
		$this->assertMatches( '/\.wcfa-plan-modal\s*\{/', $block, 'the block editor styles the dialog' );
	}

	public function test_the_flow_offers_the_current_site_and_user_email(): void {
		$id = $this->as_admin();
		$user = get_userdata( $id );

		foreach ( array( 'store', 'block' ) as $scope ) {
			$data = WcForceAuthPlanCheckout::script_data( $scope );

			$this->assertSame(
				(string) wp_parse_url( home_url(), PHP_URL_HOST ),
				(string) ( $data['siteDomain'] ?? '' ),
				$scope . ' receives the current site host'
			);
			$this->assertSame(
				(string) $user->user_email,
				(string) ( $data['userEmail'] ?? '' ),
				$scope . ' receives the logged-in user e-mail'
			);
		}
	}

	/**
	 * Issue a valid token for a scope through the public flow.
	 *
	 * @param string $scope  store|block.
	 * @param string $domain Domain.
	 * @param string $pid    Product id.
	 * @return array{token:string,email:string}
	 */
	private function issue_plan_token( string $scope, string $domain, string $pid ): array {
		$email = $this->trackEmail( 'wcfa-plan-creds-' . uniqid() . '@wpengine.local' );

		$this->send_plan_code( $scope, $email, $domain, $pid );
		$code = $this->emailed_code( $this->last_subject );

		$verified = WcForceAuthPlanCheckout::verify_code( $scope, $pid, $domain, $email, $code );
		parse_str( (string) parse_url( (string) $verified['url'], PHP_URL_QUERY ), $query );

		return array(
			'token' => (string) $query['token'],
			'email' => $email,
		);
	}

	public function test_rest_route_fills_the_store_smtp_credentials_from_the_token(): void {
		$issued = $this->issue_plan_token( 'store', 'www.site3.com.br', '193' );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'        => $issued['token'],
				'smtp_host'    => 'smtp.linknacional.com.br',
				'smtp_user'    => 'no-reply@www.site3.com.br',
				'smtp_password' => 'segredo-do-smtp',
				'smtp_port'    => '465',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the token is accepted' );
		$this->assertTrue( ! empty( $response->get_data()['smtpSaved'] ), 'the route reports the credentials were saved' );
		$this->assertTrue( ! array_key_exists( 'smtp_password', (array) $response->get_data() ), 'the password is never echoed back' );

		$prefix = WcForceAuthOtp::OPTION_PREFIX;

		$this->assertSame( 'smtp', get_option( $prefix . 'mail_delivery' ), 'the store switches to authenticated SMTP' );
		$this->assertSame( 'smtp.linknacional.com.br', get_option( $prefix . 'smtp_host' ), 'the store host is stored' );
		$this->assertSame( 'no-reply@www.site3.com.br', get_option( $prefix . 'smtp_user' ), 'the store user is stored' );
		$this->assertSame( 'segredo-do-smtp', get_option( $prefix . 'smtp_password' ), 'the store password is stored' );
		$this->assertSame( '465', get_option( $prefix . 'smtp_port' ), 'the store port is stored' );

		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'the token is consumed' );
	}

	public function test_rest_route_fills_block_credentials_without_touching_the_store(): void {
		$prefix = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $prefix . 'smtp_host', 'store.existing.local' );
		update_option( $prefix . 'smtp_password', 'store-secret' );

		$issued = $this->issue_plan_token( 'block', 'www.site4.com.br', '195' );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'        => $issued['token'],
				'smtp_host'    => 'smtp.block.local',
				'smtp_user'    => 'block@www.site4.com.br',
				'smtp_password' => 'block-secret',
				'smtp_port'    => '587',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the block token is accepted' );
		$this->assertSame( 'block', $response->get_data()['scope'] ?? '', 'the matching scope is reported' );

		$block = WcForceAuthBlockSmtp::OPTION_PREFIX;

		$this->assertSame( 'smtp', get_option( $block . 'mail_delivery' ), 'the block switches to authenticated SMTP' );
		$this->assertSame( 'smtp.block.local', get_option( $block . 'smtp_host' ), 'the block host is stored' );
		$this->assertSame( 'block@www.site4.com.br', get_option( $block . 'smtp_user' ), 'the block user is stored' );
		$this->assertSame( 'block-secret', get_option( $block . 'smtp_password' ), 'the block password is stored' );
		$this->assertSame( '587', get_option( $block . 'smtp_port' ), 'the block port is stored' );

		$this->assertSame( 'store.existing.local', get_option( $prefix . 'smtp_host' ), 'the store host is untouched' );
		$this->assertSame( 'store-secret', get_option( $prefix . 'smtp_password' ), 'the store password is untouched' );
	}

	public function test_watch_requires_an_authorized_user(): void {
		wp_set_current_user( 0 );
		$_POST                   = array( 'scope' => 'store', 'context' => 'store' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthPlanCheckout::AJAX_WATCH );

		$response = $this->invoke_ajax(
			static function () {
				( new WcForceAuthPlanCheckout() )->ajax_watch();
			}
		);

		$_POST = array();
		unset( $_REQUEST['_ajax_nonce'] );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot start the watch' );
	}

	public function test_watch_flag_lives_five_minutes_and_matches_its_context(): void {
		$this->as_admin();

		$started = WcForceAuthPlanCheckout::start_watch( 'block', '123' );

		$this->assertTrue( ! empty( $started['active'] ), 'the watch starts active' );

		$flag = get_option( WcForceAuthPlanCheckout::watch_option( 'block' ) );

		$this->assertTrue( is_array( $flag ), 'the watch flag is stored' );
		$this->assertSame( '123', (string) ( $flag['context'] ?? '' ), 'the flag keeps the page that started it' );
		$this->assertGreaterThan( time() + 280, (int) ( $flag['expires_at'] ?? 0 ), 'the flag lives about five minutes' );
		$this->assertTrue( (int) ( $flag['expires_at'] ?? 0 ) <= time() + 300, 'the flag does not live longer than five minutes' );

		$this->assertTrue( ! empty( WcForceAuthPlanCheckout::watch_state( 'block', '123' )['active'] ), 'the same page sees the watch' );
		$this->assertFalse( ! empty( WcForceAuthPlanCheckout::watch_state( 'block', '456' )['active'] ), 'another page does not see the watch' );
		$this->assertTrue( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'block' ) ) ), 'another page does not clear the flag' );

		$flag['expires_at'] = time() - 5;
		update_option( WcForceAuthPlanCheckout::watch_option( 'block' ), $flag, false );

		$this->assertFalse( ! empty( WcForceAuthPlanCheckout::watch_state( 'block', '123' )['active'] ), 'an expired watch is off' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'block' ) ) ), 'the expired flag is dropped' );
	}

	public function test_watch_reports_the_credentials_in_real_time_and_stops_after_done(): void {
		$this->as_admin();

		$issued = $this->issue_plan_token( 'block', 'www.site5.com.br', '195' );

		WcForceAuthPlanCheckout::start_watch( 'block', '321' );

		$before = WcForceAuthPlanCheckout::watch_state( 'block', '321' );

		$this->assertTrue( ! empty( $before['active'] ), 'the watch is active while waiting' );
		$this->assertFalse( ! empty( $before['done'] ), 'nothing was saved yet' );

		$response = Wp::rest(
			'/plan-token',
			array(
				'token'         => $issued['token'],
				'smtp_host'     => 'smtp.site5.local',
				'smtp_user'     => 'site5@www.site5.com.br',
				'smtp_password' => 'secret-site5',
				'smtp_port'     => '587',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'the credentials are accepted' );

		$after = WcForceAuthPlanCheckout::watch_state( 'block', '321' );

		$this->assertTrue( ! empty( $after['done'] ), 'the watch sees the credentials arrive' );
		$this->assertFalse( ! empty( $after['active'] ), 'the watch stops once done' );
		$this->assertSame( 'smtp', $after['values']['delivery'] ?? '', 'the delivery is reported as smtp' );
		$this->assertSame( 'smtp.site5.local', $after['values']['host'] ?? '', 'the host is reported live' );
		$this->assertSame( 'site5@www.site5.com.br', $after['values']['user'] ?? '', 'the user is reported live' );
		$this->assertSame( '587', (string) ( $after['values']['port'] ?? '' ), 'the port is reported live' );
		$this->assertTrue( ! empty( $after['hasPassword'] ), 'the watch knows a password exists' );
		$this->assertSame( strlen( 'secret-site5' ), (int) ( $after['passwordLength'] ?? 0 ), 'the watch reports the password length without the secret' );
		$this->assertFalse( array_key_exists( 'password', (array) $after['values'] ), 'the password is never reported' );

		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'block' ) ) ), 'the flag is cleared when done' );
	}

	public function test_the_flow_config_carries_the_watch_route(): void {
		foreach ( array( 'store', 'block' ) as $scope ) {
			$data = WcForceAuthPlanCheckout::script_data( $scope );

			$this->assertSame( WcForceAuthPlanCheckout::AJAX_WATCH, $data['watchAction'] ?? '', $scope . ' knows the watch action' );
			$this->assertNotEmpty( $data['watchNonce'] ?? '', $scope . ' sends a watch nonce' );
			$this->assertSame( 10000, (int) ( $data['watchInterval'] ?? 0 ), $scope . ' polls every ten seconds' );
		}
	}

	public function test_both_surfaces_poll_the_watch_from_the_checkout_link(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'watchAction', $js, $name . ' reads the watch action' );
			$this->assertContains( 'watchNonce', $js, $name . ' reads the watch nonce' );
			$this->assertContains( 'watchInterval', $js, $name . ' reads the poll interval' );
			$this->assertContains( 'context', $js, $name . ' scopes the watch to its page' );
		}
	}

	public function test_the_block_code_step_follows_the_send_request(): void {
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertFalse( false !== strpos( $block, "'code' === action" ), 'the dialog no longer compares the action name to a step name' );
		$this->assertContains( 'action === flow.sendAction', $block, 'the send response advances to the code step' );
	}

	public function test_the_verify_failure_does_not_claim_the_code_is_invalid_on_transport_errors(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertFalse( false !== strpos( $admin, 'response.data.message ? response.data.message : i18n.errorCode' ), 'a failed request is not reported as an invalid code' );
		$this->assertContains( 'i18n.error', $admin, 'the dialog has the generic failure text' );
	}

	public function test_the_admin_plan_script_is_cache_busted_by_the_file_mtime(): void {
		$settings = new WcForceAuthSettings( 'woo-force', '1.7.0' );

		$settings->enqueue_assets();

		$registered = wp_scripts()->registered;

		$this->assertTrue( isset( $registered['wc-force-auth-admin-smtp'] ), 'the plan dialog script is enqueued' );

		$file = WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js';

		$this->assertSame( (string) filemtime( $file ), (string) $registered['wc-force-auth-admin-smtp']->ver, 'the script version follows the file, so a new build is never served from cache' );
	}

	public function test_the_block_payload_carries_the_site_and_email(): void {
		$this->as_admin();
		$plan = (array) ( WcForceAuthBlockSmtp::payload()['planCheckout'] ?? array() );

		$this->assertNotEmpty( $plan['siteDomain'] ?? '', 'the block flow receives the site host' );
		$this->assertNotEmpty( $plan['userEmail'] ?? '', 'the block flow receives the user e-mail' );
	}

	public function test_both_dialogs_offer_the_prefill_buttons(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'siteDomain', $js, $name . ' reads the current site host' );
			$this->assertContains( 'userEmail', $js, $name . ' reads the logged-in user e-mail' );
			$this->assertContains( 'useSite', $js, $name . ' draws the use-this-site button' );
			$this->assertContains( 'useEmail', $js, $name . ' draws the use-my-e-mail button' );
		}
	}

	public function test_the_checkout_link_closes_the_dialog_and_exposes_the_inline_status(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'sessionStorage', $admin, 'the checkout link survives a refresh so the dialog can be reopened' );
		$this->assertContains( 'data-wcfa-plan-watch', $admin, 'the delivery card carries the inline watch indicator' );
		$this->assertContains( 'data-wcfa-plan-reopen', $admin, 'the delivery card offers a shortcut back to the dialog' );
		$this->assertMatches(
			'/\$modal\.on\(\s*\'click\',\s*\'\[data-field="checkout-link"\]\'[\s\S]*?closeModal\(\s*\$modal\s*\)/',
			$admin,
			'the dialog closes itself when the checkout link is clicked'
		);
	}

	public function test_the_delivery_header_renders_the_watch_spinner_and_reopen_control(): void {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$this->assertContains( 'data-wcfa-plan-watch', $html, 'the card header has the watch indicator' );
		$this->assertContains( 'wcfa-plan-watch__spinner', $html, 'the indicator is a spinner' );
		$this->assertContains( 'data-wcfa-plan-reopen', $html, 'the card header has the reopen control' );
		$this->assertMatches( '/data-wcfa-plan-watch[^>]*hidden/', $html, 'the spinner starts hidden' );
		$this->assertMatches( '/data-wcfa-plan-reopen[^>]*hidden/', $html, 'the reopen control starts hidden' );
	}

	public function test_the_inline_watch_indicator_spins(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );

		$this->assertMatches( '/@keyframes\s+wcfa-plan-watch-spin/', $css, 'the spinner has its own keyframes' );
		$this->assertMatches( '/\.wcfa-plan-watch__spinner\s*\{[^}]*animation:[^;]*wcfa-plan-watch-spin/', $css, 'the spinner element runs the animation' );
	}
}
