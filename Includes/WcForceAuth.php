<?php

namespace Lkn\WcForceAuth\Includes;

use Lkn\WcForceAuth\Admin\WcForceAuthAdmin;
use Lkn\WcForceAuth\Admin\WcForceAuthMenu;
use Lkn\WcForceAuth\PublicView\WcForceAuthPublic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The core plugin class.
 *
 * Bootstraps dependencies and registers the admin and public hooks.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuth {

	/**
	 * The loader that maintains and registers all hooks.
	 *
	 * @var WcForceAuthLoader
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @var string
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @var string
	 */
	protected $version;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->version     = defined( 'WC_FORCE_AUTH_VERSION' ) ? WC_FORCE_AUTH_VERSION : '1.0.0';
		$this->plugin_name = 'woo-force-authentification-before-checkout';

		$this->load_dependencies();

		// Defer hook registration to `woocommerce_init` (fired during the `init`
		// action) instead of doing it in the constructor. Instantiating the
		// settings pages registers `default_option_*` filters, and those read the
		// option defaults — translatable strings built with __(). Running that
		// before `init` loads the text domain too early and triggers the
		// "_load_textdomain_just_in_time was called incorrectly" notice on
		// WordPress 6.7+.
		$this->loader->add_action( 'woocommerce_init', $this, 'define_hooks' );
	}

	/**
	 * Register all admin and public hooks.
	 *
	 * Hooked to `woocommerce_init` so translations are already available.
	 */
	public function define_hooks() {
		$this->define_admin_hooks();
		$this->define_public_hooks();

		$this->run();
	}

	/**
	 * Load the dependencies and create the loader.
	 */
	private function load_dependencies() {
		$this->loader = new WcForceAuthLoader();
	}

	/**
	 * Register all admin hooks.
	 */
	private function define_admin_hooks() {
		$plugin_admin = new WcForceAuthAdmin( $this->plugin_name, $this->version );
		$this->loader->add_action( 'admin_notices', $plugin_admin, 'woocommerce_missing_notice' );
		$this->loader->add_action( 'admin_notices', $plugin_admin, 'registration_disabled_notice' );

		$force_settings = new WcForceAuthCheckoutSettings( $this->plugin_name, $this->version );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthCheckoutSettings::AJAX_ACTION, $force_settings, 'ajax_save_settings' );

		$settings = new WcForceAuthSettings( $this->plugin_name, $this->version );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthSettings::AJAX_ACTION, $settings, 'ajax_save_settings' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthSettings::AJAX_TEST_ACTION, $settings, 'ajax_test_email' );

		// Authenticated SMTP for the whole site's mail (once chosen): the mailer
		// applies the store's credentials to every wp_mail() call, and steps
		// aside when another SMTP plugin already delivers.
		WcForceAuthSmtpMailer::instance()->register();

		// Delivery setup of the login page built with the Gutenberg block: its own
		// options, saved through its own actions.
		$block_smtp = new WcForceAuthBlockSmtp();
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthBlockSmtp::AJAX_SAVE, $block_smtp, 'ajax_save' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthBlockSmtp::AJAX_TEST, $block_smtp, 'ajax_test' );

		// "Choose plan" purchase flow: domain, e-mail validation and the signed
		// checkout link. One scope per surface, with its own token.
		$plan_checkout = new WcForceAuthPlanCheckout();
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthPlanCheckout::AJAX_CHECK, $plan_checkout, 'ajax_check_email' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthPlanCheckout::AJAX_VALIDATE, $plan_checkout, 'ajax_validate_email' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthPlanCheckout::AJAX_WATCH, $plan_checkout, 'ajax_watch' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthPlanCheckout::AJAX_CANCEL, $plan_checkout, 'ajax_cancel' );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthPlanCheckout::AJAX_RESUME, $plan_checkout, 'ajax_resume' );

		// The OTP panel inside the "LKN Forms" login block: the block only offers
		// a slot, the controls come from here.
		$block_panel = new WcForceAuthBlockPanel( $this->plugin_name, $this->version, $settings );
		$this->loader->add_action( 'enqueue_block_editor_assets', $block_panel, 'enqueue' );

		$redirect_settings = new WcForceAuthRedirectSettings( $this->plugin_name, $this->version );
		$this->loader->add_action( 'wp_ajax_' . WcForceAuthRedirectSettings::AJAX_ACTION, $redirect_settings, 'ajax_save_settings' );

		$menu = new WcForceAuthMenu( $force_settings, $settings, $redirect_settings );
		$this->loader->add_action( 'admin_menu', $menu, 'register' );

		$this->loader->add_filter( 'plugin_action_links_' . WC_FORCE_AUTH_BASENAME, $this, 'add_settings_link' );
	}

	/**
	 * Register all public-facing hooks.
	 */
	private function define_public_hooks() {
		// Force authentication before checkout (original behaviour, kept intact).
		$checkout = new WcForceAuthCheckout( $this->plugin_name, $this->version );
		$this->loader->add_action( 'template_redirect', $checkout, 'capture_return_url' );
		$this->loader->add_action( 'template_redirect', $checkout, 'redirect_to_account_page' );
		$this->loader->add_action( 'wp_head', $checkout, 'add_wc_notice' );
		$this->loader->add_filter( 'woocommerce_registration_redirect', $checkout, 'redirect_to_checkout', 100 );
		$this->loader->add_filter( 'woocommerce_login_redirect', $checkout, 'redirect_to_checkout', 100 );
		$this->loader->add_action( 'wp_head', $checkout, 'redirect_to_checkout_via_html' );

		// Email OTP authentication.
		$otp = new WcForceAuthOtp( $this->plugin_name, $this->version );
		$this->loader->add_action( 'rest_api_init', $otp, 'register_endpoints' );

		// Open route that validates (and consumes) a plan purchase token.
		$plan_checkout = new WcForceAuthPlanCheckout();
		$this->loader->add_action( 'rest_api_init', $plan_checkout, 'register_rest_routes' );

		// Register the OTP email as a real WooCommerce email so it shows up in
		// the WooCommerce email listings/preview and reuses the store template.
		$this->loader->add_filter( 'woocommerce_email_classes', $this, 'register_otp_email' );
		$this->loader->add_filter( 'woocommerce_transactional_emails_for_block_editor', $this, 'register_otp_email_for_block_editor' );

		// Public assets (OTP styles/scripts on the account page).
		$plugin_public = new WcForceAuthPublic( $otp );
		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_styles' );
		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_scripts' );

		// Fully replace the account login/registration forms with the OTP UI by
		// serving our own myaccount/form-login.php template. The callback itself
		// checks whether OTP is enabled and whether the customer is logged out.
		$this->loader->add_filter( 'woocommerce_locate_template', $otp, 'locate_form_login_template', 99, 4 );

		// A block that asks for the code flow is a plain login form: its markup is
		// replaced by this plugin's own screens (see WcForceAuthBlockOtp), so no
		// OTP option or screen ever lives in another plugin.

		// The "LKN Forms - Login and Register" block draws its own code screens and
		// drives them with its own script; this plugin backs the flow (code
		// generation, e-mail, validation). See WcForceAuthBlockOtp::block_flow(),
		// which that block's plugin calls at render time.

		// "Use this page as the WooCommerce login page": a page of that block
		// becomes the store's login screen. It is an authentication choice, so it
		// lives here too.
		$login_page = new WcForceAuthLoginPage();
		$login_page->register();

		// Safety net: keep WooCommerce's native registration blocked when the
		// passwordless (register and login) mode owns the account creation.
		$this->loader->add_filter( 'woocommerce_process_registration_errors', $otp, 'block_registration', 10, 4 );
	}

	/**
	 * Register the OTP email class with WooCommerce.
	 *
	 * @param array $emails Registered email instances, keyed by class name.
	 * @return array
	 */
	public function register_otp_email( $emails ) {
		if ( class_exists( WcForceAuthOtpEmail::class ) ) {
			$emails['WcForceAuthOtpEmail'] = new WcForceAuthOtpEmail();
		}

		return $emails;
	}

	/**
	 * Opt the OTP email into the WooCommerce block email editor.
	 *
	 * Adds it to the transactional email list so it can be previewed (and edited)
	 * from WooCommerce → Settings → Emails when the block email editor is active.
	 *
	 * @param array $emails Transactional email ids.
	 * @return array
	 */
	public function register_otp_email_for_block_editor( $emails ) {
		if ( ! in_array( 'wc_force_auth_otp', $emails, true ) ) {
			$emails[] = 'wc_force_auth_otp';
		}

		return $emails;
	}

	/**
	 * Add a "Settings" link on the plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function add_settings_link( $links ) {
		$url = admin_url( 'admin.php?page=' . WcForceAuthCheckoutSettings::PAGE_SLUG );

		$links['settings'] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Settings', 'woo-force-authentification-before-checkout' )
		);

		return $links;
	}

	/**
	 * Run the loader to execute all of the registered hooks.
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * Retrieve the plugin name.
	 *
	 * @return string
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * Retrieve the version number.
	 *
	 * @return string
	 */
	public function get_version() {
		return $this->version;
	}
}
