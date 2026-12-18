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
	 * Default checkout host.
	 */
	public const CHECKOUT_BASE = 'https://cliente.linknacional.com.br/cart.php';

	/**
	 * Minutes a generated token stays valid.
	 */
	public const TOKEN_TTL_MINUTES = 15;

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

		if ( '' === $value || strlen( $value ) > 100 ) {
			return '';
		}

		if ( ! preg_match( '/^[\p{L}\p{M}][\p{L}\p{M}\' . -]*$/u', $value ) ) {
			return '';
		}

		return $value;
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
	 * Validate a customer e-mail through the Link Nacional API and issue the
	 * signed checkout link.
	 *
	 * The API check replaces the old confirmation code: syntax, MX records and
	 * reachability are validated before the token is issued. A new validation
	 * on the same surface retires the token issued by a previous one.
	 *
	 * @param string $scope  store|block.
	 * @param mixed  $pid    Product id.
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
		$email      = sanitize_email( (string) $email );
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

		if ( ! is_email( $email ) ) {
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

		$check = self::email_check_api( $email );

		if ( 'valid' !== $check ) {
			return array(
				'success' => false,
				'message' => ( 'invalid' === $check )
					? __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' )
					: __( 'Could not validate the e-mail. Please try again.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$token = bin2hex( random_bytes( 16 ) );

		update_option(
			self::token_option( $scope ),
			array(
				'token_hash'  => self::hash_token( $token ),
				'scope'       => $scope,
				'domain'      => $domain,
				'domain_hash' => self::hash_token( $domain ),
				'email'       => strtolower( $email ),
				'first_name'  => $first_name,
				'last_name'   => $last_name,
				'country'     => $country,
				'product_id'  => $pid,
				'created_at'  => time(),
				'expires_at'  => time() + ( self::TOKEN_TTL_MINUTES * 60 ),
			),
			false
		);

		return array(
			'success' => true,
			'domain'     => $domain,
			'email'      => $email,
			'firstname'  => $first_name,
			'lastname'   => $last_name,
			'country'    => $country,
			'token'      => $token,
			'url'        => self::checkout_url( $pid, $domain, $email, $token, $first_name, $last_name, $country ),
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
	 * Build the checkout link handed to the customer.
	 *
	 * @param string $pid    Product id.
	 * @param string $domain Normalized domain.
	 * @param string $email      Confirmed e-mail.
	 * @param string $token      Temporary token.
	 * @param string $first_name First name.
	 * @param string $last_name  Last name.
	 * @param string $country    ISO alpha-2 country, uppercase.
	 * @return string
	 */
	public static function checkout_url( string $pid, string $domain, string $email, string $token, string $first_name = '', string $last_name = '', string $country = '' ): string {
		$base = (string) apply_filters( 'wc_force_auth_plan_checkout_base', self::CHECKOUT_BASE );

		return $base . '?' . http_build_query(
			array(
				'a'          => 'checkout',
				'product-id' => $pid,
				'domain'     => $domain,
				'email'      => strtolower( $email ),
				'firstname'  => $first_name,
				'lastname'   => $last_name,
				'country'    => strtoupper( $country ),
				'token'      => $token,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * AJAX handler: validate the e-mail and return the checkout link.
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
							return is_string( $param ) && (bool) preg_match( '/^[a-f0-9]{32,}$/', $param );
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

		if ( ! preg_match( '/^[a-f0-9]{32,}$/', $token ) ) {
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

			if ( sanitize_text_field( (string) $product ) !== (string) $stored['product_id'] ) {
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
				'stepDomain'   => __( 'Inform the domain you will authenticate', 'woo-force-authentification-before-checkout' ),
				'domainHint'   => __( 'Only the root host, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'domainPlaceholder' => 'www.site.com.br',
				'stepEmail'    => __( 'Inform your e-mail', 'woo-force-authentification-before-checkout' ),
				'emailHint'    => __( 'We validate this e-mail address before opening the checkout.', 'woo-force-authentification-before-checkout' ),
				'emailPlaceholder' => 'you@site.com.br',
				'useSite'      => __( 'Use this site', 'woo-force-authentification-before-checkout' ),
				'useEmail'     => __( 'Use my e-mail', 'woo-force-authentification-before-checkout' ),
				'stepDetails'  => __( 'Inform your name and country', 'woo-force-authentification-before-checkout' ),
				'labelFirstName' => __( 'First name', 'woo-force-authentification-before-checkout' ),
				'labelLastName'  => __( 'Last name', 'woo-force-authentification-before-checkout' ),
				'labelCountry'   => __( 'Country', 'woo-force-authentification-before-checkout' ),
				'firstNamePlaceholder' => 'Ana',
				'lastNamePlaceholder'  => 'Silva',
				'continue'     => __( 'Continue', 'woo-force-authentification-before-checkout' ),
				'back'         => __( 'Back', 'woo-force-authentification-before-checkout' ),
				'cancel'       => __( 'Cancel', 'woo-force-authentification-before-checkout' ),
				'verifying'    => __( 'Verifying…', 'woo-force-authentification-before-checkout' ),
				'openCheckout' => __( 'Open the checkout link', 'woo-force-authentification-before-checkout' ),
				'linkReady'    => __( 'E-mail valid. Use the link below to finish the purchase.', 'woo-force-authentification-before-checkout' ),
				'errorDomain'  => __( 'Enter a valid domain, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'errorEmail'   => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
				'errorName'    => __( 'Enter your first and last name.', 'woo-force-authentification-before-checkout' ),
				'errorCountry' => __( 'Select a valid country.', 'woo-force-authentification-before-checkout' ),
				'error'        => __( 'Could not complete the request. Please try again.', 'woo-force-authentification-before-checkout' ),
			),
		);
	}
}
