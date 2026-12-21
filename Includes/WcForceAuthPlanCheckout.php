<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "Choose plan" purchase flow: domain, e-mail validation, token and the
 * signed checkout link.
 *
 * The purchase starts on one of the plan cards shown on the plugin screen or
 * in the Gutenberg block editor. The customer confirms the domain they will
 * authenticate, the e-mail is validated by the Link Nacional API (syntax, MX
 * and reachability) and the customer gets back a checkout link carrying a
 * temporary token. Link Nacional's WHMCS receives that token and calls the
 * open REST route to validate it; a valid validation consumes the token so it
 * cannot be replayed.
 *
 * The plugin screen and the block editor are separate resources: each one has
 * its own scope and its own token option. The two never read or overwrite each
 * other.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthPlanCheckout {

	/**
	 * AJAX action that validates the e-mail and returns the checkout link.
	 */
	public const AJAX_VALIDATE = 'wc_force_auth_plan_validate_email';

	/**
	 * AJAX action that watches for the credentials delivered by the webhook.
	 */
	public const AJAX_WATCH = 'wc_force_auth_plan_watch';

	/**
	 * Seconds the post-checkout watch stays active after the link is clicked.
	 */
	public const WATCH_TTL_SECONDS = 300;

	/**
	 * Poll interval, in milliseconds, while the watch is active.
	 */
	public const WATCH_INTERVAL_MS = 10000;

	/**
	 * Scopes the flow runs under, one per surface.
	 *
	 * @var string[]
	 */
	public const SCOPES = array( 'store', 'block' );

	/**
	 * REST route (inside WcForceAuthOtp::REST_NAMESPACE) that validates a token.
	 */
	public const REST_ROUTE = '/plan-token';

	/**
	 * Endpoint that receives the encrypted token form POST.
	 */
	public const CHECKOUT_ACTION = 'https://cliente.linknacional.com.br/solicitar/smtp/';

	/**
	 * AJAX action that validates the e-mail before the confirmation step.
	 */
	public const AJAX_CHECK = 'wc_force_auth_plan_check_email';

	/**
	 * Minutes a generated token stays valid.
	 */
	public const TOKEN_TTL_MINUTES = 30;

	/**
	 * Token payload version and AEAD context.
	 */
	public const TOKEN_VERSION = 1;
	public const TOKEN_AAD = 'lkn-smtp-checkout:v1';

	/**
	 * Plan product id (card) to the WHMCS plan id used in the token.
	 *
	 * @var array<string,int>
	 */
	public const PLAN_PIDS = array(
		'51920'  => 192,
		'110095' => 193,
		'120093' => 195,
	);

	/**
	 * Link Nacional API that validates an e-mail address.
	 */
	public const VALIDATE_EMAIL_URL = 'https://api.linknacional.com/v1/validate/email_info';

	/**
	 * Hosts allowed to call the open token route.
	 *
	 * @var string[]
	 */
	public const ALLOWED_ORIGINS = array(
		'cliente.linknacional.com.br',
		'www.linknacional.com.br',
		'linknacional.com.br',
		'www.linknacional.com',
		'linknacional.com',
	);

	/**
	 * Normalize a scope to one of the two supported surfaces.
	 *
	 * @param mixed $scope Raw scope.
	 * @return string store|block
	 */
	public static function normalize_scope( $scope ): string {
		$scope = is_string( $scope ) ? $scope : '';

		return in_array( $scope, self::SCOPES, true ) ? $scope : 'store';
	}

	/**
	 * Option that holds the current token of a scope.
	 *
	 * Each surface owns one option: the plugin screen and the block editor can
	 * have a pending purchase at the same time without stepping on each other.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function token_option( string $scope ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_token_' . $scope;
	}

	/**
	 * Option that holds the post-checkout watch flag of a scope.
	 *
	 * The flag remembers which page started the watch (the plugin screen or the
	 * post id in the block editor) and expires after a few minutes, so a refresh
	 * resumes the polling only on the page that started it.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function watch_option( string $scope ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_watch_' . $scope;
	}

	/**
	 * Hash used for stored tokens.
	 *
	 * The plain value never touches the database: the option keeps the hash.
	 *
	 * @param string $value Plain value.
	 * @return string
	 */
	public static function hash_token( $value ): string {
		return hash( 'sha256', (string) $value );
	}

	/**
	 * Shared AES-256-GCM key, 32 raw bytes.
	 *
	 * Read from the `wc_force_auth_plan_key` filter, the
	 * WC_FORCE_AUTH_PLAN_KEY constant or the same environment variable, always
	 * as 64 hex characters.
	 *
	 * @return string Raw key or empty string when not configured.
	 */
	public static function token_key(): string {
		$hex = (string) apply_filters( 'wc_force_auth_plan_key', '' );

		if ( '' === $hex && defined( 'WC_FORCE_AUTH_PLAN_KEY' ) ) {
			$hex = (string) WC_FORCE_AUTH_PLAN_KEY;
		}

		if ( '' === $hex ) {
			$hex = (string) getenv( 'WC_FORCE_AUTH_PLAN_KEY' );
		}

		$hex = trim( $hex );

		if ( ! preg_match( '/^[a-fA-F0-9]{64}$/', $hex ) ) {
			return '';
		}

		return (string) hex2bin( $hex );
	}

	/**
	 * Whether the checkout key is configured in this environment.
	 *
	 * The token is signed with a key shared by environment: the WordPress side
	 * and the Link Nacional endpoint must hold the same 64 hex characters.
	 * Without it no token can be issued, so the plan purchase is unavailable.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== self::token_key();
	}

	/**
	 * Refusal used when the environment has no checkout key.
	 *
	 * The message names the missing configuration on purpose: the only people
	 * who reach this flow are store administrators, and the generic "try again"
	 * hides a problem that no retry can fix.
	 *
	 * @return array<string,mixed>
	 */
	private static function missing_key_result(): array {
		return array(
			'success' => false,
			'message' => __( 'Checkout unavailable: define the shared WC_FORCE_AUTH_PLAN_KEY (64 hex characters) for this environment.', 'woo-force-authentification-before-checkout' ),
		);
	}

	/**
	 * Encrypt a token payload into base64url(iv || ciphertext || tag).
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return string Token or empty string when the key is missing.
	 */
	public static function encrypt_token( array $payload ): string {
		$key = self::token_key();

		if ( '' === $key ) {
			return '';
		}

		$plain = wp_json_encode( $payload );

		if ( ! is_string( $plain ) ) {
			return '';
		}

		$iv  = random_bytes( 12 );
		$tag = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::TOKEN_AAD, 16 );

		if ( false === $cipher || 16 !== strlen( $tag ) ) {
			return '';
		}

		return rtrim( strtr( base64_encode( $iv . $cipher . $tag ), '+/', '-_' ), '=' );
	}

	/**
	 * Decrypt a token produced by encrypt_token().
	 *
	 * @param string $token Token.
	 * @return array<string,mixed>|null
	 */
	public static function decrypt_token( string $token ): ?array {
		$key = self::token_key();

		if ( '' === $key || '' === $token || ! preg_match( '/^[A-Za-z0-9_-]+$/', $token ) ) {
			return null;
		}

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
		$plain  = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::TOKEN_AAD );

		if ( false === $plain ) {
			return null;
		}

		$data = json_decode( (string) $plain, true );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * WHMCS plan id for a card product id, 0 when not mapped.
	 *
	 * @param string $product_id Card product id.
	 * @return int
	 */
	public static function plan_pid( string $product_id ): int {
		return (int) ( self::PLAN_PIDS[ $product_id ] ?? 0 );
	}

	/**
	 * Whether a submitted domain is the one a stored record was issued for.
	 *
	 * The text stored in the option can be rewritten by a Live Link host fix
	 * (tunnel host -> local host), so the hash of the normalized domain is the
	 * source of truth. Records written before the hash exist fall back to the
	 * stored text.
	 *
	 * @param string              $domain Normalized domain being verified.
	 * @param array<string,mixed> $data   Stored record.
	 * @return bool
	 */
	private static function domain_matches( string $domain, array $data ): bool {
		if ( isset( $data['domain_hash'] ) ) {
			return hash_equals( (string) $data['domain_hash'], self::hash_token( $domain ) );
		}

		return $domain === (string) ( $data['domain'] ?? '' );
	}

	/**
	 * Normalize a customer domain to the bare root host.
	 *
	 * Drops scheme, path, query, fragment, port and surrounding spaces, so
	 * `https://www.site1.com.br/loja?x=1` becomes `www.site1.com.br`. Returns an
	 * empty string when what is left is not a valid host.
	 *
	 * @param mixed $raw Raw domain input.
	 * @return string
	 */
	public static function sanitize_domain( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}

		$value = trim( (string) $raw );

		if ( '' === $value ) {
			return '';
		}

		// Reject whitespace inside the value before parsing anything.
		if ( preg_match( '/\s/', $value ) ) {
			return '';
		}

		if ( false === strpos( $value, '://' ) ) {
			$value = 'http://' . $value;
		}

		$parts = parse_url( $value );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( (string) $parts['host'] );
		$host = rtrim( $host, '.' );

		// IDN in punycode, as the token contract requires.
		if ( preg_match( '/[^\x20-\x7E]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$encoded = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );

			if ( ! is_string( $encoded ) || '' === $encoded ) {
				return '';
			}

			$host = strtolower( $encoded );
		}

		if ( strlen( $host ) > 253 ) {
			return '';
		}

		if ( ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * ISO 3166-1 alpha-2 country codes from WooCommerce, code => name.
	 *
	 * @return array<string,string>
	 */
	public static function countries(): array {
		$list = array();

		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && method_exists( WC()->countries, 'get_countries' ) ) {
			$list = (array) WC()->countries->get_countries();
		}

		$out = array();

		foreach ( $list as $code => $name ) {
			$code = strtoupper( (string) $code );

			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$out[ $code ] = (string) $name;
			}
		}

		return $out;
	}

	/**
	 * Normalize a person name: trimmed, single-spaced, letters only.
	 *
	 * @param mixed $raw Raw name.
	 * @return string
	 */
	public static function sanitize_name( $raw ): string {
		$value = sanitize_text_field( (string) $raw );
		$value = trim( preg_replace( '/\s+/', ' ', $value ) );

		if ( '' === $value || ( function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value ) ) > 60 ) {
			return '';
		}

		if ( ! preg_match( '/^[\p{L}\p{M}][\p{L}\p{M}\' . -]*$/u', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Normalize an e-mail address: trimmed, lowercase, at most 254 characters.
	 *
	 * @param mixed $raw Raw e-mail.
	 * @return string
	 */
	public static function sanitize_plan_email( $raw ): string {
		$email = strtolower( trim( sanitize_email( (string) $raw ) ) );

		if ( '' === $email || strlen( $email ) > 254 ) {
			return '';
		}

		return $email;
	}

	/**
	 * Normalize a country to the uppercase ISO alpha-2 code WooCommerce uses.
	 *
	 * @param mixed $raw Raw country.
	 * @return string
	 */
	public static function sanitize_country( $raw ): string {
		$code = strtoupper( trim( sanitize_text_field( (string) $raw ) ) );

		if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return '';
		}

		$countries = self::countries();

		return isset( $countries[ $code ] ) ? $code : '';
	}

	/**
	 * Find a plan by its product id.
	 *
	 * @param string $pid Product id.
	 * @return array<string,mixed>|null
	 */
	private static function find_plan( string $pid ): ?array {
		foreach ( WcForceAuthSettings::smtp_plans() as $plan ) {
			if ( isset( $plan['product_id'] ) && (string) $plan['product_id'] === $pid ) {
				return $plan;
			}
		}

		return null;
	}

	/**
	 * Transient key that marks an e-mail as validated by the API for a surface
	 * and user, so the final submit does not call the API twice.
	 *
	 * @param string $scope Scope.
	 * @param string $email Normalized e-mail.
	 * @return string
	 */
	private static function checked_key( string $scope, string $email ): string {
		return 'wcfa_plan_checked_' . md5( $scope . '|' . get_current_user_id() . '|' . $email );
	}

	/**
	 * Validate names and e-mail against the Link Nacional API.
	 *
	 * Runs when the customer leaves the identity step, before the confirmation
	 * step. A valid answer marks the e-mail so the final submit can skip a
	 * second API round trip.
	 *
	 * @param string $scope      store|block.
	 * @param mixed  $email      Raw e-mail.
	 * @param mixed  $first_name Raw first name.
	 * @param mixed  $last_name  Raw last name.
	 * @return array<string,mixed>
	 */
	public static function check_email( $scope, $email, $first_name, $last_name ): array {
		$scope = self::normalize_scope( $scope );

		if ( ! self::is_configured() ) {
			return self::missing_key_result();
		}

		$email      = self::sanitize_plan_email( $email );
		$first_name = self::sanitize_name( $first_name );
		$last_name  = self::sanitize_name( $last_name );

		if ( '' === $first_name || '' === $last_name ) {
			return array(
				'success' => false,
				'message' => __( 'Enter your first and last name.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'success' => false,
				'message' => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$check = self::email_check_api( $email );

		if ( 'valid' !== $check ) {
			return array(
				'success' => false,
				'message' => ( 'invalid' === $check )
					? __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' )
					: __( 'Could not validate the e-mail. Please try again.', 'woo-force-authentification-before-checkout' ),
			);
		}

		set_transient( self::checked_key( $scope, $email ), 1, 10 * MINUTE_IN_SECONDS );

		return array(
			'success'   => true,
			'email'     => $email,
			'firstname' => $first_name,
			'lastname'  => $last_name,
		);
	}

	/**
	 * Validate the purchase form and issue the encrypted checkout token.
	 *
	 * The token is an AES-256-GCM payload with the WHMCS plan id (pid), domain,
	 * e-mail, identity and a single-use jti; the dialog submits it as a form
	 * POST to the Link Nacional endpoint. A local record per surface keeps the
	 * scope and lets the webhook consume it once.
	 *
	 * @param string $scope      store|block.
	 * @param mixed  $pid        Card product id.
	 * @param mixed  $domain     Raw domain.
	 * @param mixed  $email      Raw e-mail.
	 * @param mixed  $first_name Raw first name.
	 * @param mixed  $last_name  Raw last name.
	 * @param mixed  $country    Raw country.
	 * @return array<string,mixed>
	 */
	public static function validate_email( $scope, $pid, $domain, $email, $first_name = '', $last_name = '', $country = '' ): array {
		$scope = self::normalize_scope( $scope );

		if ( ! self::is_configured() ) {
			return self::missing_key_result();
		}

		$pid        = sanitize_text_field( (string) $pid );
		$domain     = self::sanitize_domain( $domain );
		$email      = self::sanitize_plan_email( $email );
		$first_name = self::sanitize_name( $first_name );
		$last_name  = self::sanitize_name( $last_name );
		$country    = self::sanitize_country( $country );

		if ( '' === $first_name || '' === $last_name ) {
			return array(
				'success' => false,
				'message' => __( 'Enter your first and last name.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( '' === $country ) {
			return array(
				'success' => false,
				'message' => __( 'Select a valid country.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'success' => false,
				'message' => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( '' === $domain ) {
			return array(
				'success' => false,
				'message' => __( 'Enter a valid domain, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$plan = self::find_plan( $pid );

		if ( null === $plan ) {
			return array(
				'success' => false,
				'message' => __( 'The selected plan was not found.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$pid_int = self::plan_pid( $pid );

		if ( 0 === $pid_int ) {
			return array(
				'success' => false,
				'message' => __( 'The selected plan was not found.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$checked_key = self::checked_key( $scope, $email );

		if ( ! get_transient( $checked_key ) ) {
			$check = self::email_check_api( $email );

			if ( 'valid' !== $check ) {
				return array(
					'success' => false,
					'message' => ( 'invalid' === $check )
						? __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' )
						: __( 'Could not validate the e-mail. Please try again.', 'woo-force-authentification-before-checkout' ),
				);
			}
		}

		delete_transient( $checked_key );

		$now   = time();
		$exp   = $now + ( self::TOKEN_TTL_MINUTES * 60 );
		$jti   = bin2hex( random_bytes( 16 ) );
		$token = self::encrypt_token(
			array(
				'v'         => self::TOKEN_VERSION,
				'pid'       => $pid_int,
				'domain'    => $domain,
				'email'     => $email,
				'firstname' => $first_name,
				'lastname'  => $last_name,
				'country'   => $country,
				'iat'       => $now,
				'exp'       => $exp,
				'jti'       => $jti,
			)
		);

		if ( '' === $token ) {
			return array(
				'success' => false,
				'message' => __( 'Could not start the checkout. Please try again.', 'woo-force-authentification-before-checkout' ),
			);
		}

		update_option(
			self::token_option( $scope ),
			array(
				'token_hash'  => self::hash_token( $token ),
				'jti_hash'    => self::hash_token( $jti ),
				'scope'       => $scope,
				'domain'      => $domain,
				'domain_hash' => self::hash_token( $domain ),
				'email'       => $email,
				'product_id'  => $pid,
				'pid'         => $pid_int,
				'expires_at'  => $exp,
			),
			false
		);

		return array(
			'success'   => true,
			'action'    => (string) apply_filters( 'wc_force_auth_plan_checkout_action', self::CHECKOUT_ACTION ),
			'domain'    => $domain,
			'email'     => $email,
			'firstname' => $first_name,
			'lastname'  => $last_name,
			'country'   => $country,
			'token'     => $token,
		);
	}

	/**
	 * Ask the Link Nacional API whether an e-mail can receive messages.
	 *
	 * The API answers 200 with status true and syntax/MX/reachability details,
	 * 400/404 for an invalid address, 500 when its own lookup fails; a
	 * transport error or any other shape means the service is unavailable.
	 *
	 * @param string $email Sanitized e-mail.
	 * @return string valid|invalid|error
	 */
	private static function email_check_api( string $email ): string {
		$url = add_query_arg(
			array( 'to_email' => $email ),
			self::VALIDATE_EMAIL_URL
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return 'error';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 400 === $code || 404 === $code ) {
			return 'invalid';
		}

		if ( 200 !== $code ) {
			return 'error';
		}

		$payload = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $payload ) ) {
			return 'error';
		}

		if ( empty( $payload['status'] ) || empty( $payload['data'] ) || ! is_array( $payload['data'] ) ) {
			$message = isset( $payload['message'] ) ? (string) $payload['message'] : '';

			return false !== stripos( $message, 'invalid' ) ? 'invalid' : 'error';
		}

		$data   = $payload['data'];
		$syntax = isset( $data['syntax'] ) && is_array( $data['syntax'] ) ? $data['syntax'] : array();
		$mx     = isset( $data['mx'] ) && is_array( $data['mx'] ) ? $data['mx'] : array();
		$reach  = isset( $data['is_reachable'] ) ? strtolower( (string) $data['is_reachable'] ) : '';

		$valid_syntax = ! empty( $syntax['is_valid_syntax'] );
		$accepts_mail = ! empty( $mx['accepts_mail'] );

		if ( ! $valid_syntax || ! $accepts_mail || 'invalid' === $reach ) {
			return 'invalid';
		}

		// safe, risky (catch-all) and unknown all mean the domain accepts mail;
		// only an explicit invalid mailbox stops the checkout.
		return in_array( $reach, array( 'safe', 'risky', 'unknown' ), true ) ? 'valid' : 'error';
	}

	/**
	 * AJAX handler: validate names and e-mail before the confirmation step.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_check_email(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_CHECK );

		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$first = isset( $_POST['firstname'] ) ? sanitize_text_field( wp_unslash( $_POST['firstname'] ) ) : '';
		$last  = isset( $_POST['lastname'] ) ? sanitize_text_field( wp_unslash( $_POST['lastname'] ) ) : '';

		$result = self::check_email( $scope, $email, $first, $last );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: validate the form and return the checkout token.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_validate_email(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_VALIDATE );

		$scope  = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';
		$pid    = isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : '';
		$domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$first  = isset( $_POST['firstname'] ) ? sanitize_text_field( wp_unslash( $_POST['firstname'] ) ) : '';
		$last   = isset( $_POST['lastname'] ) ? sanitize_text_field( wp_unslash( $_POST['lastname'] ) ) : '';
		$country = isset( $_POST['country'] ) ? sanitize_text_field( wp_unslash( $_POST['country'] ) ) : '';

		$result = self::validate_email( $scope, $pid, $domain, $email, $first, $last, $country );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Register the open route that validates a token.
	 *
	 * Hook: rest_api_init.
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			WcForceAuthOtp::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_validate_token' ),
				// Open route: the single-use token is the authentication. The
				// origin is checked before the token is consumed.
				'permission_callback' => '__return_true',
				// Every field is required and validated: the webhook body has to
				// describe the purchase and the delivered SMTP account completely,
				// so a partial body is rejected before the token is consumed.
				'args'                => array(
					'token'         => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_string( $param ) && (bool) preg_match( '/^[A-Za-z0-9_-]{32,}$/', $param );
						},
					),
					'domain'        => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return '' !== self::sanitize_domain( $param );
						},
					),
					'email'         => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_string( $param ) && is_email( $param );
						},
					),
					'product_id'    => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_scalar( $param ) && (bool) preg_match( '/^\d+$/', (string) $param );
						},
					),
					'smtp_host'     => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return '' !== WcForceAuthBlockSmtp::sanitize( 'smtp_host', $param );
						},
					),
					'smtp_user'     => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return '' !== WcForceAuthBlockSmtp::sanitize( 'smtp_user', $param );
						},
					),
					'smtp_password' => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return '' !== WcForceAuthBlockSmtp::sanitize( 'smtp_password', $param );
						},
					),
					'smtp_port'     => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_scalar( $param ) && (bool) preg_match( '/^\d+$/', (string) $param )
								&& (int) $param >= 1 && (int) $param <= 65535;
						},
					),
				),
			)
		);
	}

	/**
	 * Whether a request origin is a Link Nacional host.
	 *
	 * A missing Origin header is accepted: WHMCS calls this route server to
	 * server, and browsers always send the header when cross-site.
	 *
	 * @param string $origin Origin header value.
	 * @return bool
	 */
	private static function origin_allowed( string $origin ): bool {
		if ( '' === trim( $origin ) ) {
			return true;
		}

		$parts = parse_url( $origin );
		$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';

		return in_array( $host, self::ALLOWED_ORIGINS, true );
	}

	/**
	 * REST callback: validate and consume a purchase token.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public function rest_validate_token( $request ) {
		$origin = (string) $request->get_header( 'origin' );

		if ( ! self::origin_allowed( $origin ) ) {
			return new \WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Origin not allowed.', 'woo-force-authentification-before-checkout' ),
				),
				403
			);
		}

		$token = (string) $request->get_param( 'token' );

		if ( ! preg_match( '/^[A-Za-z0-9_-]{32,}$/', $token ) ) {
			return new \WP_REST_Response(
				array(
					'success' => false,
					'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
				),
				403
			);
		}

		$hash = self::hash_token( $token );

		foreach ( self::SCOPES as $scope ) {
			$option = self::token_option( $scope );
			$stored = get_option( $option );

			if ( ! is_array( $stored ) || empty( $stored['token_hash'] ) ) {
				continue;
			}

			if ( ! hash_equals( (string) $stored['token_hash'], $hash ) ) {
				continue;
			}

			if ( (int) ( $stored['expires_at'] ?? 0 ) < time() ) {
				delete_option( $option );

				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			$domain  = $request->get_param( 'domain' );
			$email   = $request->get_param( 'email' );
			$product = $request->get_param( 'product_id' );

			if ( ! self::domain_matches( self::sanitize_domain( $domain ), $stored ) ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			if ( strtolower( sanitize_email( (string) $email ) ) !== (string) $stored['email'] ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			$product = sanitize_text_field( (string) $product );
			$matches_product = $product === (string) ( $stored['product_id'] ?? '' )
				|| ( isset( $stored['pid'] ) && $product === (string) $stored['pid'] );

			if ( ! $matches_product ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			// The token that matched tells which surface owns the purchase:
			// the plugin screen or the block editor. Credentials delivered here
			// are written to that surface's own options, never to the other.
			$saved = self::save_smtp_credentials( $scope, $request );

			// Single use: a successful validation consumes the token.
			delete_option( $option );

			$response = array(
				'success'    => true,
				'scope'      => $scope,
				'domain'     => (string) $stored['domain'],
				'email'      => (string) $stored['email'],
				'product_id' => (string) $stored['product_id'],
				'smtpSaved'  => $saved,
			);

			return new \WP_REST_Response( $response, 200 );
		}

		return new \WP_REST_Response(
			array(
				'success' => false,
				'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
			),
			403
		);
	}

	/**
	 * Start (or restart) the post-checkout watch for a surface context.
	 *
	 * @param string $scope   store|block.
	 * @param mixed  $context store on the plugin screen, post id in the editor.
	 * @return array<string,mixed>
	 */
	public static function start_watch( $scope, $context ): array {
		$scope   = self::normalize_scope( $scope );
		$context = sanitize_text_field( (string) $context );

		update_option(
			self::watch_option( $scope ),
			array(
				'context'    => $context,
				'done'       => false,
				'expires_at' => time() + self::WATCH_TTL_SECONDS,
			),
			false
		);

		return array(
			'active'  => true,
			'done'    => false,
			'values'  => array(),
		);
	}

	/**
	 * Current state of the watch for this surface context.
	 *
	 * Only the page/post that started it sees it as active; any other page gets
	 * an inactive answer without clearing the stored flag. Once the webhook has
	 * delivered the credentials the flag reports done and is dropped.
	 *
	 * @param string $scope   store|block.
	 * @param mixed  $context store on the plugin screen, post id in the editor.
	 * @return array<string,mixed>
	 */
	public static function watch_state( $scope, $context ): array {
		$scope   = self::normalize_scope( $scope );
		$context = sanitize_text_field( (string) $context );
		$option  = self::watch_option( $scope );
		$flag    = get_option( $option );

		if ( ! is_array( $flag ) ) {
			return array( 'active' => false, 'done' => false, 'values' => array() );
		}

		if ( (int) ( $flag['expires_at'] ?? 0 ) < time() ) {
			delete_option( $option );

			return array( 'active' => false, 'done' => false, 'values' => array() );
		}

		if ( (string) ( $flag['context'] ?? '' ) !== $context ) {
			return array( 'active' => false, 'done' => false, 'values' => array() );
		}

		if ( empty( $flag['done'] ) ) {
			return array( 'active' => true, 'done' => false, 'values' => array() );
		}

		delete_option( $option );

		$config = WcForceAuthSmtpMailer::config( $scope );

		return array(
			'active'      => false,
			'done'        => true,
			'values'      => array(
				'delivery' => $config['delivery'],
				'host'     => $config['host'],
				'user'     => $config['user'],
				'port'     => (string) $config['port'],
			),
			'hasPassword'    => '' !== $config['password'],
			'passwordLength' => strlen( (string) $config['password'] ),
		);
	}

	/**
	 * AJAX handler: start or poll the post-checkout watch.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_watch(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_WATCH );

		$scope   = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';
		$context = isset( $_POST['context'] ) ? sanitize_text_field( wp_unslash( $_POST['context'] ) ) : '';
		$start   = ! empty( $_POST['start'] );

		$state = $start
			? self::start_watch( $scope, $context )
			: self::watch_state( $scope, $context );

		wp_send_json_success( $state );
	}

	/**
	 * Store the SMTP credentials delivered with a validated token.
	 *
	 * The password is accepted, saved and never returned. All four credentials
	 * are required: a partial delivery is rejected before the token is touched.
	 *
	 * @param string           $scope   store|block.
	 * @param \WP_REST_Request $request Request.
	 * @return bool Whether credentials were saved.
	 */
	private static function save_smtp_credentials( string $scope, $request ): bool {
		$fields = array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port' );
		$values = array();

		foreach ( $fields as $field ) {
			$value = $request->get_param( $field );

			if ( null === $value ) {
				return false;
			}

			$sanitized = WcForceAuthBlockSmtp::sanitize( $field, (string) $value );

			if ( '' === $sanitized ) {
				return false;
			}

			$values[ $field ] = $sanitized;
		}

		$prefix = ( 'block' === $scope )
			? WcForceAuthBlockSmtp::OPTION_PREFIX
			: WcForceAuthOtp::OPTION_PREFIX;

		foreach ( $values as $field => $value ) {
			update_option( $prefix . $field, $value, false );
		}

		update_option( $prefix . 'mail_delivery', 'smtp', false );

		// Let an active watch on that surface know the credentials arrived.
		$watch = get_option( self::watch_option( $scope ) );

		if ( is_array( $watch ) && (int) ( $watch['expires_at'] ?? 0 ) >= time() ) {
			$watch['done'] = true;
			update_option( self::watch_option( $scope ), $watch, false );
		}

		return true;
	}

	/**
	 * Data the surface scripts need to run the purchase flow.
	 *
	 * @param string $scope store|block.
	 * @return array<string,mixed>
	 */
	public static function script_data( $scope ): array {
		$scope = self::normalize_scope( $scope );

		$user = wp_get_current_user();

		$first_name = '';
		$last_name  = '';
		$country    = '';

		if ( $user && $user->exists() ) {
			$first_name = (string) get_user_meta( (int) $user->ID, 'first_name', true );
			$last_name  = (string) get_user_meta( (int) $user->ID, 'last_name', true );
			$country    = strtoupper( (string) get_user_meta( (int) $user->ID, 'billing_country', true ) );
		}

		if ( '' === $country && function_exists( 'wc_get_base_location' ) ) {
			$base    = (array) wc_get_base_location();
			$country = strtoupper( (string) ( $base['country'] ?? '' ) );
		}

		return array(
			'scope'        => $scope,
			'checkAction'  => self::AJAX_CHECK,
			'checkNonce'   => wp_create_nonce( self::AJAX_CHECK ),
			'validateAction' => self::AJAX_VALIDATE,
			'validateNonce'  => wp_create_nonce( self::AJAX_VALIDATE ),
			'watchAction'  => self::AJAX_WATCH,
			'watchNonce'   => wp_create_nonce( self::AJAX_WATCH ),
			'watchInterval' => self::WATCH_INTERVAL_MS,
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			// The admin is already on the site and logged in: offer both values
			// so the customer only confirms them.
			'siteDomain'   => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'userEmail'    => (string) ( $user && $user->exists() ? $user->user_email : '' ),
			'firstName'    => $first_name,
			'lastName'     => $last_name,
			'country'      => $country,
			'countries'    => self::countries(),
			'i18n'         => array(
				'title'        => __( 'Authenticated SMTP plan', 'woo-force-authentification-before-checkout' ),
				'stepIdentity' => __( 'Inform your name and e-mail', 'woo-force-authentification-before-checkout' ),
				'identityHint' => __( 'We use these details on the purchase.', 'woo-force-authentification-before-checkout' ),
				'labelFirstName' => __( 'First name', 'woo-force-authentification-before-checkout' ),
				'labelLastName'  => __( 'Last name', 'woo-force-authentification-before-checkout' ),
				'labelEmail'     => __( 'E-mail', 'woo-force-authentification-before-checkout' ),
				'firstNamePlaceholder' => 'Ana',
				'lastNamePlaceholder'  => 'Silva',
				'emailPlaceholder' => 'you@site.com.br',
				'useLogin'     => __( 'Use my WordPress data', 'woo-force-authentification-before-checkout' ),
				'stepConfirm'  => __( 'Inform your e-mail', 'woo-force-authentification-before-checkout' ),
				'confirmQuestion' => __( 'Is this e-mail really valid?', 'woo-force-authentification-before-checkout' ),
				'confirmHint'  => __( 'If it is not, go back and enter another e-mail.', 'woo-force-authentification-before-checkout' ),
				'confirmYes'   => __( 'Yes, it is valid', 'woo-force-authentification-before-checkout' ),
				'confirmNo'    => __( 'No, change the e-mail', 'woo-force-authentification-before-checkout' ),
				'stepDomain'   => __( 'Inform the domain you will authenticate', 'woo-force-authentification-before-checkout' ),
				'domainHint'   => __( 'Only the root host, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'domainPlaceholder' => 'www.site.com.br',
				'useSite'      => __( 'Use this site', 'woo-force-authentification-before-checkout' ),
				'stepCountry'  => __( 'Inform your country', 'woo-force-authentification-before-checkout' ),
				'labelCountry' => __( 'Country', 'woo-force-authentification-before-checkout' ),
				'continue'     => __( 'Continue', 'woo-force-authentification-before-checkout' ),
				'back'         => __( 'Back', 'woo-force-authentification-before-checkout' ),
				'cancel'       => __( 'Cancel', 'woo-force-authentification-before-checkout' ),
				'verifying'    => __( 'Verifying…', 'woo-force-authentification-before-checkout' ),
				'linkReady'    => __( 'All set. Use the button below to finish the purchase.', 'woo-force-authentification-before-checkout' ),
				'finish'       => __( 'Finish purchase', 'woo-force-authentification-before-checkout' ),
				'errorDomain'  => __( 'Enter a valid domain, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'errorEmail'   => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
				'errorName'    => __( 'Enter your first and last name.', 'woo-force-authentification-before-checkout' ),
				'errorCountry' => __( 'Select a valid country.', 'woo-force-authentification-before-checkout' ),
				'error'        => __( 'Could not complete the request. Please try again.', 'woo-force-authentification-before-checkout' ),
			),
		);
	}
}
