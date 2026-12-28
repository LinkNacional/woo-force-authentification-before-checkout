<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings page for the OTP module.
 *
 * Renders the branded layout template and persists options through an AJAX
 * endpoint (mirrors the Link Nacional "layout + SweetAlert2" pattern).
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthSettings extends WcForceAuthSettingsPage {

	/**
	 * Admin page slug.
	 */
	public const PAGE_SLUG = 'wc-force-auth-otp';

	/**
	 * AJAX action / nonce action name.
	 */
	public const AJAX_ACTION = 'wc_force_auth_save_settings';

	/**
	 * AJAX action / nonce action name for the SMTP test e-mail.
	 */
	public const AJAX_TEST_ACTION = 'wc_force_auth_test_email';

	/**
	 * Constructor.
	 *
	 * @param string $plugin_name The plugin name.
	 * @param string $version     The plugin version.
	 */
	public function __construct( $plugin_name, $version ) {
		parent::__construct( $plugin_name, $version );
	}

	/**
	 * Admin page slug.
	 *
	 * @return string
	 */
	public function get_page_slug(): string {
		return self::PAGE_SLUG;
	}

	/**
	 * AJAX action name.
	 *
	 * @return string
	 */
	public function get_ajax_action(): string {
		return self::AJAX_ACTION;
	}

	/**
	 * Option-name prefix.
	 *
	 * @return string
	 */
	public function get_option_prefix(): string {
		return WcForceAuthOtp::OPTION_PREFIX;
	}

	/**
	 * Default values for every OTP option.
	 *
	 * @return array
	 */
	public function get_defaults(): array {
		return WcForceAuthOtp::defaults();
	}

	/**
	 * Page title.
	 *
	 * @return string
	 */
	public function get_page_title(): string {
		return __( 'Email OTP', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Notice shown above the save button, warning about email deliverability.
	 *
	 * @return array{title?: string, texts?: string[]}
	 */
	protected function get_save_notice(): array {
		return array(
			'title' => __( 'Email delivery', 'woo-force-authentification-before-checkout' ),
			'texts' => array(
				__( 'The one-time passwords are sent by email through your store\'s email system (WooCommerce). Make sure the store email address is correctly configured in WooCommerce → Settings → Emails.', 'woo-force-authentification-before-checkout' ),
				__( 'If your customers are not receiving the codes — or if your store is not sending emails at all — it usually is a mail delivery problem, not a plugin issue.', 'woo-force-authentification-before-checkout' ),
				__( 'In that case, install and configure an SMTP plugin (such as "WP Mail SMTP", "Fluent SMTP" or "Post SMTP") so WordPress can deliver emails reliably.', 'woo-force-authentification-before-checkout' ),
			),
		);
	}

	/**
	 * Settings fields consumed by the layout template.
	 *
	 * @return array
	 */
	public function get_fields(): array {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		// A plan attempt already exists on this surface: the credentials come
		// from the plan, so the fields open and the link to the plans steps out.
		$wcfa_plan_chosen = '' !== (string) ( WcForceAuthPlanCheckout::chosen( 'store' )['product_id'] ?? '' );

		$fields = array(
			'general_title' => array(
				'title'    => __( 'General', 'woo-force-authentification-before-checkout' ),
				'type'     => 'title',
				'id'       => $p . 'general_section',
				'block_id' => 'general',
			),
			$p . 'enable_type' => array(
				'title'             => __( 'Authentication mode', 'woo-force-authentification-before-checkout' ),
				'type'              => 'select',
				'id'                => $p . 'enable_type',
				'options'           => array(
					'disabled'           => __( 'Disabled', 'woo-force-authentification-before-checkout' ),
					// The labels say what happens to registration, not just to the code:
					// "Login only" alone left the reader guessing whether new customers
					// could still sign up.
					'login_only'         => __( 'Login only + Register', 'woo-force-authentification-before-checkout' ),
					'register_and_login' => 'yes' === get_option( 'woocommerce_enable_myaccount_registration', 'no' )
						? __( 'Login and register', 'woo-force-authentification-before-checkout' )
						/* translators: %s: the WooCommerce setting name. */
						: sprintf( __( 'Login and register (unavailable: enable “%s” in WooCommerce first)', 'woo-force-authentification-before-checkout' ), __( 'Allow customers to create an account', 'woo-force-authentification-before-checkout' ) ),
				),
				'options_disabled'  => 'yes' === get_option( 'woocommerce_enable_myaccount_registration', 'no' ) ? array() : array( 'register_and_login' ),
				'default'           => 'disabled',
				'description'       => __( 'Turns email OTP (one-time password) authentication on and chooses how it behaves. While disabled, the default WooCommerce login and registration forms are used.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Authentication mode', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Defines whether customers sign in with an emailed code and whether new accounts can be created.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( '"Disabled": keeps the standard WooCommerce login/registration. "Login only + Register": only customers that already have an account can sign in with a code, and the native registration form stays available for new customers. "Login and register": the 2-in-1 flow — the customer types their email, and we log them in if the account exists or create a passwordless account with the same code if it does not.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'expiration_time' => array(
				'title'             => __( 'Code expiration in Minutes', 'woo-force-authentification-before-checkout' ),
				'type'              => 'number',
				'id'                => $p . 'expiration_time',
				'default'           => '10',
				'description'       => __( 'How long, in minutes, a code stays valid after it is sent to the customer.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Code expiration in Minutes', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Lifetime of each verification code.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Accepts 1 to 60 minutes. If left empty, 10 minutes is used. After this time the code stops working and the customer must request a new one.', 'woo-force-authentification-before-checkout' ),
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '60',
					'step' => '1',
				),
			),
			$p . 'resend_interval' => array(
				'title'             => __( 'Resend interval', 'woo-force-authentification-before-checkout' ),
				'type'              => 'number',
				'id'                => $p . 'resend_interval',
				'default'           => '30',
				'description'       => __( 'How long, in seconds, the customer must wait before requesting a new code.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Resend interval', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Countdown shown until the "Resend" button is enabled.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Accepts 0 to 600 seconds. If left empty, 30 seconds is used. This value also drives the countdown timer on the verification screen and prevents rapid repeated requests.', 'woo-force-authentification-before-checkout' ),
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '600',
					'step' => '1',
				),
			),
			$p . 'code_length' => array(
				'title'             => __( 'Code length', 'woo-force-authentification-before-checkout' ),
				'type'              => 'select',
				'id'                => $p . 'code_length',
				'options'           => array(
					'4' => __( '4 digits', 'woo-force-authentification-before-checkout' ),
					'6' => __( '6 digits', 'woo-force-authentification-before-checkout' ),
					'8' => __( '8 digits', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => '6',
				'description'       => __( 'How many digits the generated one-time password contains.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Code length', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Number of digits in the emailed code.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Choose 4, 6 or 8 digits. More digits are more secure but take longer to type. Default: 6.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'code_format' => array(
				'title'             => __( 'Code format', 'woo-force-authentification-before-checkout' ),
				'type'              => 'select',
				'id'                => $p . 'code_format',
				'options'           => array(
					'plain' => __( 'Plain (123456)', 'woo-force-authentification-before-checkout' ),
					'space' => __( 'Groups with space (123 456)', 'woo-force-authentification-before-checkout' ),
					'dash'  => __( 'Groups with dash (123-456)', 'woo-force-authentification-before-checkout' ),
					'pair'  => __( 'Pairs (12 34 56)', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'plain',
				'description'       => __( 'Visual grouping of the code field, matching common OTP layouts.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Code format', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'How the digits are grouped in the field.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'The separator is only visual: the code is sent without it. "Plain" keeps a single unbroken value (best for the browser one-time-code autofill).', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'code_input' => array(
				'title'             => __( 'Code input style', 'woo-force-authentification-before-checkout' ),
				'type'              => 'select',
				'id'                => $p . 'code_input',
				'options'           => array(
					'single'    => __( 'Single field', 'woo-force-authentification-before-checkout' ),
					'segmented' => __( 'One box per digit', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'single',
				'description'       => __( 'How the verification code is entered.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Code input style', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Single input, or a separate box for each digit.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( '"Single field": one input for the whole code (supports the "Code format" grouping). "One box per digit": a PIN-style row of boxes, one per digit (ignores the "Code format" grouping).', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'notification_style' => array(
				'title'             => __( 'Notification style', 'woo-force-authentification-before-checkout' ),
				'type'              => 'select',
				'id'                => $p . 'notification_style',
				'options'           => array(
					'floating' => __( 'Floating (toasts)', 'woo-force-authentification-before-checkout' ),
					'inline'   => __( 'Inline (inside the component)', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'floating',
				'description'       => __( 'Where the feedback messages (code sent, errors, confirmations) are shown.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Notification style', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Floating uses corner pop-ups; inline shows the messages inside the form.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( '"Floating": messages appear as floating pop-ups (top/bottom corner). "Inline": messages appear inside the form. The "code detected" alert always stays floating.', 'woo-force-authentification-before-checkout' ),
			),

			'appearance_title' => array(
				'title'    => __( 'Appearance', 'woo-force-authentification-before-checkout' ),
				'type'     => 'title',
				'id'       => $p . 'appearance_section',
				'block_id' => 'appearance',
			),
			$p . 'primary_color' => array(
				'title'             => __( 'Primary color', 'woo-force-authentification-before-checkout' ),
				'type'              => 'color',
				'id'                => $p . 'primary_color',
				'preview_link'      => true,
				'default'           => '#22C1DC',
				'description'       => __( 'Accent color applied to the buttons and highlights on the OTP screens.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Primary color', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Color of the "Login", "Resend" and "Verify & Continue" buttons.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Pick a color or type a hex value (for example #22C1DC). If left empty or invalid, the default #22C1DC is used.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'card_bg' => array(
				'title'             => __( 'Card background', 'woo-force-authentification-before-checkout' ),
				'type'              => 'color',
				'id'                => $p . 'card_bg',
				'preview_link'      => true,
				'default'           => '#ffffff',
				'description'       => __( 'Background color of the authentication card.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Card background', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Surface behind the whole form.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'The text color adapts automatically for legibility. Default: white.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'input_bg' => array(
				'title'             => __( 'Input background', 'woo-force-authentification-before-checkout' ),
				'type'              => 'color',
				'id'                => $p . 'input_bg',
				'preview_link'      => true,
				'default'           => '#ffffff',
				'description'       => __( 'Background color of the input fields and the code boxes.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Input background', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Surface of the e-mail / password / code fields.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'The typed text color adapts automatically for legibility. Default: white.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'brand_name_show' => array(
				'title'             => __( 'Display brand name', 'woo-force-authentification-before-checkout' ),
				'type'              => 'radio',
				'id'                => $p . 'brand_name_show',
				'options'           => array(
					'yes' => __( 'Show', 'woo-force-authentification-before-checkout' ),
					'no'  => __( 'Hide', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'yes',
				'description'       => __( 'Controls whether the brand name is shown on the authentication forms.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Display brand name', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Show or hide the brand name on the forms.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'When "Hide" is selected, the brand name is removed from the card and the email.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'brand_name' => array(
				'title'             => __( 'Brand name', 'woo-force-authentification-before-checkout' ),
				'type'              => 'text',
				'id'                => $p . 'brand_name',
				'preview_link'      => true,
				'default'           => '',
				'join'              => $p . 'brand_name_show',
				'dim_when'          => 'no',
				'block_title'       => __( 'Brand name', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Text displayed above the sign-in form.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Pre-filled with the site name (Settings → General).', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'tagline_show' => array(
				'title'             => __( 'Display tagline', 'woo-force-authentification-before-checkout' ),
				'type'              => 'radio',
				'id'                => $p . 'tagline_show',
				'options'           => array(
					'yes' => __( 'Show', 'woo-force-authentification-before-checkout' ),
					'no'  => __( 'Hide', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'no',
				'description'       => __( 'Controls whether the tagline is shown on the authentication forms.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Display tagline', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Show or hide the tagline on the forms.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'When "Hide" is selected, the tagline is removed from the card.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'brand_tagline' => array(
				'title'             => __( 'Tagline', 'woo-force-authentification-before-checkout' ),
				'type'              => 'text',
				'id'                => $p . 'brand_tagline',
				'preview_link'      => true,
				'default'           => '',
				'join'              => $p . 'tagline_show',
				'dim_when'          => 'no',
				'block_title'       => __( 'Tagline', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Secondary line shown under the brand name.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Pre-filled with the site tagline (Settings → General).', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'logo_show' => array(
				'title'             => __( 'Display logo', 'woo-force-authentification-before-checkout' ),
				'type'              => 'radio',
				'id'                => $p . 'logo_show',
				'options'           => array(
					'yes' => __( 'Show', 'woo-force-authentification-before-checkout' ),
					'no'  => __( 'Hide', 'woo-force-authentification-before-checkout' ),
				),
				'default'           => 'yes',
				'description'       => __( 'Controls whether the logo is shown on the authentication forms.', 'woo-force-authentification-before-checkout' ),
				'block_title'       => __( 'Display logo', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Show or hide the logo on the forms.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'When "Hide" is selected, the logo is removed from the card and the email.', 'woo-force-authentification-before-checkout' ),
			),
			$p . 'logo_url' => array(
				'title'             => __( 'Logo URL', 'woo-force-authentification-before-checkout' ),
				'type'              => 'text',
				'id'                => $p . 'logo_url',
				'preview_link'      => true,
				'default'           => '',
				'join'              => $p . 'logo_show',
				'dim_when'          => 'no',
				'block_title'       => __( 'Logo URL', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => __( 'Logo displayed on the login and verification screens.', 'woo-force-authentification-before-checkout' ),
				'input_description' => __( 'Pre-filled with the site icon (Settings → General).', 'woo-force-authentification-before-checkout' ),
			),
			'texts_title' => array(
				'title'    => __( 'Texts', 'woo-force-authentification-before-checkout' ),
				'type'     => 'title',
				'id'       => $p . 'texts_section',
				'block_id' => 'texts',
			),
			$p . 'text_editor' => array(
				'title' => __( 'Texts', 'woo-force-authentification-before-checkout' ),
				'type'  => 'editor',
				'id'    => $p . 'text_editor',
			),
			'smtp_title' => array(
				'title'    => __( 'Authenticated SMTP', 'woo-force-authentification-before-checkout' ),
				'type'     => 'title',
				'id'       => $p . 'smtp_section',
				'block_id' => 'smtp',
			),
			$p . 'mail_delivery' => array(
				// The texts come from WcForceAuthSmtpCopy: the block editor shows the
				// same settings, and two copies of the same sentence drift apart.
				'title'             => WcForceAuthSmtpCopy::delivery_title(),
				'type'              => 'choice_cards',
				'id'                => $p . 'mail_delivery',
				'options'           => array(
					'php'  => array(
						'label' => WcForceAuthSmtpCopy::php_label(),
						'desc'  => WcForceAuthSmtpCopy::php_desc(),
					),
					'smtp' => array(
						'label' => WcForceAuthSmtpCopy::smtp_label(),
						'desc'  => WcForceAuthSmtpCopy::smtp_desc(),
					),
				),
				'default'           => 'php',
				// The label column and the card header share the same sentence: the
				// layout prints it once (in the label column) and skips the repeat.
				'description'       => WcForceAuthSmtpCopy::delivery_desc(),
				'block_title'       => WcForceAuthSmtpCopy::delivery_title(),
				'block_sub_title'   => WcForceAuthSmtpCopy::delivery_desc(),
				// The header repeats the explanation already in the label column.
				'block_sub_repeat'  => true,
				// The credential fields sit two per row on this screen.
				'children_columns'  => 2,
				// Grey notice that only makes sense while the native mailer is in use.
				// Rendered here as markup; the block draws the same two parts as
				// elements, which is why the provider keeps heading and body apart.
				'input_warning'     => '<strong>' . esc_html( WcForceAuthSmtpCopy::warning_title() ) . '</strong><br>' . esc_html( WcForceAuthSmtpCopy::warning_text() ),
				'input_warning_when' => 'php',
				// Inline status for the post-checkout watch: the spinner shows while
				// the page polls for the webhook, and the popup button reopens the
				// checkout-link dialog that closed when the link was clicked.
				'header_actions'    => '<span class="wcfa-plan-watch" data-wcfa-plan-watch hidden><span class="wcfa-plan-watch__spinner" aria-hidden="true"></span></span>'
					. '<button type="button" class="wcfa-plan-reopen" data-wcfa-plan-reopen hidden aria-label="' . esc_attr__( 'Open the checkout link', 'woo-force-authentification-before-checkout' ) . '" title="' . esc_attr__( 'Open the checkout link', 'woo-force-authentification-before-checkout' ) . '"><span class="dashicons dashicons-external" aria-hidden="true"></span></button>',
			),
			$p . 'smtp_host' => array(
				'title'             => __( 'host', 'woo-force-authentification-before-checkout' ),
				'type'              => 'text',
				'id'                => $p . 'smtp_host',
				'default'           => '',
				'join'              => $p . 'smtp_cloud',
				'show_when'         => 'cloud',
				'block_title'       => __( 'host', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => '',
				// Compact: no label column, the input carries the example instead.
				'compact'           => true,
				'cloud_field'       => true,
				'hidden'            => ! $wcfa_plan_chosen,
				'custom_attributes' => array( 'placeholder' => 'smtp.linknacional.com.br' ),
			),
			$p . 'smtp_user' => array(
				'title'             => __( 'user', 'woo-force-authentification-before-checkout' ),
				'type'              => 'text',
				'id'                => $p . 'smtp_user',
				'default'           => '',
				'join'              => $p . 'smtp_cloud',
				'show_when'         => 'cloud',
				'block_title'       => __( 'user', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => '',
				'compact'           => true,
				'cloud_field'       => true,
				'hidden'            => ! $wcfa_plan_chosen,
				'custom_attributes' => array( 'placeholder' => 'usuario@seudominio.com' ),
			),
			$p . 'smtp_password' => array(
				'title'             => __( 'password', 'woo-force-authentification-before-checkout' ),
				'type'              => 'password',
				'id'                => $p . 'smtp_password',
				'default'           => '',
				// The stored secret is never written back into the page.
				'no_value'          => true,
				'join'              => $p . 'smtp_cloud',
				'show_when'         => 'cloud',
				'block_title'       => __( 'password', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => '',
				'compact'           => true,
				'cloud_field'       => true,
				'hidden'            => ! $wcfa_plan_chosen,
				'input_description' => WcForceAuthSmtpCopy::password_hint(),
				// A stored password is never printed back: the field only learns how
				// long it is, so it can look filled (blue background + one asterisk
				// per character) without the secret ever reaching the page.
				'custom_attributes' => array(
					'placeholder'               => ( strlen( (string) get_option( $p . 'smtp_password', '' ) ) > 0 ? str_repeat( '*', strlen( (string) get_option( $p . 'smtp_password', '' ) ) ) : '' ),
					'data-wcfa-password-saved'  => strlen( (string) get_option( $p . 'smtp_password', '' ) ) > 0 ? '1' : '0',
					'data-wcfa-password-length' => (string) strlen( (string) get_option( $p . 'smtp_password', '' ) ),
				),
			),
			$p . 'smtp_port' => array(
				'title'             => __( 'port', 'woo-force-authentification-before-checkout' ),
				'type'              => 'number',
				'id'                => $p . 'smtp_port',
				'default'           => '587',
				'join'              => $p . 'smtp_cloud',
				'show_when'         => 'cloud',
				'block_title'       => __( 'port', 'woo-force-authentification-before-checkout' ),
				'block_sub_title'   => '',
				'compact'           => true,
				'cloud_field'       => true,
				'hidden'            => ! $wcfa_plan_chosen,
				'custom_attributes' => array(
					'min'         => '1',
					'max'         => '65535',
					'step'        => '1',
					'placeholder' => '587',
				),
			),
			$p . 'smtp_test' => array(
				'title'       => __( 'Test delivery', 'woo-force-authentification-before-checkout' ),
				'type'        => 'button',
				'id'          => $p . 'smtp_test',
				'label'       => WcForceAuthSmtpCopy::test_label(),
				'class'       => 'wcfa-smtp-test',
				'join'        => $p . 'smtp_cloud',
				'show_when'   => 'cloud',
				'compact'     => true,
				'full_width'  => true,
				'cloud_field' => true,
				'hidden'      => ! $wcfa_plan_chosen,
				'block_title' => '',
				'block_sub_title' => '',
				'input_description' => '',
			),
			// Plans live inside the SMTP tab: they are the next step after choosing
			// authenticated delivery, not a separate screen.
			$p . 'plans' => array(
				'title'       => WcForceAuthSmtpCopy::plans_title(),
				'type'        => 'html',
				'id'          => $p . 'plans',
				'block_title' => WcForceAuthSmtpCopy::plans_title(),
				'block_sub_title' => WcForceAuthSmtpCopy::plans_desc(),
				// The label column carries the same description the block header shows.
				'description' => WcForceAuthSmtpCopy::plans_desc(),
				// Buying a plan only makes sense once the store chose authenticated
				// SMTP: under the native PHP mailer the block stays hidden.
				'controlled_by' => $p . 'mail_delivery',
				'show_when'     => 'smtp',
				'html'          => $this->render_plans_html(),
			),
		);

		// Origin of the authenticated SMTP: the block opens right below the
		// delivery choice, with Authenticated SMTP marked. External SMTP keeps the
		// notice when another delivery path owns the site's mail; Cloud SMTP
		// reveals the details button that scrolls to the plans.
		$fields[ $p . 'smtp_source' ] = array(
			'title'             => WcForceAuthSmtpCopy::source_title(),
			'type'              => 'radio',
			'id'                => $p . 'smtp_source',
			'options'           => array(
				'external' => WcForceAuthSmtpCopy::external_source_label(),
				'cloud'    => WcForceAuthSmtpCopy::cloud_source_label(),
			),
			'default'           => 'external',
			// The origin only makes sense with Authenticated SMTP marked: under
			// the native PHP mailer the block stays hidden.
			'controlled_by'     => $p . 'mail_delivery',
			'show_when'         => 'smtp',
			'description'       => WcForceAuthSmtpCopy::source_desc(),
			'block_title'       => WcForceAuthSmtpCopy::source_title(),
			'block_sub_title'   => WcForceAuthSmtpCopy::source_desc(),
			'block_sub_repeat'  => true,
			'options_input_description' => array(
				'external' => WcForceAuthSmtpCopy::external_source_desc(),
				'cloud'    => WcForceAuthSmtpCopy::cloud_source_desc(),
			),
		);

		// The notice only belongs to a site that actually has another delivery
		// path owning its mail: on a clean site nothing is being overridden.
		if ( WcForceAuthMailDetector::is_active() ) {
			$fields[ $p . 'smtp_source' ]['input_warnings'] = array(
				'external' => '<strong>'
					. esc_html( WcForceAuthSmtpCopy::external_title() )
					. '</strong><br>'
					. esc_html( WcForceAuthSmtpCopy::external_text() ),
			);
		}

		$fields[ $p . 'smtp_details' ] = array(
			'title'             => '',
			'type'              => 'button',
			'id'                => $p . 'smtp_details',
			'label'             => WcForceAuthSmtpCopy::view_details(),
			'class'             => 'wcfa-cloud-details',
			'join'              => $p . 'smtp_cloud',
			'show_when'         => 'cloud',
			'compact'           => true,
			'full_width'        => true,
			'block_title'       => '',
			'block_sub_title'   => '',
			'input_description' => '',
			'custom_attributes' => array( 'data-wcfa-cloud-details' => '1' ),
			'hidden'            => $wcfa_plan_chosen,
		);

		// Third block: the Cloud SMTP credentials. It opens right below the source
		// choice, only when Cloud SMTP is marked, and holds host/user/password/port
		// as children (the same fields, now owned by the cloud block).
		$fields[ $p . 'smtp_cloud' ] = array(
			'title'             => WcForceAuthSmtpCopy::cloud_source_label(),
			'type'              => 'html',
			'id'                => $p . 'smtp_cloud',
			'html'              => '',
			'description'       => WcForceAuthSmtpCopy::cloud_source_desc(),
			'block_title'       => WcForceAuthSmtpCopy::cloud_source_label(),
			'block_sub_title'   => WcForceAuthSmtpCopy::cloud_source_desc(),
			'block_sub_repeat'  => true,
			'controlled_by'     => $p . 'smtp_source',
			'show_when'         => 'cloud',
			'children_columns'  => 2,
		);

		// The plans belong to the Cloud SMTP choice now, and the purchase flow is
		// released even with an external SMTP active.
		$fields[ $p . 'plans' ]['controlled_by'] = $p . 'smtp_source';
		$fields[ $p . 'plans' ]['show_when']     = 'cloud';

		// An authenticated SMTP is already configured (external plugin, mu-plugin
		// or theme): the manual credential fields stay hidden, unless the store
		// chose Cloud SMTP (then the credentials come from the plan).
		if ( WcForceAuthMailDetector::is_active() && 'cloud' !== (string) get_option( $p . 'smtp_source', 'external' ) ) {
			foreach ( array( 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_test' ) as $wcfa_hidden ) {
				unset( $fields[ $p . $wcfa_hidden ] );
			}
		}

		// Keep the source block right below the delivery block.
		$wcfa_ordered = array();

		foreach ( $fields as $wcfa_key => $wcfa_field ) {
			if ( $wcfa_key === $p . 'smtp_source' || $wcfa_key === $p . 'smtp_details' || $wcfa_key === $p . 'smtp_cloud' ) {
				continue;
			}

			$wcfa_ordered[ $wcfa_key ] = $wcfa_field;

			if ( $wcfa_key === $p . 'mail_delivery' ) {
				$wcfa_ordered[ $p . 'smtp_source' ]  = $fields[ $p . 'smtp_source' ];
				$wcfa_ordered[ $p . 'smtp_details' ] = $fields[ $p . 'smtp_details' ];
				$wcfa_ordered[ $p . 'smtp_cloud' ]   = $fields[ $p . 'smtp_cloud' ];
			}
		}

		$fields = $wcfa_ordered;

		return $fields;
	}

	/**
	 * Extra data for the settings script: the SMTP test action and nonce.
	 *
	 * @return array<string,mixed>
	 */
	protected function get_extra_script_data(): array {
		return array(
			'testAction'               => self::AJAX_TEST_ACTION,
			'testNonce'                => wp_create_nonce( self::AJAX_TEST_ACTION ),
			'planCheckout'             => WcForceAuthPlanCheckout::script_data( 'store' ),
			'passwordSavedPlaceholder' => WcForceAuthSmtpCopy::password_saved_placeholder(),
			// Only the length travels: never the stored secret.
			'passwordLength'           => strlen( (string) get_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_password', '' ) ),
		);
	}

	/**
	 * An empty password field means "keep the stored password": the value is
	 * never printed back into the page, so a blank submit must not wipe it.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted value.
	 * @return bool
	 */
	protected function should_skip_saving( $key, $value ): bool {
		return 'smtp_password' === $key && '' === trim( (string) $value );
	}

	/**
	 * Resolve a default value, honoring mode-aware texts (see
	 * WcForceAuthOtp::default_for()).
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	protected function default_value( $key ) {
		return WcForceAuthOtp::default_for( $key );
	}

	/**
	 * Normalize a stored value so a text still equal to a known default keeps
	 * following the current mode (see WcForceAuthOtp::normalize_stored_value()).
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Stored value.
	 * @return mixed
	 */
	protected function normalize_value( $key, $value ) {
		return WcForceAuthOtp::normalize_stored_value( $key, $value );
	}

	/**
	 * The Cloud SMTP plans, as data.
	 *
	 * Kept out of the markup so other places (the block editor's modal) can
	 * list the same plans without scraping HTML.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function smtp_plans(): array {
		$plans = array(
			array(
				'name'       => 'Starter SMTP 50k',
				'product_id' => '51920',
				'volume'     => '50k',
				'price'    => 'R$74,95',
				'badge'    => '',
				'url'      => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=51920&billingcycle=monthly&skipconfig=1',
				'feats'    => array(
					__( 'Live guided setup', 'woo-force-authentification-before-checkout' ),
					__( 'Premium shared IP', 'woo-force-authentification-before-checkout' ),
					__( 'Reports dashboard', 'woo-force-authentification-before-checkout' ),
					__( 'SPF, DKIM and DMARC authentication', 'woo-force-authentification-before-checkout' ),
					__( 'No commitment', 'woo-force-authentification-before-checkout' ),
				),
				'featured' => false,
			),
			array(
				'name'       => 'Starter II SMTP 100K',
				'product_id' => '110095',
				'volume'     => '100k',
				'price'    => 'R$149,95',
				'badge'    => '',
				'url'      => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=110095&billingcycle=monthly&skipconfig=1',
				'feats'    => array(
					__( 'Live guided setup', 'woo-force-authentification-before-checkout' ),
					__( 'Premium shared IP', 'woo-force-authentification-before-checkout' ),
					__( 'Reports dashboard', 'woo-force-authentification-before-checkout' ),
					__( 'SPF, DKIM and DMARC authentication', 'woo-force-authentification-before-checkout' ),
					__( 'No commitment', 'woo-force-authentification-before-checkout' ),
				),
				'featured' => true,
			),
			array(
				'name'       => 'Growth SMTP 200K',
				'product_id' => '120093',
				'volume'     => '200k',
				'price'    => 'R$299,95',
				'badge'    => '',
				'url'      => 'https://cliente.linknacional.com.br/cart.php?a=add&pid=120093&billingcycle=monthly&skipconfig=1',
				'feats'    => array(
					__( 'Live guided setup', 'woo-force-authentification-before-checkout' ),
					__( 'Premium shared IP', 'woo-force-authentification-before-checkout' ),
					__( 'Reports dashboard', 'woo-force-authentification-before-checkout' ),
					__( 'SPF, DKIM and DMARC authentication', 'woo-force-authentification-before-checkout' ),
					__( 'No commitment', 'woo-force-authentification-before-checkout' ),
				),
				'featured' => false,
			),
		);

		/**
		 * Filter the Cloud SMTP plans (name, volume, price, badge, url, feats,
		 * featured).
		 *
		 * @param array $plans Plan definitions.
		 */
		return (array) apply_filters( 'wc_force_auth_smtp_plans', $plans );
	}

	/**
	 * Render the Cloud SMTP plan cards.
	 *
	 * Names, volumes, prices and checkout links are the production Link Nacional
	 * store values, filterable through `wc_force_auth_smtp_plans`.
	 *
	 * @return string
	 */
	private function render_plans_html() {
		$plans  = self::smtp_plans();
		$chosen = WcForceAuthPlanCheckout::chosen( 'store' );
		$chosen_id = (string) ( $chosen['product_id'] ?? '' );

		ob_start();
		?>
		<div class="wcfa-plans__detail" data-wcfa-plan-chosen<?php echo '' === $chosen_id ? ' hidden' : ''; ?>>
			<div class="wcfa-plans__detail-head">
				<span class="wcfa-plans__chosen-name" data-field="chosen-name"><?php echo esc_html( WcForceAuthSmtpCopy::chosen_plan() ); ?><?php echo '' !== (string) ( $chosen['name'] ?? '' ) ? ': ' . esc_html( (string) $chosen['name'] ) : ''; ?></span>
				<a class="wcfa-plans__details-link" data-wcfa-plan-details href="<?php echo esc_url( WcForceAuthPlanCheckout::DETAILS_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html( WcForceAuthSmtpCopy::view_details() ); ?>
				</a>
				<span class="wcfa-plans__sep" aria-hidden="true">|</span>
				<button type="button" class="wcfa-plans__switch" data-wcfa-plan-switch>
					<?php echo esc_html( WcForceAuthSmtpCopy::switch_plans() ); ?>
				</button>
			</div>
			<?php $chosen_country = strtoupper( (string) ( $chosen['country'] ?? '' ) ); ?>
			<?php $countries      = WcForceAuthPlanCheckout::countries(); ?>
			<div class="wcfa-plans__fields">
				<div class="wcfa-plans__field">
					<span class="wcfa-plans__field-label"><?php echo esc_html__( 'First name', 'woo-force-authentification-before-checkout' ); ?></span>
					<span class="wcfa-plans__field-value" data-field="chosen-firstname"><?php echo esc_html( (string) ( $chosen['firstname'] ?? '' ) ); ?></span>
				</div>
				<div class="wcfa-plans__field">
					<span class="wcfa-plans__field-label"><?php echo esc_html__( 'Last name', 'woo-force-authentification-before-checkout' ); ?></span>
					<span class="wcfa-plans__field-value" data-field="chosen-lastname"><?php echo esc_html( (string) ( $chosen['lastname'] ?? '' ) ); ?></span>
				</div>
				<div class="wcfa-plans__field">
					<span class="wcfa-plans__field-label"><?php echo esc_html__( 'E-mail', 'woo-force-authentification-before-checkout' ); ?></span>
					<span class="wcfa-plans__field-value" data-field="chosen-email"><?php echo esc_html( (string) ( $chosen['email'] ?? '' ) ); ?></span>
				</div>
				<div class="wcfa-plans__field">
					<span class="wcfa-plans__field-label"><?php echo esc_html__( 'Domain', 'woo-force-authentification-before-checkout' ); ?></span>
					<span class="wcfa-plans__field-value" data-field="chosen-domain"><?php echo esc_html( (string) ( $chosen['domain'] ?? '' ) ); ?></span>
				</div>
				<div class="wcfa-plans__field">
					<span class="wcfa-plans__field-label"><?php echo esc_html__( 'Country', 'woo-force-authentification-before-checkout' ); ?></span>
					<span class="wcfa-plans__field-value" data-field="chosen-country"><?php echo esc_html( (string) ( $countries[ $chosen_country ] ?? $chosen_country ) ); ?></span>
				</div>
			</div>
		</div>
		<div class="wcfa-plans"<?php echo '' !== $chosen_id ? ' hidden' : ''; ?>>
			<?php foreach ( $plans as $plan ) : ?>
				<div class="wcfa-plan<?php echo ! empty( $plan['featured'] ) ? ' wcfa-plan--featured' : ''; ?>">
					<span class="wcfa-plan__badge"><?php echo esc_html( ! empty( $plan['badge'] ) ? $plan['badge'] : $plan['name'] ); ?></span>
					<p class="wcfa-plan__volume"><?php echo esc_html( $plan['volume'] ); ?><span class="wcfa-plan__unit"><?php echo esc_html( WcForceAuthSmtpCopy::per_month_mail() ); ?></span></p>
					<p class="wcfa-plan__price"><?php echo esc_html( $plan['price'] ); ?><span class="wcfa-plan__period"><?php echo esc_html( WcForceAuthSmtpCopy::per_month() ); ?></span></p>
					<ul class="wcfa-plan__features">
						<?php foreach ( (array) $plan['feats'] as $feature ) : ?>
							<li><?php echo esc_html( $feature ); ?></li>
						<?php endforeach; ?>
					</ul>
					<button type="button" class="wcfa-plan__cta" data-wcfa-plan-cta data-plan-id="<?php echo esc_attr( $plan['product_id'] ); ?>" data-plan-name="<?php echo esc_attr( $plan['name'] ); ?>">
						<?php echo esc_html( WcForceAuthSmtpCopy::choose_plan() ); ?>
					</button>
				</div>
			<?php endforeach; ?>
		</div>
		<p class="wcfa-plans__note"><?php echo esc_html( WcForceAuthSmtpCopy::plans_note() ); ?></p>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Sanitize a single setting value according to its key.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Raw value.
	 * @return string
	 */
	protected function sanitize_option( $key, $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';

		switch ( $key ) {
			case 'enable_type':
				if ( 'register_and_login' === $value && 'yes' !== get_option( 'woocommerce_enable_myaccount_registration', 'no' ) ) {
					// Registration is disabled in WooCommerce: never create accounts.
					return 'login_only';
				}

				return in_array( $value, array( 'disabled', 'login_only', 'register_and_login' ), true ) ? $value : 'disabled';

			case 'expiration_time':
				return (string) max( 1, min( 60, absint( $value ) ) );

			case 'resend_interval':
				return (string) max( 0, min( 600, absint( $value ) ) );

			case 'code_length':
				return in_array( (string) absint( $value ), array( '4', '6', '8' ), true ) ? (string) absint( $value ) : '6';

			case 'code_format':
				return in_array( $value, array( 'plain', 'space', 'dash', 'pair' ), true ) ? $value : 'plain';

			case 'code_input':
				return in_array( $value, array( 'single', 'segmented' ), true ) ? $value : 'single';

			case 'notification_style':
				return in_array( $value, array( 'floating', 'inline' ), true ) ? $value : 'floating';

			case 'mail_delivery':
				return in_array( $value, array( 'php', 'smtp' ), true ) ? $value : 'php';

			case 'smtp_source':
				return in_array( $value, array( 'external', 'cloud' ), true ) ? $value : 'external';

			case 'smtp_host':
				$host = strtolower( sanitize_text_field( $value ) );
				// Keep only a hostname shape; anything else is dropped, not stored.
				return preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) ? $host : '';

			case 'smtp_user':
				return sanitize_email( $value ) !== '' ? sanitize_email( $value ) : sanitize_text_field( $value );

			case 'smtp_password':
				// Stored verbatim (minus line breaks): altering a password breaks the
				// SMTP login. It is never printed back into the page.
				return str_replace( array( "\r", "\n" ), '', (string) $value );

			case 'smtp_port':
				$port = absint( $value );

				return ( $port > 0 && $port <= 65535 ) ? (string) $port : '587';

			case 'primary_color':
				$color = sanitize_hex_color( $value );
				return $color ? $color : '#22C1DC';

			case 'brand_name_show':
			case 'tagline_show':
			case 'logo_show':
				return 'no' === $value ? 'no' : 'yes';

			case 'card_bg':
			case 'input_bg':
				$color = sanitize_hex_color( $value );
				return $color ? $color : '#ffffff';

			case 'logo_url':
				return esc_url_raw( $value );

			case 'legal_text':
			case 'email_message':
			case 'email_footer_note':
				return wp_kses_post( $value );

			default:
				return sanitize_text_field( $value );
		}
	}

	/**
	 * AJAX handler: send a test e-mail through the saved SMTP settings.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_test_email() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_TEST_ACTION );

		if ( WcForceAuthMailDetector::is_active() ) {
			wp_send_json_error( array( 'message' => WcForceAuthSmtpCopy::external_text() ) );
		}

		$config = WcForceAuthSmtpMailer::config();

		if ( 'smtp' !== $config['delivery'] || '' === $config['host'] ) {
			wp_send_json_error( array( 'message' => __( 'Select Authenticated SMTP and fill in the host before testing.', 'woo-force-authentification-before-checkout' ) ) );
		}

		$to = sanitize_email( (string) get_option( 'admin_email' ) );

		if ( '' === $to ) {
			wp_send_json_error( array( 'message' => __( 'The store admin e-mail is not configured.', 'woo-force-authentification-before-checkout' ) ) );
		}

		$mailer = WcForceAuthSmtpMailer::instance();
		$mailer->arm();

		$sent = wp_mail(
			$to,
			__( 'SMTP test from your store', 'woo-force-authentification-before-checkout' ),
			__( 'This message was delivered through the authenticated SMTP server configured in the plugin.', 'woo-force-authentification-before-checkout' )
		);

		$mailer->disarm();

		if ( ! $sent ) {
			wp_send_json_error( array( 'message' => __( 'The test message could not be sent. Check the host, user, password and port.', 'woo-force-authentification-before-checkout' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: recipient e-mail address. */
					__( 'Test message sent to %s.', 'woo-force-authentification-before-checkout' ),
					$to
				),
			)
		);
	}
}
