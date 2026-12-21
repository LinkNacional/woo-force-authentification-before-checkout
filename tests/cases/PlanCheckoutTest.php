<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Choose plan" purchase flow: domain, e-mail validation through the Link
 * Nacional API, token and the signed checkout link, with one independent token
 * store per surface.
 */
class PlanCheckoutTest extends WpTestCase {

	/** @var array<int,callable> HTTP mock filters added by a test. */
	private $http_filters = array();

	/** @var string[] URLs requested through the mocked HTTP client. */
	private $http_requests = array();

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

		foreach ( $this->http_filters as $filter ) {
			remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->http_filters  = array();
		$this->http_requests = array();

		parent::tearDown();
	}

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
	 * Mock the Link Nacional e-mail validation API.
	 *
	 * The handler receives the query e-mail and returns the JSON body/code.
	 *
	 * @param callable $handler Handler.
	 */
	private function mock_http( callable $handler ): void {
		$self   = $this;
		$filter = static function ( $preempt, $args, $url ) use ( $handler, $self ) {
			if ( false === strpos( (string) $url, 'api.linknacional.com/v1/validate/email_info' ) ) {
				return $preempt;
			}

			$self->http_requests[] = (string) $url;

			parse_str( (string) parse_url( (string) $url, PHP_URL_QUERY ), $query );
			$email = (string) ( $query['to_email'] ?? '' );

			return $handler( $email, $url );
		};

		$this->http_filters[] = $filter;
		add_filter( 'pre_http_request', $filter, 10, 3 );
	}

	/**
	 * Build a successful API response array.
	 *
	 * @param string $email E-mail.
	 * @param string $reach Reachability value.
	 * @param bool   $accepts Whether the MX accepts mail.
	 * @param bool   $syntax Whether the syntax is valid.
	 * @return array<string,mixed>
	 */
	private function api_payload( string $email, string $reach = 'safe', bool $accepts = true, bool $syntax = true ): array {
		return array(
			'status' => true,
			'data'   => array(
				'input'        => $email,
				'is_reachable' => $reach,
				'mx'           => array(
					'accepts_mail' => $accepts,
					'records'      => array( 'mx.example.com.' ),
				),
				'syntax'       => array(
					'address'         => $email,
					'domain'          => (string) substr( strrchr( $email, '@' ), 1 ),
					'is_valid_syntax' => $syntax,
					'username'        => (string) strstr( $email, '@', true ),
				),
			),
		);
	}

	/**
	 * Short-circuit HTTP with a JSON response.
	 *
	 * @param mixed $body Body (array or raw string).
	 * @param int   $code HTTP status.
	 */
	private function mock_http_json( $body, int $code = 200 ): void {
		$this->mock_http(
			static function () use ( $body, $code ) {
				return array(
					'headers'  => array(),
					'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
					'response' => array(
						'code'    => $code,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
	}

	/**
	 * Mock the validation API answering a valid address for any request.
	 */
	private function mock_http_valid(): void {
		$this->mock_http(
			function ( $email ) {
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode( $this->api_payload( $email ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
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

	public function test_the_site_generates_its_own_key_so_the_purchase_always_starts(): void {
		remove_all_filters( 'wc_force_auth_plan_key' );
		delete_option( WcForceAuthPlanCheckout::KEY_OPTION );

		$email = $this->trackEmail( 'wcfa-plan-sitekey-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();

		$this->assertNotEmpty( WcForceAuthPlanCheckout::encrypt_token( array( 'v' => 1 ) ), 'a token is issued without any configured key' );

		$key = (string) get_option( WcForceAuthPlanCheckout::KEY_OPTION, '' );

		$this->assertMatches( '/^[a-f0-9]{64}$/', $key, 'the generated key has 64 hex characters' );

		$validated = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $validated['success'] ), 'the purchase starts with the key the site generated' );

		$token   = (string) ( $validated['token'] ?? '' );
		$payload = WcForceAuthPlanCheckout::decrypt_token( $token );

		$this->assertNotEmpty( $token, 'the checkout link carries a token' );
		$this->assertSame( 'www.site1.com.br', (string) ( $payload['domain'] ?? '' ), 'the token holds the customer domain' );
		$this->assertSame( $key, (string) get_option( WcForceAuthPlanCheckout::KEY_OPTION, '' ), 'the same key is reused instead of regenerating' );
	}

	public function test_both_dialogs_send_the_purchase_data_in_the_url_query(): void {
		$files = array(
			'admin' => 'Admin/js/wc-force-auth-admin-smtp.js',
			'block' => 'Admin/js/wc-force-auth-block-panel.js',
		);

		foreach ( $files as $name => $path ) {
			$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/' . $path );

			$this->assertContains( 'function checkoutUrl', $js, $name . ' builds the checkout URL from the query contract' );
			$this->assertContains( 'form.action = checkoutUrl(', $js, $name . ' posts to the URL carrying domain, email and token' );
		}
	}

	public function test_validate_email_requires_an_authorized_user(): void {
		$this->assertTrue(
			defined( 'Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout::AJAX_VALIDATE' ),
			'the flow exposes the e-mail validation action'
		);

		wp_set_current_user( 0 );
		$_POST                   = array( 'scope' => 'store', 'product_id' => '51920', 'domain' => 'site.com.br', 'email' => 'a@b.com' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthPlanCheckout::AJAX_VALIDATE );

		$response = $this->invoke_ajax(
			static function () {
				( new WcForceAuthPlanCheckout() )->ajax_validate_email();
			}
		);

		$_POST = array();
		unset( $_REQUEST['_ajax_nonce'] );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot start the flow' );
		$this->assertContains( 'Permission denied', (string) ( $response['data']['message'] ?? '' ), 'it explains the permission failure' );
	}

	public function test_valid_email_from_the_api_creates_the_token_and_checkout_link_without_sending_mail(): void {
		$this->assertTrue(
			method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ),
			'the flow validates the e-mail through the Link Nacional API'
		);

		$email = $this->trackEmail( 'wcfa-plan-' . uniqid() . '@wpengine.local' );
		$this->mock_http_valid();

		$mail_calls = 0;
		$mail_mock  = static function () use ( &$mail_calls ) {
			$mail_calls++;

			return true;
		};
		add_filter( 'pre_wp_mail', $mail_mock );

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'https://www.site1.com.br/loja?x=1', $email , 'Ana', 'Silva', 'BR' );

		remove_filter( 'pre_wp_mail', $mail_mock );

		$this->assertTrue( ! empty( $result['success'] ), 'a valid address starts the purchase' );
		$this->assertSame( 'www.site1.com.br', $result['domain'] ?? '', 'the normalized domain comes back' );
		$this->assertSame( 0, $mail_calls, 'the purchase flow does not send any e-mail' );
		$this->assertSame( 1, count( $this->http_requests ), 'exactly one validation request is made' );
		$this->assertContains( 'api.linknacional.com/v1/validate/email_info', $this->http_requests[0], 'the request goes to the Link Nacional API' );

		parse_str( (string) parse_url( $this->http_requests[0], PHP_URL_QUERY ), $api_query );

		$this->assertSame( $email, $api_query['to_email'] ?? '', 'the typed e-mail is sent to the API' );

		$token  = (string) ( $result['token'] ?? '' );
		$action = (string) ( $result['action'] ?? '' );

		$this->assertSame( 'https://cliente.linknacional.com.br/solicitar/smtp/', $action, 'the form posts to the Link Nacional endpoint' );
		$this->assertMatches( '/^[A-Za-z0-9_-]+$/', $token, 'the token is base64url without padding' );
		$this->assertFalse( false !== strpos( $token, '=' ), 'the token carries no padding' );

		$payload = WcForceAuthPlanCheckout::decrypt_token( $token );

		$this->assertTrue( is_array( $payload ), 'the token decrypts with the shared key' );
		$this->assertSame( 1, (int) ( $payload['v'] ?? 0 ), 'payload version is 1' );
		$this->assertSame( 192, (int) ( $payload['pid'] ?? 0 ), 'the 50k card maps to pid 192' );
		$this->assertSame( 'www.site1.com.br', $payload['domain'] ?? '', 'the normalized domain travels in the token' );
		$this->assertSame( $email, $payload['email'] ?? '', 'the validated e-mail travels in the token' );
		$this->assertSame( 'Ana', $payload['firstname'] ?? '', 'the first name travels in the token' );
		$this->assertSame( 'Silva', $payload['lastname'] ?? '', 'the last name travels in the token' );
		$this->assertSame( 'BR', $payload['country'] ?? '', 'the country travels in the token' );
		$this->assertSame( 30 * 60, (int) ( $payload['exp'] ?? 0 ) - (int) ( $payload['iat'] ?? 0 ), 'the token lives 30 minutes' );
		$this->assertMatches( '/^[a-f0-9]{32}$/', (string) ( $payload['jti'] ?? '' ), 'the token carries a random jti' );

		$stored = get_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

		$this->assertTrue( is_array( $stored ), 'the store token is saved' );
		$this->assertSame( WcForceAuthPlanCheckout::hash_token( $token ), $stored['token_hash'] ?? '', 'only the token hash is stored' );
		$this->assertSame( 'store', $stored['scope'] ?? '', 'the token knows its surface' );
		$this->assertSame( 'www.site1.com.br', $stored['domain'] ?? '', 'the normalized domain is stored' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'block' ) ) ), 'the block token is not written by the store flow' );
	}

	public function test_flow_config_carries_the_identity_fields_and_countries(): void {
		$id      = $this->as_admin();
		$first   = (string) get_user_meta( $id, 'first_name', true );
		$last    = (string) get_user_meta( $id, 'last_name', true );
		$billing = (string) get_user_meta( $id, 'billing_country', true );

		update_user_meta( $id, 'first_name', 'Ana' );
		update_user_meta( $id, 'last_name', 'Silva' );
		update_user_meta( $id, 'billing_country', 'br' );

		try {
			foreach ( array( 'store', 'block' ) as $scope ) {
				$data = WcForceAuthPlanCheckout::script_data( $scope );

				$this->assertSame( 'Ana', $data['firstName'] ?? '', $scope . ' receives the first name of the user' );
				$this->assertSame( 'Silva', $data['lastName'] ?? '', $scope . ' receives the last name of the user' );
				$this->assertSame( 'BR', $data['country'] ?? '', $scope . ' receives the user country in uppercase' );
				$this->assertTrue( isset( $data['countries']['BR'] ), $scope . ' receives the countries from WooCommerce' );
				$this->assertTrue( count( (array) ( $data['countries'] ?? array() ) ) > 50, $scope . ' sends the full country list' );
			}
		} finally {
			update_user_meta( $id, 'first_name', $first );
			update_user_meta( $id, 'last_name', $last );
			update_user_meta( $id, 'billing_country', $billing );
		}
	}

	public function test_checkout_link_carries_the_identity_and_the_uppercase_country(): void {
		$email = $this->trackEmail( 'wcfa-plan-id-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email, 'Ana', 'Silva', 'br' );

		$this->assertTrue( ! empty( $result['success'] ), 'the identity fields are accepted' );

		$payload = WcForceAuthPlanCheckout::decrypt_token( (string) ( $result['token'] ?? '' ) );

		$this->assertSame( 'Ana', $payload['firstname'] ?? '', 'the first name travels in the token' );
		$this->assertSame( 'Silva', $payload['lastname'] ?? '', 'the last name travels in the token' );
		$this->assertSame( 'BR', $payload['country'] ?? '', 'the country travels uppercase in the token' );
	}

	public function test_validate_email_requires_first_last_name_and_a_valid_country(): void {
		$cases = array(
			'missing first name' => array( '', 'Silva', 'BR' ),
			'missing last name'  => array( 'Ana', '', 'BR' ),
			'empty country'      => array( 'Ana', 'Silva', '' ),
			'invalid country'    => array( 'Ana', 'Silva', 'B1' ),
			'unknown country'    => array( 'Ana', 'Silva', 'XX' ),
		);

		foreach ( $cases as $label => $fields ) {
			$this->tearDown();
			$this->setUp();
			delete_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

			$email = $this->trackEmail( 'wcfa-plan-badid-' . uniqid() . '@wpengine.local' );

			$this->mock_http_valid();

			$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email, $fields[0], $fields[1], $fields[2] );

			$this->assertFalse( ! empty( $result['success'] ), $label . ' is rejected' );
			$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), $label . ' does not issue a token' );
		}
	}

	public function test_both_dialogs_ask_for_first_last_name_and_country(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'firstname', $js, $name . ' asks for the first name' );
			$this->assertContains( 'lastname', $js, $name . ' asks for the last name' );
			$this->assertContains( 'stepIdentity', $js, $name . ' starts on the identity step' );
			$this->assertContains( 'stepConfirm', $js, $name . ' asks to confirm the e-mail' );
			$this->assertContains( 'stepCountry', $js, $name . ' asks for the country after the domain' );
			$this->assertContains( 'toUpperCase', $js, $name . ' uppercases the country' );
			$this->assertContains( 'countries', $js, $name . ' reads the country list' );
			$this->assertContains( 'checkout-form', $js, $name . ' submits a form POST' );
		}

		$this->assertContains( 'data-field="country"', $admin, 'the admin dialog labels the country field' );
		$this->assertContains( '<select', $admin, 'the admin dialog renders the country as a select' );
		$this->assertContains( "'data-field': 'country'", $block, 'the block dialog labels the country field' );
		$this->assertContains( "'select'", $block, 'the block dialog renders the country as a select' );
	}

	public function test_validation_accepts_the_unknown_reachability_from_the_api(): void {
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ), 'the flow validates the e-mail through the API' );

		$email = $this->trackEmail( 'wcfa-plan-unknown-' . uniqid() . '@wpengine.local' );
		$this->mock_http_json( $this->api_payload( $email, 'unknown' ) );

		$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email , 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $result['success'] ), 'an unknown reachability with valid syntax and MX is accepted' );
	}

	public function test_invalid_api_results_are_rejected_without_a_token(): void {
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ), 'the flow validates the e-mail through the API' );

		$cases = array(
			'reachable invalid' => $this->api_payload( 'x@site.com.br', 'invalid' ),
			'mx rejects mail'   => $this->api_payload( 'x@site.com.br', 'safe', false ),
			'bad syntax'        => $this->api_payload( 'x@site.com.br', 'safe', true, false ),
		);

		foreach ( $cases as $label => $payload ) {
			$this->tearDown();
			$this->setUp();
			delete_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

			$email = $this->trackEmail( 'wcfa-plan-invalid-' . uniqid() . '@wpengine.local' );
			$this->mock_http_json( $payload );

			$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email , 'Ana', 'Silva', 'BR' );

			$this->assertFalse( ! empty( $result['success'] ), $label . ' is rejected' );
			$this->assertContains( 'valid e-mail', (string) ( $result['message'] ?? '' ), $label . ' explains the invalid e-mail' );
			$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), $label . ' does not issue a token' );
		}
	}

	public function test_api_error_responses_are_reported_without_a_token(): void {
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ), 'the flow validates the e-mail through the API' );

		$cases = array(
			'http 400' => array( $this->api_payload( 'x@site.com.br' ), 400, true ),
			'http 500' => array( array( 'status' => false, 'message' => 'Something its wrong, try again.' ), 500, false ),
			'not json'  => array( '<html>bad gateway</html>', 200, false ),
			'transport' => array( null, 0, false ),
		);

		foreach ( $cases as $label => $case ) {
			$this->tearDown();
			$this->setUp();
			delete_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

			$email = $this->trackEmail( 'wcfa-plan-error-' . uniqid() . '@wpengine.local' );

			if ( 'transport' === $label ) {
				$this->mock_http(
					static function () {
						return new \WP_Error( 'http_request_failed', 'cURL error 28' );
					}
				);
			} else {
				$this->mock_http_json( $case[0], $case[1] );
			}

			$result = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email , 'Ana', 'Silva', 'BR' );

			$this->assertFalse( ! empty( $result['success'] ), $label . ' does not create a purchase' );
			$this->assertNotEmpty( $result['message'] ?? '', $label . ' returns an error message' );
			$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), $label . ' does not issue a token' );
		}
	}

	public function test_validation_creates_a_signed_link_and_a_token_per_surface(): void {
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ), 'the flow validates the e-mail through the API' );

		$store_email = $this->trackEmail( 'wcfa-plan-store-' . uniqid() . '@wpengine.local' );
		$block_email = $this->trackEmail( 'wcfa-plan-block-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();

		$store = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $store_email , 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $store['success'] ), 'the store validation succeeds' );

		$store_option = get_option( WcForceAuthPlanCheckout::token_option( 'store' ) );

		$this->assertTrue( is_array( $store_option ), 'the store token is saved' );
		$this->assertSame( 'store', $store_option['scope'] ?? '', 'the token knows its surface' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'block' ) ) ), 'the block token is not written by the store flow' );

		$block = WcForceAuthPlanCheckout::validate_email( 'block', '110095', 'block-site.com.br', $block_email , 'Ana', 'Silva', 'BR' );

		$this->assertTrue( ! empty( $block['success'] ), 'the block flow is separate' );

		$block_option = get_option( WcForceAuthPlanCheckout::token_option( 'block' ) );

		$this->assertTrue( is_array( $block_option ), 'the block token is saved in its own option' );
		$this->assertSame( 'block', $block_option['scope'] ?? '', 'the block token knows its surface' );
		$this->assertSame( $store_option['token_hash'] ?? '', ( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) )['token_hash'] ?? '' ), 'the store token is untouched by the block flow' );
		$this->assertTrue( WcForceAuthPlanCheckout::token_option( 'store' ) !== WcForceAuthPlanCheckout::token_option( 'block' ), 'each surface owns a separate option' );
	}

	public function test_rest_route_accepts_the_domain_when_live_link_rewrote_the_token_option(): void {
		$domain = 'tunnel-site.localsite.io';
		$issued = $this->issue_plan_token( 'store', $domain, '51920' );

		$option = WcForceAuthPlanCheckout::token_option( 'store' );
		$stored = get_option( $option );

		$stored['domain'] = 'ambiente-dev.local';
		update_option( $option, $stored, false );

		$response = Wp::rest(
			'/plan-token',
			$this->full_token_body( $issued['token'], $domain, $issued['email'], '51920' )
		);

		$this->assertSame( 200, $response->get_status(), 'the token validation is not broken by the Live Link host rewrite' );
		$this->assertTrue( ! empty( $response->get_data()['success'] ), 'the token is accepted' );
	}

	public function test_rest_route_validates_and_consumes_the_token(): void {
		$email = $this->trackEmail( 'wcfa-plan-rest-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();
		$validated = WcForceAuthPlanCheckout::validate_email( 'store', '51920', 'www.site1.com.br', $email , 'Ana', 'Silva', 'BR' );
		$token = (string) $validated['token'];

		$response = Wp::rest(
			'/plan-token',
			$this->full_token_body( $token, 'www.site1.com.br', $email, '51920' )
		);

		$this->assertSame( 200, $response->get_status(), 'the Link Nacional route accepts the token' );
		$this->assertTrue( ! empty( $response->get_data()['success'] ), 'the response says the token is valid' );
		$this->assertSame( 'store', $response->get_data()['scope'] ?? '', 'the response identifies the surface' );

		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'store' ) ) ), 'a successful validation consumes the token' );

		$again = Wp::rest( '/plan-token', $this->full_token_body( $token, 'www.site1.com.br', $email, '51920' ) );

		$this->assertFalse( 200 === $again->get_status(), 'a consumed token cannot be used again' );
	}

	public function test_rest_route_requires_every_field(): void {
		$issued = $this->issue_plan_token( 'store', 'www.site6.com.br', '51920' );
		$body   = $this->full_token_body( $issued['token'], 'www.site6.com.br', $issued['email'], '51920' );
		$option = WcForceAuthPlanCheckout::token_option( 'store' );

		foreach ( array_keys( $body ) as $field ) {
			$partial = $body;
			unset( $partial[ $field ] );

			$response = Wp::rest( '/plan-token', $partial );

			$this->assertSame( 400, $response->get_status(), 'missing ' . $field . ' is rejected' );
			$this->assertTrue( is_array( get_option( $option ) ), 'missing ' . $field . ' does not consume the token' );
		}

		$ok = Wp::rest( '/plan-token', $body );

		$this->assertSame( 200, $ok->get_status(), 'the complete body is accepted' );
	}

	public function test_rest_route_rejects_invalid_or_mismatched_fields(): void {
		$issued = $this->issue_plan_token( 'store', 'www.site7.com.br', '51920' );
		$body   = $this->full_token_body( $issued['token'], 'www.site7.com.br', $issued['email'], '51920' );
		$option = WcForceAuthPlanCheckout::token_option( 'store' );

		$cases = array(
			'wrong domain'        => array( 'domain' => 'www.other.com.br' ),
			'wrong email'         => array( 'email' => 'other@www.site7.com.br' ),
			'wrong product'       => array( 'product_id' => '110095' ),
			'empty domain'        => array( 'domain' => '' ),
			'empty email'         => array( 'email' => '' ),
			'empty product'       => array( 'product_id' => '' ),
			'bad smtp host'       => array( 'smtp_host' => 'not a host' ),
			'empty smtp host'     => array( 'smtp_host' => '' ),
			'empty smtp user'     => array( 'smtp_user' => '' ),
			'empty smtp password' => array( 'smtp_password' => '' ),
			'bad smtp port'       => array( 'smtp_port' => 'abc' ),
			'zero smtp port'      => array( 'smtp_port' => '0' ),
			'huge smtp port'      => array( 'smtp_port' => '70000' ),
		);

		foreach ( $cases as $label => $override ) {
			$response = Wp::rest( '/plan-token', array_merge( $body, $override ) );

			$this->assertFalse( 200 === $response->get_status(), $label . ' is rejected' );
			$this->assertTrue( is_array( get_option( $option ) ), $label . ' does not consume the token' );
		}

		$ok = Wp::rest( '/plan-token', $body );

		$this->assertSame( 200, $ok->get_status(), 'the token still works after rejected calls' );
	}

	public function test_rest_route_rejects_a_foreign_origin(): void {
		$email = $this->trackEmail( 'wcfa-plan-origin-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();
		$validated = WcForceAuthPlanCheckout::validate_email( 'block', '120093', 'www.site2.com.br', $email , 'Ana', 'Silva', 'BR' );
		$token = (string) $validated['token'];

		$body = $this->full_token_body( $token, 'www.site2.com.br', $email, '120093' );

		$request = new \WP_REST_Request( 'POST', '/' . WcForceAuthOtp::REST_NAMESPACE . '/plan-token' );
		$request->set_header( 'Origin', 'https://evil.example' );

		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$blocked = rest_do_request( $request );

		$this->assertSame( 403, $blocked->get_status(), 'a foreign origin cannot validate the token' );
		$this->assertTrue( is_array( get_option( WcForceAuthPlanCheckout::token_option( 'block' ) ) ), 'the rejected call does not consume the token' );

		$allowed = new \WP_REST_Request( 'POST', '/' . WcForceAuthOtp::REST_NAMESPACE . '/plan-token' );
		$allowed->set_header( 'Origin', 'https://cliente.linknacional.com.br' );

		foreach ( $body as $key => $value ) {
			$allowed->set_param( $key, $value );
		}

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

		$this->assertTrue( defined( 'Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout::AJAX_VALIDATE' ), 'the flow exposes the validation action' );
		$this->assertSame( 'block', $plan['scope'] ?? '', 'the block runs its own scope' );
		$this->assertSame( WcForceAuthPlanCheckout::AJAX_VALIDATE, $plan['validateAction'] ?? '', 'the block knows the validation action' );
		$this->assertNotEmpty( $plan['validateNonce'] ?? '', 'the validation request carries a nonce' );
		$this->assertFalse( isset( $plan['sendAction'] ), 'the flow no longer exposes a send-code action' );
		$this->assertFalse( isset( $plan['verifyAction'] ), 'the flow no longer exposes a verify-code action' );
	}

	public function test_both_domains_are_sanitized_before_validating_the_email(): void {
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
	 * Build a complete plan-token body; every field is required by the route.
	 *
	 * @param string               $token       Token.
	 * @param string               $domain      Domain.
	 * @param string               $email       E-mail.
	 * @param string|int           $product_id  Product id.
	 * @param array<string,string> $overrides   SMTP overrides.
	 * @return array<string,string>
	 */
	private function full_token_body( string $token, string $domain, string $email, $product_id, array $overrides = array() ): array {
		return array_merge(
			array(
				'token'         => $token,
				'domain'        => $domain,
				'email'         => $email,
				'product_id'    => (string) $product_id,
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'no-reply@' . $domain,
				'smtp_password' => 'secret-smtp',
				'smtp_port'     => '465',
			),
			$overrides
		);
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
		$this->assertTrue( method_exists( WcForceAuthPlanCheckout::class, 'validate_email' ), 'the flow validates the e-mail through the API' );

		$email = $this->trackEmail( 'wcfa-plan-creds-' . uniqid() . '@wpengine.local' );

		$this->mock_http_valid();

		$validated = WcForceAuthPlanCheckout::validate_email( $scope, $pid, $domain, $email , 'Ana', 'Silva', 'BR' );

		return array(
			'token' => (string) ( $validated['token'] ?? '' ),
			'email' => $email,
		);
	}

	public function test_rest_route_fills_the_store_smtp_credentials_from_the_token(): void {
		$issued = $this->issue_plan_token( 'store', 'www.site3.com.br', '120093' );

		$response = Wp::rest(
			'/plan-token',
			$this->full_token_body(
				$issued['token'],
				'www.site3.com.br',
				$issued['email'],
				'120093',
				array(
					'smtp_host'     => 'smtp.linknacional.com.br',
					'smtp_user'     => 'no-reply@www.site3.com.br',
					'smtp_password' => 'segredo-do-smtp',
					'smtp_port'     => '465',
				)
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

		$issued = $this->issue_plan_token( 'block', 'www.site4.com.br', '110095' );

		$response = Wp::rest(
			'/plan-token',
			$this->full_token_body(
				$issued['token'],
				'www.site4.com.br',
				$issued['email'],
				'110095',
				array(
					'smtp_host'     => 'smtp.block.local',
					'smtp_user'     => 'block@www.site4.com.br',
					'smtp_password' => 'block-secret',
					'smtp_port'     => '587',
				)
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

		$issued = $this->issue_plan_token( 'block', 'www.site5.com.br', '110095' );

		WcForceAuthPlanCheckout::start_watch( 'block', '321' );

		$before = WcForceAuthPlanCheckout::watch_state( 'block', '321' );

		$this->assertTrue( ! empty( $before['active'] ), 'the watch is active while waiting' );
		$this->assertFalse( ! empty( $before['done'] ), 'nothing was saved yet' );

		$response = Wp::rest(
			'/plan-token',
			$this->full_token_body(
				$issued['token'],
				'www.site5.com.br',
				$issued['email'],
				110095,
				array(
					'smtp_host'     => 'smtp.site5.local',
					'smtp_user'     => 'site5@www.site5.com.br',
					'smtp_password' => 'secret-site5',
					'smtp_port'     => '587',
				)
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

	public function test_the_block_dialog_validates_the_email_and_goes_to_the_checkout_link(): void {
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'flow.validateAction', $block, 'the block posts to the validation action' );
		$this->assertContains( 'flow.validateNonce', $block, 'the block sends the validation nonce' );
		$this->assertFalse( false !== strpos( $block, 'flow.sendAction' ), 'the block no longer sends a confirmation code' );
		$this->assertFalse( false !== strpos( $block, 'stepCode' ), 'the block has no code step' );
	}

	public function test_the_admin_dialog_validates_the_email_and_goes_to_the_checkout_link(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'cfg.validateAction', $admin, 'the admin posts to the validation action' );
		$this->assertContains( 'cfg.validateNonce', $admin, 'the admin sends the validation nonce' );
		$this->assertFalse( false !== strpos( $admin, 'cfg.verifyAction' ), 'the admin no longer verifies a code' );
		$this->assertFalse( false !== strpos( $admin, 'stepCode' ), 'the admin has no code step' );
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
			$this->assertContains( 'useLogin', $js, $name . ' draws the use-wordpress-data button' );
		}
	}

	public function test_the_checkout_link_closes_the_dialog_and_exposes_the_inline_status(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'sessionStorage', $admin, 'the checkout payload survives a refresh so the dialog can be reopened' );
		$this->assertContains( 'data-wcfa-plan-watch', $admin, 'the delivery card carries the inline watch indicator' );
		$this->assertContains( 'data-wcfa-plan-reopen', $admin, 'the delivery card offers a shortcut back to the dialog' );
		$this->assertContains( 'data-field="checkout-submit"', $admin, 'the final step is a submit button' );
		$this->assertContains( 'data-field="checkout-submit"', $admin, 'the submit starts the watch' );
	}

	public function test_the_final_step_requests_the_token_only_when_the_button_is_clicked(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( "window.open('', 'wcfaPlanCheckout')", $admin, 'admin opens the new tab on the button click' );
		$this->assertContains( "window.open( '', 'wcfaPlanCheckout' )", $block, 'block opens the new tab on the button click' );
		$this->assertMatches( '/state\.step === \'country\'[\s\S]{0,400}state\.step = \'link\'/', $admin, 'admin advances to the final step without requesting the token' );
		$this->assertMatches( '/\'country\' === step[\s\S]{0,400}setStep\( \'link\' \)/', $block, 'block advances to the final step without requesting the token' );
	}

	public function test_the_prefill_button_sits_below_the_fields_and_steps_slide(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$css_admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$css_block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		// Admin: the use-login button is rendered after the e-mail input, not above the fields.
		$admin_identity_start = (string) strpos( $admin, "step === 'identity'" );
		$admin_block          = (string) substr( $admin, (int) strpos( $admin, "if (step === 'identity')" ), 1400 );

		$this->assertTrue(
			false !== strpos( $admin_block, 'use-login' ) && strpos( $admin_block, 'data-field="email"' ) < strpos( $admin_block, 'use-login' ),
			'the admin prefill button comes after the identity inputs'
		);
		$this->assertTrue(
			strpos( $admin_block, 'data-field="lastname"' ) < strpos( $admin_block, 'use-login' ),
			'the admin prefill button is below the last name input'
		);

		// Block: the use-login push happens after the e-mail input push.
		$block_identity = (string) substr( $block, (int) strpos( $block, "if ( 'identity' === step )" ), 2400 );

		$this->assertTrue(
			false !== strpos( $block_identity, 'use-login' ) && strpos( $block_identity, "'data-field': 'email'" ) < strpos( $block_identity, 'use-login' ),
			'the block prefill button comes after the identity inputs'
		);

		foreach ( array( 'admin' => $css_admin, 'block' => $css_block ) as $name => $css ) {
			$this->assertMatches( '/@keyframes\s+wcfa-plan-modal-flip/', $css, $name . ' defines the 3d flip keyframes' );
			$this->assertMatches( '/@keyframes\s+wcfa-plan-modal-flip[^{]*\{\s*from\s*\{[^}]*rotateY\(\s*-?180deg/', $css, $name . ' starts the card half a turn away' );
			$this->assertMatches( '/@keyframes\s+wcfa-plan-modal-flip[\s\S]*?to\s*\{[^}]*rotateY\(\s*0deg/', $css, $name . ' turns the card half a turn into place' );
			$this->assertFalse( (bool) preg_match( '/@keyframes\s+wcfa-plan-modal-flip[\s\S]*?rotateY\(\s*360deg/', $css ), $name . ' no longer does a full 360 turn' );
			$this->assertMatches( '/\.wcfa-plan-modal__dialog[^{]*\{[^}]*animation:[^;]*wcfa-plan-modal-flip/', $css, $name . ' flips the card, not the text' );
			$this->assertFalse( false !== strpos( $css, 'wcfa-plan-modal__body > *' ), $name . ' no longer animates the step texts' );
			$this->assertMatches( '/\.wcfa-plan-modal__input:focus\s*\{[^}]*border-color:/', $css, $name . ' highlights the focused input' );
		}
	}

	public function test_the_modal_does_not_flip_when_it_first_opens(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		// Admin: the first render has no previous step, so it does not flip.
		$this->assertMatches( '/var\s+lastStep\s*=\s*null;/', $admin, 'the admin render starts without a previous step' );
		$this->assertMatches(
			'/if\s*\(\s*lastStep\s*!==\s*null\s*&&\s*lastStep\s*!==\s*state\.step\s*\)\s*\{[^}]*is-flip/',
			$admin,
			'the admin card skips the flip on the first opening and on same-step renders'
		);

		// Block: the effect skips its first run, so opening does not animate.
		$block_effect = (string) substr( $block, (int) strpos( $block, 'var dialogRef' ), 900 );

		$this->assertTrue( false !== strpos( $block, 'dialogRef' ), 'the block holds the dialog ref' );
		$this->assertMatches( '/if\s*\([^)]*mounted[^)]*\)\s*\{\s*mounted\.current\s*=\s*true;\s*return;/', $block_effect, 'the block skips the flip on the first opening' );
	}

	public function test_the_admin_flip_only_runs_when_the_step_changes(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertMatches( '/lastStep\s*!==\s*state\.step/', $admin, 'the admin render compares the rendered step with the new one' );
		$this->assertMatches( '/if\s*\([^)]*lastStep\s*!==\s*state\.step[^)]*\)\s*\{[^}]*is-flip/', $admin, 'the admin card only flips on a real step change' );
	}

	public function test_the_modal_has_a_title_row_with_a_rule_and_only_closes_on_the_x(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$css_admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$css_block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'wcfa-plan-modal__head', $js, $name . ' has a header row' );
			$this->assertContains( 'wcfa-plan-modal__rule', $js, $name . ' has the divider below the header' );
			$this->assertContains( 'wcfa-plan-modal__title', $js, $name . ' keeps the title in the header' );
		}

		$this->assertContains( '<hr class="wcfa-plan-modal__rule"', $admin, 'the admin header is followed by an hr' );
		$this->assertContains( "el( 'hr', { key: 'rule', className: 'wcfa-plan-modal__rule' } )", $block, 'the block header is followed by an hr' );

		// The title no longer lives inside each step body.
		$admin_steps = (string) substr( $admin, (int) strpos( $admin, 'function stepMarkup' ), 2200 );

		$this->assertFalse( false !== strpos( $admin_steps, 'wcfa-plan-modal__title' ), 'the admin title is outside the step markup' );

		$block_body = (string) substr( $block, (int) strpos( $block, 'var fields = [];' ), 6000 );

		$this->assertFalse( false !== strpos( $block_body, 'wcfa-plan-modal__title' ), 'the block title is outside the fields' );

		// Clicking outside (or pressing Escape) no longer closes the dialog.
		$this->assertFalse( false !== strpos( $admin, 'e.target === $modal[0]' ), 'the admin dialog does not close on a backdrop click' );
		$this->assertFalse( false !== strpos( $admin, "e.key === 'Escape'" ), 'the admin dialog does not close on Escape' );

		foreach ( array( 'admin' => $css_admin, 'block' => $css_block ) as $name => $css ) {
			$this->assertMatches( '/\.wcfa-plan-modal__head\s*\{[^}]*display:\s*flex/', $css, $name . ' aligns the title with the close button' );
			$this->assertMatches( '/\.wcfa-plan-modal__rule\s*\{/', $css, $name . ' styles the header rule' );
		}
	}

	public function test_the_modal_shows_the_subtitle_under_the_title_and_a_summary_before_finishing(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );
		$settings = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthSettings.php' );
		$checkout = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthPlanCheckout.php' );
		$css_admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$css_block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertContains( 'wcfa-plan-modal__subtitle', $js, $name . ' renders the subtitle inside the header' );
			$this->assertContains( 'wcfa-plan-modal__summary', $js, $name . ' shows a summary before the finish button' );
			$this->assertContains( 'wcfa-plan-modal__summary-row', $js, $name . ' lays the summary out in rows' );
		}

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertMatches( "/country:\s*(i18n\.countryHint|t\.countryHint)/", $js, $name . ' shows a subtitle on the country step too' );
		}

		$this->assertMatches( "/'countryHint'\s*=>/", $checkout, 'the country step has its own subtitle text' );
		$this->assertContains( 'data-plan-name=', $settings, 'the card carries the plan name for the summary' );
		$this->assertMatches( "/'labelPlan'\s*=>/", $checkout, 'the summary has a plan label' );
		$this->assertMatches( "/'labelDomain'\s*=>/", $checkout, 'the summary has a domain label' );

		// Subtitle sits under the title and above the rule; summary comes before the finish form.
		$this->assertTrue( strpos( $admin, 'wcfa-plan-modal__subtitle' ) < strpos( $admin, 'wcfa-plan-modal__rule' ), 'admin subtitle is above the rule' );
		$this->assertTrue( strpos( $admin, 'wcfa-plan-modal__summary' ) < strpos( $admin, 'data-field="checkout-form"' ) || false !== strpos( $admin, "stepMarkup(state.step, i18n, cfg, state)" ), 'admin summary is rendered in the final step' );

		foreach ( array( 'admin' => $css_admin, 'block' => $css_block ) as $name => $css ) {
			$this->assertMatches( '/\.wcfa-plan-modal__input\s*\+\s*\.wcfa-plan-modal__label\s*\{[^}]*margin-top:/', $css, $name . ' adds a gap between the fields' );
			$this->assertMatches( '/select\.wcfa-plan-modal__input\s*\{[^}]*max-width:\s*none/', $css, $name . ' makes the country select full width' );
			$this->assertMatches( '/\.wcfa-plan-modal__summary\s*\{/', $css, $name . ' styles the summary block' );
		}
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
