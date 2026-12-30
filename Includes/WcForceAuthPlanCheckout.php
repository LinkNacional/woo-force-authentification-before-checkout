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
	 * AJAX action that clears the chosen plan of a surface.
	 */
	public const AJAX_CANCEL = 'wc_force_auth_plan_cancel';

	/**
	 * AJAX action that stores the last checkout form, so the customer can go
	 * back to the purchase after a refresh.
	 */
	public const AJAX_RESUME = 'wc_force_auth_plan_resume';

	/**
	 * Seconds the post-checkout watch stays active after the link is clicked.
	 */
	public const WATCH_TTL_SECONDS = 300;

	/**
	 * Poll interval, in milliseconds, while the watch is active.
	 */
	public const WATCH_INTERVAL_MS = 5000;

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
	public const CHECKOUT_ACTION = 'https://cliente.linknacional.com.br/modules/addons/wpcheckoutsmtp/public/api/checkout/entry';

	/**
	 * Link Nacional account: the plan detail link after the purchase.
	 */
	public const DETAILS_URL = 'https://cliente.linknacional.com.br/';

	/**
	 * AJAX action that validates the e-mail before the confirmation step.
	 */
	public const AJAX_CHECK = 'wc_force_auth_plan_check_email';

	/**
	 * Minutes the token payload stays valid (contract with the WHMCS module).
	 *
	 * The payload keeps this window; the local record lives CLAIM_TTL_DAYS so
	 * a payment confirmed after the checkout link can still deliver.
	 */
	public const TOKEN_TTL_MINUTES = 30;

	/**
	 * Days the stored local record stays claimable.
	 *
	 * The payload keeps its contract window; the local record lives longer so
	 * a PIX, boleto or manual confirmation can still deliver the credentials
	 * after the checkout link was opened.
	 */
	public const CLAIM_TTL_DAYS = 7;

	/**
	 * Seconds a delivered token is remembered, so a retry is idempotent.
	 */
	public const DELIVERED_TTL_SECONDS = 86400;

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
		'110095' => 195,
		'120093' => 193,
	);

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
	 * Option that remembers a token that was already delivered.
	 *
	 * A retry after a 200 finds this record and gets a conflict instead of the
	 * misleading "invalid or expired" answer.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function delivered_option( string $scope ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_delivered_' . $scope;
	}

	/**
	 * Whether this token hash was already delivered on a surface.
	 *
	 * @param string $scope Scope.
	 * @param string $hash  Token hash.
	 * @return bool
	 */
	private static function was_delivered( string $scope, string $hash ): bool {
		$record = self::delivered_records( $scope );

		return isset( $record[ $hash ] ) && (int) $record[ $hash ] >= time();
	}

	/**
	 * Remember a delivered token hash for DELIVERED_TTL_SECONDS.
	 *
	 * @param string $scope Scope.
	 * @param string $hash  Token hash.
	 */
	private static function remember_delivered( string $scope, string $hash ): void {
		$record = self::delivered_records( $scope );

		$record[ $hash ] = time() + self::DELIVERED_TTL_SECONDS;
		$record          = array_slice( $record, -20, null, true );

		update_option( self::delivered_option( $scope ), $record, false );
	}

	/**
	 * Live delivered-token records of a surface, hash => expiry.
	 *
	 * Expired entries are pruned on read so the option never grows unbounded.
	 *
	 * @param string $scope Scope.
	 * @return array<string,int>
	 */
	private static function delivered_records( string $scope ): array {
		$stored = get_option( self::delivered_option( $scope ) );
		$now    = time();
		$live   = array();

		if ( is_array( $stored ) ) {
			foreach ( $stored as $hash => $expires_at ) {
				if ( ! is_string( $hash ) || (int) $expires_at < $now ) {
					continue;
				}

				$live[ $hash ] = (int) $expires_at;
			}
		}

		return $live;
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
	 * Option that holds the plan chosen on a surface.
	 *
	 * Kept per surface, like the token: the plugin screen and the block editor
	 * never read each other's choice.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function chosen_option( string $scope ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_chosen_' . $scope;
	}

	/**
	 * The plan chosen on a surface, empty array when none.
	 *
	 * @param string $scope Scope.
	 * @return array<string,mixed>
	 */
	public static function chosen( string $scope ): array {
		$stored = get_option( self::chosen_option( $scope ) );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Clear the chosen plan of a surface.
	 *
	 * @param string $scope Scope.
	 * @return array<string,mixed>
	 */
	public static function cancel( string $scope ): array {
		delete_option( self::chosen_option( $scope ) );

		return array( 'success' => true );
	}

	/**
	 * Option that holds the last checkout form of a surface.
	 *
	 * Written when the customer clicks "Finish purchase": the blue card then
	 * offers the way back to the checkout even after a refresh.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function resume_option( string $scope ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_resume_' . $scope;
	}

	/**
	 * Store the last checkout form of a surface.
	 *
	 * @param string               $scope Scope.
	 * @param array<string,string> $data  Form fields.
	 * @return array<string,string> The stored record.
	 */
	public static function remember( string $scope, array $data ): array {
		$scope = self::normalize_scope( $scope );

		$record = array(
			'product_id' => preg_replace( '/[^0-9]/', '', (string) ( $data['product_id'] ?? '' ) ),
			'plan_name'  => sanitize_text_field( (string) ( $data['plan_name'] ?? '' ) ),
			'firstname'  => self::sanitize_name( $data['firstname'] ?? '' ),
			'lastname'   => self::sanitize_name( $data['lastname'] ?? '' ),
			'email'      => self::sanitize_plan_email( $data['email'] ?? '' ),
			'domain'     => self::sanitize_domain( $data['domain'] ?? '' ),
			'country'    => self::sanitize_country( $data['country'] ?? '' ),
			'resolved'   => self::sanitize_resolved( $data['resolved'] ?? array() ),
		);

		// A partial form never replaces the last complete one: the shortcut back
		// to the checkout must not carry missing data. The stored record is
		// handed back instead, so the caller keeps a coherent state.
		if ( ! self::plan_form_complete( $record ) ) {
			return self::resumed( $scope );
		}

		update_option( self::resume_option( $scope ), $record, false );

		return $record;
	}

	/**
	 * Steps of the purchase flow, in the order they are shown.
	 *
	 * @return array<int,string>
	 */
	private static function step_keys(): array {
		return array( 'identity', 'confirm', 'domain', 'domainConfirm', 'country', 'link' );
	}

	/**
	 * Steps already resolved by the customer, in flow order.
	 *
	 * The breadcrumb uses it to let a finished step be revisited in any
	 * direction after the dialog opens again; anything that is not a step key
	 * is dropped, so the stored option can never carry a free value.
	 *
	 * @param mixed $raw List or comma separated keys.
	 * @return array<int,string>
	 */
	private static function sanitize_resolved( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();

		foreach ( self::step_keys() as $step ) {
			if ( in_array( $step, $raw, true ) ) {
				$out[] = $step;
			}
		}

		return $out;
	}

	/**
	 * Whether every field of a checkout form is filled and coherent.
	 *
	 * Same rule the dialog applies before enabling "Finish purchase": the plan
	 * exists, the names are names, the e-mail is an e-mail, the domain is a
	 * host and the country is a known code.
	 *
	 * @param array<string,string> $record Form record.
	 * @return bool
	 */
	private static function plan_form_complete( array $record ): bool {
		$pid = (string) ( $record['product_id'] ?? '' );

		if ( '' === $pid || null === self::find_plan( $pid ) || 0 === self::plan_pid( $pid ) ) {
			return false;
		}

		foreach ( array( 'firstname', 'lastname', 'email', 'domain', 'country' ) as $field ) {
			if ( '' === (string) ( $record[ $field ] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The last checkout form of a surface, empty array when none.
	 *
	 * @param string $scope Scope.
	 * @return array<string,string>
	 */
	public static function resumed( string $scope ): array {
		$stored = get_option( self::resume_option( $scope ) );

		return is_array( $stored ) ? $stored : array();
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
	 * Shared AES-256-GCM key used by the WHMCS module (prod and homolog).
	 *
	 * This is the source of truth: the token is only accepted by the module
	 * when it is encrypted with this key. A local key stored in the option is
	 * never used in its place.
	 */
	public const PLAN_KEY = 'f17b0f25995e0ea18db674831faf81bf156a49adbf86f0438da5f917931a93fb';

	/**
	 * Option that used to hold a key generated by this site.
	 *
	 * Kept only so the old stored value can be ignored and cleaned up; it never
	 * overrides PLAN_KEY.
	 */
	public const KEY_OPTION = 'wc_force_auth_plan_key';

	/**
	 * Shared AES-256-GCM key, 32 raw bytes.
	 *
	 * The `wc_force_auth_plan_key` filter and the WC_FORCE_AUTH_PLAN_KEY
	 * constant exist only for explicit developer overrides; everything else
	 * falls back to PLAN_KEY, the key the WHMCS module expects. The stored
	 * option is ignored.
	 *
	 * @return string Raw key or empty string when encryption is unavailable.
	 */
	public static function token_key(): string {
		$hex = (string) apply_filters( 'wc_force_auth_plan_key', '' );

		if ( '' === $hex && defined( 'WC_FORCE_AUTH_PLAN_KEY' ) ) {
			$hex = (string) WC_FORCE_AUTH_PLAN_KEY;
		}

		$hex = trim( $hex );

		if ( '' === $hex ) {
			$hex = self::PLAN_KEY;
		}

		if ( ! preg_match( '/^[a-fA-F0-9]{64}$/', $hex ) ) {
			return '';
		}

		return (string) hex2bin( $hex );
	}

	/**
	 * Cache-Control header value for the token page and responses.
	 *
	 * The page holds the encrypted token and the entry form: it must never be
	 * cached by a proxy or by the browser.
	 *
	 * @return string
	 */
	public static function cache_control_header(): string {
		return 'no-store, no-cache, must-revalidate, max-age=0';
	}

	/**
	 * Send the no-store header when nothing was sent yet.
	 */
	public static function send_no_store_header(): void {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: ' . self::cache_control_header() );
			header( 'Pragma: no-cache' );
		}
	}

	/**
	 * Whether a plan pid is one the WHMCS module accepts.
	 *
	 * @param int $pid Plan id.
	 * @return bool
	 */
	private static function pid_allowed( int $pid ): bool {
		return in_array( $pid, array_values( self::PLAN_PIDS ), true );
	}

	/**
	 * Encrypt a token payload into base64url(iv || ciphertext || tag).
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return string Token or empty string when the key is missing.
	 */
	public static function encrypt_token( array $payload ): string {
		if ( ! self::pid_allowed( (int) ( $payload['pid'] ?? 0 ) ) ) {
			return '';
		}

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

		$parts = wp_parse_url( $value );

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
	 * Validate names and e-mail shape before the confirmation step.
	 *
	 * The e-mail is checked only for structure: the dialog already asks the
	 * customer to confirm the address, so it does not call any external API.
	 *
	 * @param string $scope      store|block.
	 * @param mixed  $email      Raw e-mail.
	 * @param mixed  $first_name Raw first name.
	 * @param mixed  $last_name  Raw last name.
	 * @return array<string,mixed>
	 */
	public static function check_email( $scope, $email, $first_name, $last_name ): array {
		$scope      = self::normalize_scope( $scope );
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
		$scope      = self::normalize_scope( $scope );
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
				'message' => __( 'Enter a valid domain, for example www.example.com.', 'woo-force-authentification-before-checkout' ),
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

		// A plan purchase only happens through Cloud SMTP: the surface is already
		// marked as authenticated SMTP with the Cloud origin, so a refresh after
		// "Finish purchase" keeps the blocks open instead of falling back to the
		// native mailer.
		$prefix = ( 'block' === $scope )
			? WcForceAuthBlockSmtp::OPTION_PREFIX
			: WcForceAuthOtp::OPTION_PREFIX;

		update_option( $prefix . 'mail_delivery', 'smtp', false );
		update_option( $prefix . 'smtp_source', 'cloud', false );

		update_option(
			self::chosen_option( $scope ),
			array(
				'product_id' => $pid,
				'pid'        => $pid_int,
				'name'       => (string) ( $plan['name'] ?? '' ),
				'firstname'  => $first_name,
				'lastname'   => $last_name,
				'email'      => $email,
				'domain'     => $domain,
				'country'    => $country,
				'chosen_at'  => $now,
			),
			false
		);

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
				'expires_at'  => $now + ( self::CLAIM_TTL_DAYS * DAY_IN_SECONDS ),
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

		self::send_no_store_header();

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

		$parts = wp_parse_url( $origin );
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
					'code'    => 'origin_not_allowed',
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
					'code'    => 'invalid_token',
					'message' => __( 'Invalid token.', 'woo-force-authentification-before-checkout' ),
				),
				403
			);
		}

		$hash = self::hash_token( $token );

		// A delivered token is remembered briefly: a retry after a lost
		// response gets a conflict instead of "invalid or expired".
		foreach ( self::SCOPES as $scope ) {
			if ( self::was_delivered( $scope, $hash ) ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'code'    => 'already_delivered',
						'scope'   => $scope,
						'message' => __( 'This token was already delivered.', 'woo-force-authentification-before-checkout' ),
					),
					409
				);
			}
		}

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
						'code'    => 'token_expired',
						'message' => __( 'This token has expired.', 'woo-force-authentification-before-checkout' ),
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
						'code'    => 'invalid_token',
						'message' => __( 'Invalid token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			if ( strtolower( sanitize_email( (string) $email ) ) !== (string) $stored['email'] ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'code'    => 'invalid_token',
						'message' => __( 'Invalid token.', 'woo-force-authentification-before-checkout' ),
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
						'code'    => 'invalid_token',
						'message' => __( 'Invalid token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			// The token that matched tells which surface owns the purchase:
			// the plugin screen or the block editor. Credentials delivered here
			// are written to that surface's own options, never to the other.
			$saved = self::save_smtp_credentials( $scope, $request );

			// Only consume the token when the credentials really landed: a
			// failed save keeps the token claimable for the next delivery.
			if ( ! $saved ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'code'    => 'smtp_save_failed',
						'message' => __( 'Could not save the SMTP credentials.', 'woo-force-authentification-before-checkout' ),
					),
					500
				);
			}

			// Single use: a successful delivery consumes the token and leaves a
			// short record so an idempotent retry is reported as such.
			delete_option( $option );
			self::remember_delivered( $scope, $hash );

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
				'code'    => 'invalid_token',
				'message' => __( 'Invalid token.', 'woo-force-authentification-before-checkout' ),
			),
			403
		);
	}

	/**
	 * Whether the credentials of a scope come from a Cloud SMTP plan.
	 *
	 * Only the Cloud SMTP origin waits for the webhook to deliver the
	 * credentials: with an external SMTP the store types them itself.
	 *
	 * @param string $scope Scope.
	 * @return bool
	 */
	public static function is_cloud_source( string $scope ): bool {
		$scope = self::normalize_scope( $scope );

		$prefix = ( 'block' === $scope )
			? WcForceAuthBlockSmtp::OPTION_PREFIX
			: WcForceAuthOtp::OPTION_PREFIX;

		if ( 'cloud' === (string) get_option( $prefix . 'smtp_source', 'external' ) ) {
			return true;
		}

		// A purchase attempt only happens through the Cloud SMTP plans: the
		// dialog may not have been saved yet when the credentials start arriving.
		return '' !== (string) ( self::chosen( $scope )['product_id'] ?? '' );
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

		if ( ! self::is_cloud_source( $scope ) ) {
			return array( 'active' => false, 'done' => false, 'values' => array() );
		}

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

		if ( ! self::is_cloud_source( $scope ) ) {
			delete_option( $option );

			return array( 'active' => false, 'done' => false, 'values' => array() );
		}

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
	 * AJAX handler: clear the chosen plan of a surface.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_cancel(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_CANCEL );

		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';

		wp_send_json_success( self::cancel( $scope ) );
	}

	/**
	 * AJAX handler: store the last checkout form of a surface.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_resume(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_RESUME );

		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';

		$record = self::remember(
			$scope,
			array(
				'product_id' => isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : '',
				'plan_name'  => isset( $_POST['plan_name'] ) ? sanitize_text_field( wp_unslash( $_POST['plan_name'] ) ) : '',
				'firstname'  => isset( $_POST['firstname'] ) ? sanitize_text_field( wp_unslash( $_POST['firstname'] ) ) : '',
				'lastname'   => isset( $_POST['lastname'] ) ? sanitize_text_field( wp_unslash( $_POST['lastname'] ) ) : '',
				'email'      => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
				'domain'     => isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '',
				'country'    => isset( $_POST['country'] ) ? sanitize_text_field( wp_unslash( $_POST['country'] ) ) : '',
				'resolved'   => isset( $_POST['resolved'] ) ? sanitize_text_field( wp_unslash( $_POST['resolved'] ) ) : '',
			)
		);

		wp_send_json_success( array( 'resumed' => $record ) );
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
		update_option( $prefix . 'smtp_source', 'cloud', false );

		// Let an active watch on that surface know the credentials arrived.
		$watch = get_option( self::watch_option( $scope ) );

		if ( self::is_cloud_source( $scope ) && is_array( $watch ) && (int) ( $watch['expires_at'] ?? 0 ) >= time() ) {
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
			// Where the authenticated SMTP comes from: only the Cloud SMTP
			// origin waits for the webhook to deliver the credentials.
			'source'       => self::is_cloud_source( $scope ) ? 'cloud' : 'external',
			'checkAction'  => self::AJAX_CHECK,
			'checkNonce'   => wp_create_nonce( self::AJAX_CHECK ),
			'validateAction' => self::AJAX_VALIDATE,
			'validateNonce'  => wp_create_nonce( self::AJAX_VALIDATE ),
			'watchAction'  => self::AJAX_WATCH,
			'watchNonce'   => wp_create_nonce( self::AJAX_WATCH ),
			'watchInterval' => self::WATCH_INTERVAL_MS,
			'cancelAction' => self::AJAX_CANCEL,
			'cancelNonce'  => wp_create_nonce( self::AJAX_CANCEL ),
			'chosen'       => self::chosen( $scope ),
			'resumeAction' => self::AJAX_RESUME,
			'resumeNonce'  => wp_create_nonce( self::AJAX_RESUME ),
			'resumed'      => self::resumed( $scope ),
			'detailsUrl'   => self::DETAILS_URL,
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
				'firstNamePlaceholder' => __( 'John', 'woo-force-authentification-before-checkout' ),
				'lastNamePlaceholder'  => __( 'Doe', 'woo-force-authentification-before-checkout' ),
				'emailPlaceholder' => __( 'john@example.com', 'woo-force-authentification-before-checkout' ),
				'clearFields'  => __( 'Clear fields', 'woo-force-authentification-before-checkout' ),
				'stepConfirm'  => __( 'Inform your e-mail', 'woo-force-authentification-before-checkout' ),
				'confirmQuestion' => __( 'Is this e-mail really valid?', 'woo-force-authentification-before-checkout' ),
				'confirmHint'  => __( 'If it is not, go back and enter another e-mail.', 'woo-force-authentification-before-checkout' ),
				'confirmYes'   => __( 'Yes, it is valid', 'woo-force-authentification-before-checkout' ),
				'confirmNo'    => __( 'No, change the e-mail', 'woo-force-authentification-before-checkout' ),
				'stepConfirmDomain' => __( 'Confirm the domain', 'woo-force-authentification-before-checkout' ),
				'confirmDomainQuestion' => __( 'Is this domain really correct?', 'woo-force-authentification-before-checkout' ),
				'confirmDomainHint' => __( 'It is used to authenticate the e-mail delivery.', 'woo-force-authentification-before-checkout' ),
				'confirmDomainYes' => __( 'Yes, it is correct', 'woo-force-authentification-before-checkout' ),
				'confirmDomainNo'  => __( 'No, change the domain', 'woo-force-authentification-before-checkout' ),
				'editDomain'       => __( 'Edit', 'woo-force-authentification-before-checkout' ),
				'confirmEditDomainQuestion' => __( 'The domain authenticates the e-mail delivery. Do you really want to change it?', 'woo-force-authentification-before-checkout' ),
				'confirmEditDomainYes' => __( 'Yes, edit the domain', 'woo-force-authentification-before-checkout' ),
				'confirmEditDomainNo'  => __( 'No, keep it', 'woo-force-authentification-before-checkout' ),
				'confirmEditDomainSave' => __( 'Confirm', 'woo-force-authentification-before-checkout' ),
				'stepDomain'   => __( 'Inform the domain you will authenticate', 'woo-force-authentification-before-checkout' ),
				'domainHint'   => __( 'Only the root host, for example www.example.com.', 'woo-force-authentification-before-checkout' ),
				'domainPlaceholder' => __( 'www.example.com', 'woo-force-authentification-before-checkout' ),
				'stepCountry'  => __( 'Inform your country', 'woo-force-authentification-before-checkout' ),
				'countryHint'  => __( 'We use the country on the purchase.', 'woo-force-authentification-before-checkout' ),
				'labelCountry' => __( 'Country', 'woo-force-authentification-before-checkout' ),
				'labelStepIdentity' => __( 'Personal data', 'woo-force-authentification-before-checkout' ),
				'labelStepConfirm'  => __( 'Confirm e-mail', 'woo-force-authentification-before-checkout' ),
				'labelStepDomain'   => __( 'Domain', 'woo-force-authentification-before-checkout' ),
				'labelStepConfirmDomain' => __( 'Confirm domain', 'woo-force-authentification-before-checkout' ),
				'labelStepCountry'  => __( 'Country', 'woo-force-authentification-before-checkout' ),
				'labelStepLink'     => __( 'Finish', 'woo-force-authentification-before-checkout' ),
				'labelPlan'    => __( 'Plan', 'woo-force-authentification-before-checkout' ),
				'labelDomain'  => __( 'Domain', 'woo-force-authentification-before-checkout' ),
				'continue'     => __( 'Continue', 'woo-force-authentification-before-checkout' ),
				'back'         => __( 'Back', 'woo-force-authentification-before-checkout' ),
				'cancel'       => __( 'Cancel', 'woo-force-authentification-before-checkout' ),
				'verifying'    => __( 'Verifying…', 'woo-force-authentification-before-checkout' ),
				'linkReady'    => __( 'All set. Use the button below to finish the purchase.', 'woo-force-authentification-before-checkout' ),
				'finish'       => __( 'Finish purchase', 'woo-force-authentification-before-checkout' ),
				'confirmFinish' => __( 'You will be redirected securely to the Link Nacional environment to finish the purchase. Continue?', 'woo-force-authentification-before-checkout' ),
				'choosePlan'   => WcForceAuthSmtpCopy::choose_plan(),
				'activePlan'   => __( 'Active plan', 'woo-force-authentification-before-checkout' ),
				'chosenPlan'   => __( 'Chosen plan', 'woo-force-authentification-before-checkout' ),
				'cancelPlan'   => __( 'Cancel plan', 'woo-force-authentification-before-checkout' ),
				'viewDetails'  => WcForceAuthSmtpCopy::view_details(),
				'switchPlans'  => WcForceAuthSmtpCopy::switch_plans(),
				'switchPlansHide' => WcForceAuthSmtpCopy::hide_plans(),
				'finishOrder'  => WcForceAuthSmtpCopy::finish_order(),
				'errorDomain'  => __( 'Enter a valid domain, for example www.example.com.', 'woo-force-authentification-before-checkout' ),
				'errorEmail'   => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
				'errorName'    => __( 'Enter your first and last name.', 'woo-force-authentification-before-checkout' ),
				'errorCountry' => __( 'Select a valid country.', 'woo-force-authentification-before-checkout' ),
				'error'        => __( 'Could not complete the request. Please try again.', 'woo-force-authentification-before-checkout' ),
				'errorRedirect' => __( 'We could not reach the secure Link Nacional environment. Check that this site has a valid HTTPS certificate and try again.', 'woo-force-authentification-before-checkout' ),
			),
		);
	}
}
