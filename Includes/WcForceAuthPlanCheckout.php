<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "Choose plan" purchase flow: domain, e-mail, OTP code, token and the
 * signed checkout link.
 *
 * The purchase starts on one of the plan cards shown on the plugin screen or
 * in the Gutenberg block editor. The customer confirms the domain they will
 * authenticate, proves ownership of the e-mail with a one-time code and gets
 * back a checkout link carrying a temporary token. Link Nacional's WHMCS
 * receives that token and calls the open REST route to validate it; a valid
 * validation consumes the token so it cannot be replayed.
 *
 * The plugin screen and the block editor are separate resources: each one has
 * its own scope, its own pending code and its own token option. The two never
 * read or overwrite each other.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthPlanCheckout {

	/**
	 * AJAX action that sends the purchase confirmation code.
	 */
	public const AJAX_SEND = 'wc_force_auth_plan_send_code';

	/**
	 * AJAX action that verifies the code and returns the checkout link.
	 */
	public const AJAX_VERIFY = 'wc_force_auth_plan_verify_code';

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
	 * Default seconds between two code requests for the same address.
	 */
	public const RESEND_INTERVAL = 30;

	/**
	 * Minutes a purchase code stays valid.
	 */
	public const CODE_TTL_MINUTES = 10;

	/**
	 * Minutes a generated token stays valid.
	 */
	public const TOKEN_TTL_MINUTES = 15;

	/**
	 * Maximum verification attempts per pending code.
	 */
	public const MAX_ATTEMPTS = 5;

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
	 * Option that holds the pending code of a scope/e-mail pair.
	 *
	 * @param string $scope Scope.
	 * @param string $email E-mail address.
	 * @return string
	 */
	public static function code_option( string $scope, string $email ): string {
		$scope = self::normalize_scope( $scope );

		return 'wc_force_auth_plan_code_' . $scope . '_' . md5( strtolower( $email ) );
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
	 * Hash used for stored codes and stored tokens.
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
	 * Generate a numeric code of the given length.
	 *
	 * @param int $length Digits.
	 * @return string
	 */
	private static function generate_code( int $length = 6 ): string {
		$code = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$code .= (string) random_int( 0, 9 );
		}

		return $code;
	}

	/**
	 * Send a purchase confirmation code and remember the pending choice.
	 *
	 * Any token the same surface had generated before is dropped: starting the
	 * flow again (another card, another e-mail, a closed and reopened page)
	 * issues a new token later on instead of reviving the old link.
	 *
	 * @param string $scope  store|block.
	 * @param mixed  $pid    Product id.
	 * @param mixed  $domain Raw domain.
	 * @param mixed  $email  Raw e-mail.
	 * @return array<string,mixed>
	 */
	public static function send_code( $scope, $pid, $domain, $email ): array {
		$scope  = self::normalize_scope( $scope );
		$pid    = sanitize_text_field( (string) $pid );
		$domain = self::sanitize_domain( $domain );
		$email  = sanitize_email( (string) $email );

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

		$option  = self::code_option( $scope, $email );
		$existing = get_option( $option );
		$now      = time();
		$interval = (int) apply_filters( 'wc_force_auth_plan_resend_interval', self::RESEND_INTERVAL, $scope );

		if ( is_array( $existing ) && ! empty( $existing['last_sent'] ) ) {
			$wait = $interval - ( $now - (int) $existing['last_sent'] );

			if ( $wait > 0 ) {
				return array(
					'success'   => false,
					'code'      => 'wcfa_rate_limited',
					'resend_in' => $wait,
					'message'   => sprintf(
						/* translators: %d: seconds to wait before requesting a new code. */
						__( 'Please wait %d seconds before requesting a new code.', 'woo-force-authentification-before-checkout' ),
						$wait
					),
				);
			}
		}

		$code = self::generate_code( 6 );

		update_option(
			$option,
			array(
				'code_hash'   => self::hash_token( $code ),
				'email'       => strtolower( $email ),
				'domain'      => $domain,
				// The stored text can be rewritten by a Live Link host fix
				// (tunnel host -> local host); the hash is what the code was
				// requested with, so the verification trusts it.
				'domain_hash' => self::hash_token( $domain ),
				'product_id'  => $pid,
				'expires_at' => $now + ( self::CODE_TTL_MINUTES * 60 ),
				'attempts'   => 0,
				'last_sent'  => $now,
				'created_at' => $now,
			),
			false
		);

		// A new attempt on this surface retires the token issued by a previous one.
		delete_option( self::token_option( $scope ) );

		if ( ! self::send_code_email( $scope, $email, $code, $plan ) ) {
			return array(
				'success' => false,
				'message' => __( 'Could not send the code. Please try again.', 'woo-force-authentification-before-checkout' ),
			);
		}

		return array(
			'success'   => true,
			'domain'    => $domain,
			'email'     => $email,
			'resend_in' => $interval,
			'expires_in' => self::CODE_TTL_MINUTES * 60,
		);
	}

	/**
	 * Deliver the purchase code e-mail.
	 *
	 * @param string              $scope store|block.
	 * @param string              $email Recipient.
	 * @param string              $code  Plain code.
	 * @param array<string,mixed> $plan  Chosen plan.
	 * @return bool
	 */
	private static function send_code_email( string $scope, string $email, string $code, array $plan ): bool {
		$subject = apply_filters(
			'wc_force_auth_plan_code_subject',
			__( 'Your plan confirmation code: {code}', 'woo-force-authentification-before-checkout' ),
			$code,
			$scope
		);

		$subject = str_replace( '{code}', $code, (string) $subject );

		$body = implode(
			"\n",
			array(
				sprintf(
					/* translators: %s: plan name. */
					__( 'Your confirmation code for the %s plan is below.', 'woo-force-authentification-before-checkout' ),
					(string) ( $plan['name'] ?? '' )
				),
				'',
				$code,
				'',
				__( 'The code expires in 10 minutes. If you did not request it, ignore this message.', 'woo-force-authentification-before-checkout' ),
			)
		);

		$smtp = WcForceAuthSmtpMailer::instance();
		$smtp->arm( $scope );

		try {
			return (bool) wp_mail( $email, $subject, $body );
		} finally {
			$smtp->disarm();
		}
	}

	/**
	 * Verify the purchase code and issue the signed checkout link.
	 *
	 * @param string $scope  store|block.
	 * @param mixed  $pid    Product id.
	 * @param mixed  $domain Raw domain.
	 * @param mixed  $email  Raw e-mail.
	 * @param mixed  $code   Submitted code.
	 * @return array<string,mixed>
	 */
	public static function verify_code( $scope, $pid, $domain, $email, $code ): array {
		$scope  = self::normalize_scope( $scope );
		$pid    = sanitize_text_field( (string) $pid );
		$domain = self::sanitize_domain( $domain );
		$email  = sanitize_email( (string) $email );
		$code   = sanitize_text_field( (string) $code );

		if ( ! preg_match( '/^\d{6}$/', $code ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$option = self::code_option( $scope, $email );
		$data   = get_option( $option );

		if ( ! is_array( $data ) || (int) ( $data['expires_at'] ?? 0 ) < time() ) {
			delete_option( $option );

			return array(
				'success' => false,
				'message' => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( ! self::domain_matches( $domain, $data ) || $pid !== (string) ( $data['product_id'] ?? '' ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
			);
		}

		$attempts = (int) ( $data['attempts'] ?? 0 ) + 1;

		if ( $attempts > self::MAX_ATTEMPTS ) {
			delete_option( $option );

			return array(
				'success' => false,
				'message' => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
			);
		}

		if ( ! hash_equals( (string) $data['code_hash'], self::hash_token( $code ) ) ) {
			$data['attempts'] = $attempts;
			update_option( $option, $data, false );

			return array(
				'success' => false,
				'message' => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
			);
		}

		// The code is single use.
		delete_option( $option );

		$token = bin2hex( random_bytes( 16 ) );

		update_option(
			self::token_option( $scope ),
			array(
				'token_hash'  => self::hash_token( $token ),
				'scope'       => $scope,
				'domain'      => $domain,
				'domain_hash' => self::hash_token( $domain ),
				'email'       => strtolower( $email ),
				'product_id'  => $pid,
				'created_at' => time(),
				'expires_at' => time() + ( self::TOKEN_TTL_MINUTES * 60 ),
			),
			false
		);

		return array(
			'success' => true,
			'token'   => $token,
			'url'     => self::checkout_url( $pid, $domain, $email, $token ),
		);
	}

	/**
	 * Build the checkout link handed to the customer.
	 *
	 * @param string $pid    Product id.
	 * @param string $domain Normalized domain.
	 * @param string $email  Confirmed e-mail.
	 * @param string $token  Temporary token.
	 * @return string
	 */
	public static function checkout_url( string $pid, string $domain, string $email, string $token ): string {
		$base = (string) apply_filters( 'wc_force_auth_plan_checkout_base', self::CHECKOUT_BASE );

		return $base . '?' . http_build_query(
			array(
				'a'          => 'checkout',
				'product-id' => $pid,
				'domain'     => $domain,
				'email'      => strtolower( $email ),
				'token'      => $token,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * AJAX handler: send the purchase confirmation code.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_send_code(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_SEND );

		$scope  = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';
		$pid    = isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : '';
		$domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		$result = self::send_code( $scope, $pid, $domain, $email );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: verify the code and return the checkout link.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_verify_code(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_VERIFY );

		$scope  = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'store';
		$pid    = isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : '';
		$domain = isset( $_POST['domain'] ) ? sanitize_text_field( wp_unslash( $_POST['domain'] ) ) : '';
		$email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

		$result = self::verify_code( $scope, $pid, $domain, $email, $code );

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
				'args'                => array(
					'token' => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_string( $param ) && (bool) preg_match( '/^[a-f0-9]{32,}$/', $param );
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

			if ( null !== $domain && ! self::domain_matches( self::sanitize_domain( $domain ), $stored ) ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			if ( null !== $email && strtolower( sanitize_email( (string) $email ) ) !== (string) $stored['email'] ) {
				return new \WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Invalid or expired token.', 'woo-force-authentification-before-checkout' ),
					),
					403
				);
			}

			if ( null !== $product && sanitize_text_field( (string) $product ) !== (string) $stored['product_id'] ) {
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
	 * The password is accepted, saved and never returned. When the request
	 * carries no credential at all nothing is touched and the surface keeps
	 * whatever it had before.
	 *
	 * @param string           $scope   store|block.
	 * @param \WP_REST_Request $request Request.
	 * @return bool Whether credentials were saved.
	 */
	private static function save_smtp_credentials( string $scope, $request ): bool {
		$fields = array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port' );
		$values = array();
		$given  = false;

		foreach ( $fields as $field ) {
			$value = $request->get_param( $field );

			if ( null === $value ) {
				continue;
			}

			$given            = true;
			$values[ $field ] = WcForceAuthBlockSmtp::sanitize( $field, (string) $value );
		}

		if ( ! $given ) {
			return false;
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

		return array(
			'scope'        => $scope,
			'sendAction'   => self::AJAX_SEND,
			'verifyAction' => self::AJAX_VERIFY,
			'sendNonce'    => wp_create_nonce( self::AJAX_SEND ),
			'verifyNonce'  => wp_create_nonce( self::AJAX_VERIFY ),
			'watchAction'  => self::AJAX_WATCH,
			'watchNonce'   => wp_create_nonce( self::AJAX_WATCH ),
			'watchInterval' => self::WATCH_INTERVAL_MS,
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			// The admin is already on the site and logged in: offer both values
			// so the customer only confirms them.
			'siteDomain'   => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'userEmail'    => (string) ( $user && $user->exists() ? $user->user_email : '' ),
			'i18n'         => array(
				'title'        => __( 'Authenticated SMTP plan', 'woo-force-authentification-before-checkout' ),
				'stepDomain'   => __( 'Inform the domain you will authenticate', 'woo-force-authentification-before-checkout' ),
				'domainHint'   => __( 'Only the root host, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'domainPlaceholder' => 'www.site.com.br',
				'stepEmail'    => __( 'Inform your e-mail', 'woo-force-authentification-before-checkout' ),
				'emailHint'    => __( 'We send a code to confirm this address is yours.', 'woo-force-authentification-before-checkout' ),
				'emailPlaceholder' => 'you@site.com.br',
				'stepCode'     => __( 'Confirm the code sent to your e-mail', 'woo-force-authentification-before-checkout' ),
				'codeHint'     => __( 'Enter the 6-digit code.', 'woo-force-authentification-before-checkout' ),
				'codeLabel'    => __( 'Code', 'woo-force-authentification-before-checkout' ),
				'useSite'      => __( 'Use this site', 'woo-force-authentification-before-checkout' ),
				'useEmail'     => __( 'Use my e-mail', 'woo-force-authentification-before-checkout' ),
				'continue'     => __( 'Continue', 'woo-force-authentification-before-checkout' ),
				'confirm'      => __( 'Confirm', 'woo-force-authentification-before-checkout' ),
				'back'         => __( 'Back', 'woo-force-authentification-before-checkout' ),
				'cancel'       => __( 'Cancel', 'woo-force-authentification-before-checkout' ),
				'sending'      => __( 'Sending…', 'woo-force-authentification-before-checkout' ),
				'verifying'    => __( 'Verifying…', 'woo-force-authentification-before-checkout' ),
				'openCheckout' => __( 'Open the checkout link', 'woo-force-authentification-before-checkout' ),
				'linkReady'    => __( 'E-mail confirmed. Use the link below to finish the purchase.', 'woo-force-authentification-before-checkout' ),
				'errorDomain'  => __( 'Enter a valid domain, for example www.site.com.br.', 'woo-force-authentification-before-checkout' ),
				'errorEmail'   => __( 'Enter a valid e-mail address.', 'woo-force-authentification-before-checkout' ),
				'errorCode'    => __( 'Invalid or expired code.', 'woo-force-authentification-before-checkout' ),
				'error'        => __( 'Could not complete the request. Please try again.', 'woo-force-authentification-before-checkout' ),
			),
		);
	}
}
