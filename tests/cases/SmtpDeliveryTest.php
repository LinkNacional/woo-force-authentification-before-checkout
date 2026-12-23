<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use WcfaTests\Lib\Wp;
use WcfaTests\Lib\WpTestCase;

/**
 * The "SMTP Autenticado" tab: delivery choice and the SMTP credentials. Once
 * chosen, authenticated SMTP carries every message the site sends.
 */
class SmtpDeliveryTest extends WpTestCase {

	/**
	 * Load WordPress' bundled PHPMailer (wp_mail() loads it lazily, but the CLI
	 * suite inspects instances directly).
	 *
	 * @return string Fully qualified PHPMailer class name.
	 */
	private function phpmailer_class(): string {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		return 'PHPMailer\\PHPMailer\\PHPMailer';
	}

	/**
	 * Call a protected method on a settings page.
	 *
	 * @param WcForceAuthSettings $page Settings page.
	 * @param string              $key  Option key (without prefix).
	 * @param mixed               $in   Raw input.
	 * @return mixed
	 */
	private function sanitize( WcForceAuthSettings $page, string $key, $in ) {
		$ref = new \ReflectionMethod( $page, 'sanitize_option' );
		$ref->setAccessible( true );

		return $ref->invoke( $page, $key, $in );
	}

	public function test_smtp_defaults_keep_php_delivery(): void {
		$defaults = WcForceAuthOtp::defaults();

		$this->assertSame( 'php', $defaults['mail_delivery'], 'delivery defaults to the PHP mailer' );
		$this->assertSame( '587', $defaults['smtp_port'], 'default SMTP port is 587' );
		$this->assertSame( '', $defaults['smtp_host'], 'no host is stored by default' );
		$this->assertSame( '', $defaults['smtp_user'], 'no user is stored by default' );
		$this->assertSame( '', $defaults['smtp_password'], 'no password is stored by default' );
	}

	public function test_mail_delivery_allowlist(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( 'smtp', $this->sanitize( $page, 'mail_delivery', 'smtp' ), 'smtp accepted' );
		$this->assertSame( 'php', $this->sanitize( $page, 'mail_delivery', 'php' ), 'php accepted' );
		$this->assertSame( 'php', $this->sanitize( $page, 'mail_delivery', 'garbage' ), 'unknown falls back to php' );
	}

	public function test_smtp_port_is_clamped_and_falls_back(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '587' ), 'valid port kept' );
		$this->assertSame( '465', $this->sanitize( $page, 'smtp_port', '465' ), 'valid port kept' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '' ), 'empty port falls back to 587' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', '0' ), 'zero port falls back to 587' );
		$this->assertSame( '587', $this->sanitize( $page, 'smtp_port', 'abc' ), 'non-numeric port falls back to 587' );
	}

	public function test_smtp_host_and_user_are_sanitized(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame( 'smtp.linknacional.com.br', $this->sanitize( $page, 'smtp_host', '  smtp.linknacional.com.br  ' ), 'host trimmed' );
		$this->assertSame( '', $this->sanitize( $page, 'smtp_host', '<script>alert(1)</script>' ), 'host stripped of markup' );
		$this->assertSame( 'usuario@seudominio.com', $this->sanitize( $page, 'smtp_user', 'usuario@seudominio.com' ), 'user kept' );
	}

	public function test_smtp_password_keeps_special_characters(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		$this->assertSame(
			'p@ss:w/rd!#$%&*()+',
			$this->sanitize( $page, 'smtp_password', 'p@ss:w/rd!#$%&*()+' ),
			'a password is stored verbatim so the SMTP login keeps working'
		);
		$this->assertSame(
			'abc123',
			$this->sanitize( $page, 'smtp_password', "abc\r\n123" ),
			'line breaks are removed'
		);
	}

	public function test_mailer_applies_the_store_smtp_to_every_send(): void {
		$mailer = new WcForceAuthSmtpMailer();

		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'smtp',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
				'smtp_port'     => '587',
			)
		);

		$class = $this->phpmailer_class();

		// Not armed: an ordinary message of the site (order, password reset,
		// WooCommerce e-mail) also goes through the configured SMTP.
		$idle = new $class( true );
		$mailer->apply( $idle );
		$this->assertSame( 'smtp', $idle->Mailer, 'every message of the site uses the configured SMTP' );

		$mailer->arm();
		$armed = new $class( true );
		$mailer->apply( $armed );
		$mailer->disarm();

		$this->assertSame( 'smtp', $armed->Mailer, 'armed mailer switches to SMTP' );
		$this->assertSame( 'smtp.linknacional.com.br', $armed->Host, 'host applied' );
		$this->assertSame( 587, (int) $armed->Port, 'port applied' );
		$this->assertSame( 'usuario@seudominio.com', $armed->Username, 'user applied' );
		$this->assertSame( 'segredo', $armed->Password, 'password applied' );
		$this->assertTrue( $armed->SMTPAuth, 'authentication on when credentials exist' );
	}

	public function test_mailer_ignores_smtp_when_php_delivery_is_chosen(): void {
		Wp::setOtpConfig(
			array(
				'mail_delivery' => 'php',
				'smtp_host'     => 'smtp.linknacional.com.br',
				'smtp_user'     => 'usuario@seudominio.com',
				'smtp_password' => 'segredo',
			)
		);

		$mailer = new WcForceAuthSmtpMailer();
		$mailer->arm();

		$class     = $this->phpmailer_class();
		$phpmailer = new $class( true );
		$mailer->apply( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer, 'saved credentials do not hijack the PHP mailer' );
	}

	public function test_settings_fields_expose_the_smtp_tab(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$this->assertTrue( isset( $fields[ $p . 'smtp_host' ] ), 'host field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_user' ] ), 'user field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_password' ] ), 'password field exists' );
		$this->assertTrue( isset( $fields[ $p . 'smtp_port' ] ), 'port field exists' );
		$this->assertSame( $p . 'mail_delivery', $fields[ $p . 'smtp_host' ]['join'], 'host joins the delivery choice' );
		$this->assertSame( 'smtp', $fields[ $p . 'smtp_host' ]['show_when'], 'host shows only for SMTP' );

		$blocks = array();
		foreach ( $fields as $field ) {
			if ( 'title' === $field['type'] && ! empty( $field['block_id'] ) ) {
				$blocks[] = $field['block_id'];
			}
		}

		$this->assertTrue( in_array( 'smtp', $blocks, true ), 'the page gets an SMTP tab' );
	}

	public function test_plans_live_inside_the_smtp_tab(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$blocks = array();
		$titles = array();
		foreach ( $fields as $key => $field ) {
			if ( 'title' === $field['type'] ) {
				$block_id       = ! empty( $field['block_id'] ) ? $field['block_id'] : $field['title'];
				$blocks[]       = $block_id;
				$titles[ $key ] = $block_id;
			}
		}

		$this->assertFalse( in_array( 'plans', $blocks, true ), 'there is no separate plans tab' );

		// The plans field must sit after the SMTP title and before the next title,
		// which is what puts it inside the SMTP block.
		$keys       = array_keys( $fields );
		$smtp_index = array_search( 'smtp_title', $keys, true );
		$plans_key  = $p . 'plans';
		$plans_index = array_search( $plans_key, $keys, true );

		$this->assertTrue( false !== $smtp_index, 'the SMTP title exists' );
		$this->assertTrue( false !== $plans_index, 'the plans field exists' );
		$this->assertTrue( $plans_index > $smtp_index, 'plans come after the SMTP title' );

		foreach ( $titles as $key => $block_id ) {
			$index = array_search( $key, $keys, true );
			$this->assertFalse(
				$index > $smtp_index && $index < $plans_index,
				'no other tab starts between SMTP and the plans'
			);
		}
	}

	public function test_plan_cards_are_three_across_on_desktop(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );

		$this->assertMatches( '/\.wcfa-plans\s*\{[^}]*grid-template-columns:\s*repeat\(\s*3\b/', $css, 'desktop shows the three plans side by side' );
		$this->assertMatches( '/@media[^{]*max-width[^{]*\{[\s\S]*\.wcfa-plans\s*\{[^}]*grid-template-columns:\s*1fr/', $css, 'narrow screens fall back to one card per row' );
		$this->assertNotContains( 'grid-template-columns:repeat(2', str_replace( ' ', '', $css ), 'tablet never shows two plans side by side' );
	}

	public function test_delivery_cards_carry_no_scenario_badges(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$options = $fields[ $p . 'mail_delivery' ]['options'];

		$this->assertSameSet( array( 'php', 'smtp' ), array_keys( $options ), 'both delivery modes stay available' );

		foreach ( $options as $value => $option ) {
			$this->assertFalse( isset( $option['badge'] ), 'the ' . $value . ' card has no scenario pill' );
			$this->assertNotContains( 'Scenario', (string) ( $option['badge'] ?? '' ), 'no scenario text is left over' );
		}
	}

	public function test_php_notice_belongs_to_the_php_scenario_only(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$field = $fields[ $p . 'mail_delivery' ];

		// Start from the default scenario, whatever a previous run left behind.
		update_option( $p . 'mail_delivery', 'php' );

		$this->assertNotEmpty( $field['input_warning'] ?? '', 'the native mailer still explains the spam risk' );
		$this->assertSame( 'php', $field['input_warning_when'] ?? '', 'the notice is tied to the WordPress default mode' );

		$html = $this->render_smtp_tab();

		$this->assertContains( 'data-wcfa-warning-when="php"', $html, 'the notice carries the condition into the page' );
		$this->assertContains( 'There is no SMTP authentication', $html, 'the notice renders while the native mailer is selected' );
		$this->assertSame(
			0,
			preg_match( '/admin-layout-input-warning"[^>]*data-wcfa-warning-when="php"[^>]*hidden/', $html ),
			'the notice is visible in the default scenario'
		);

		update_option( $p . 'mail_delivery', 'smtp' );
		$html_smtp = $this->render_smtp_tab();

		$this->assertMatches(
			'/admin-layout-input-warning"[^>]*data-wcfa-warning-when="php"[^>]*hidden/',
			$html_smtp,
			'the server ships the notice already hidden for SMTP'
		);
		$this->assertContains( 'wcfa-choice-card__input', $html_smtp, 'the cards still render in the SMTP scenario' );
	}

	public function test_smtp_scenario_prints_no_stale_notice(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		$html = $this->render_smtp_tab();

		$this->assertSame(
			0,
			preg_match( '/admin-layout-input-warning"(?![^>]*hidden)/', $html ),
			'no visible notice is printed for SMTP'
		);
	}

	public function test_smtp_credentials_pair_two_per_row(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$this->assertSame( 2, $fields[ $p . 'mail_delivery' ]['children_columns'] ?? 0, 'credentials sit two per row' );

		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );

		$this->assertMatches( '/\.admin-layout-joined-grid\s*\{[^}]*grid-template-columns:\s*repeat\(\s*var\(--wcfa-cols/', $css, 'the grid follows the declared column count' );
		$this->assertMatches( '/@media[^{]*max-width[^{]*\{[\s\S]*\.admin-layout-joined-grid\s*\{[^}]*grid-template-columns:\s*1fr/', $css, 'narrow screens stack the credentials' );

		$html = $this->render_smtp_tab();
		$this->assertContains( 'admin-layout-joined-grid', $html, 'the page renders the credential grid' );
	}

	public function test_host_field_drops_the_long_explanation(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		$host = $fields[ $p . 'smtp_host' ];

		$this->assertSame( '', (string) ( $host['block_sub_title'] ?? '' ), 'no verbose description under the host' );
		$this->assertSame( 'smtp.linknacional.com.br', $host['custom_attributes']['placeholder'] ?? '', 'the example moves to the placeholder' );
		$this->assertTrue( ! empty( $host['compact'] ), 'the host renders as a bare input' );

		// The credentials render as inputs only: no label column, no description.
		$html = $this->render_smtp_tab();
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );

		$this->assertNotContains( 'SMTP server address', $html, 'that explanation is gone from the page' );
		// A compact child skips the label/description column entirely.
		$this->assertMatches( '/<div class="admin-layout-joined-child"[^>]*data-wcfa-field="wc_force_auth_otp_smtp_host"[^>]*>\s*<div class="admin-layout-joined-component-bg"/', $html, 'the host child opens straight on the input container' );
	}

	public function test_compact_inputs_keep_the_example_as_placeholder(): void {
		$html = $this->render_smtp_tab();

		// Without the label column the placeholder is the only hint left, so it
		// must reach the page (and carry an accessible name).
		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_host"[^>]*placeholder="smtp\.linknacional\.com\.br"/',
			$html,
			'the host input shows the example address'
		);
		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_user"[^>]*placeholder="usuario@seudominio\.com"/',
			$html,
			'the user input shows the example mailbox'
		);
		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_port"[^>]*placeholder="587"/',
			$html,
			'the port input shows the default port'
		);
		// The position of the label above now provides the accessible name.
		$this->assertNotContains( 'aria-label="host"', $html, 'no redundant aria-label on the host input' );
	}

	public function test_compact_inputs_show_a_label_above_the_field(): void {
		$html = $this->render_smtp_tab();

		// The label sits outside the input, tied to it by `for`.
		foreach ( array( 'host' => 'host', 'user' => 'user', 'password' => 'password', 'port' => 'port' ) as $key => $text ) {
			$this->assertMatches(
				'/<label[^>]*for="wc_force_auth_otp_smtp_' . $key . '"[^>]*>[^<]*' . $text . '[^<]*<\/label>/i',
				$html,
				'the ' . $key . ' input carries a visible label'
			);
		}

		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );

		$this->assertMatches( '/\.admin-layout-joined-label-inline\s*\{[^}]*display:\s*block/', $css, 'the inline label stacks above the input' );
		// Tighter rhythm than the rest of the screen: the credentials are one block.
		$this->assertMatches( '/\.admin-layout-joined-grid\s*\.admin-layout-field-input-wrapper\s*\{[^}]*padding:\s*6px\s+0/', $css, 'the credential rows are packed together' );
		$this->assertMatches( '/\.admin-layout-joined-grid\s*\{[^}]*gap:\s*0\s+16px/', $css, 'columns are closer than the 24px default' );
	}

	/**
	 * Render the settings page with an administrator and return the HTML.
	 */
	private function render_smtp_tab(): string {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		return $html;
	}

	public function test_import_and_test_actions_have_no_captions(): void {
		$page   = new WcForceAuthSettings( 'x', '2' );
		$fields = $page->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;

		foreach ( array( 'smtp_import', 'smtp_test' ) as $key ) {
			$field = $fields[ $p . $key ];

			$this->assertSame( '', (string) ( $field['block_title'] ?? '' ), $key . ' has no label column' );
			$this->assertSame( '', (string) ( $field['block_sub_title'] ?? '' ), $key . ' has no description' );
			$this->assertSame( '', (string) ( $field['input_description'] ?? '' ), $key . ' has no helper text' );
			$this->assertTrue( ! empty( $field['full_width'] ), $key . ' takes the whole row' );
			$this->assertTrue( ! empty( $field['compact'] ), $key . ' renders without the label column' );
		}

		$html = $this->render_smtp_tab();

		$this->assertNotContains( 'Reads a .txt or .csv file', $html, 'the import explanation is gone' );
		$this->assertNotContains( 'Sends a message to the store admin e-mail', $html, 'the test explanation is gone' );
		$this->assertContains( 'Import Cloud SMTP', $html, 'the import button keeps its own label' );
		$this->assertContains( 'Send test', $html, 'the test button keeps its own label' );

		// Each action spans the full row, and the test sits below the import.
		$this->assertMatches( '/<div class="admin-layout-joined-child[^"]*--full"[^>]*data-wcfa-field="wc_force_auth_otp_smtp_import"/', $html, 'the import spans the row' );
		$this->assertMatches( '/<div class="admin-layout-joined-child[^"]*--full"[^>]*data-wcfa-field="wc_force_auth_otp_smtp_test"/', $html, 'the test spans the row' );
		$this->assertTrue(
			strpos( $html, 'wc_force_auth_otp_smtp_import"' ) < strpos( $html, 'wc_force_auth_otp_smtp_test"' ),
			'the test button comes after the import'
		);

		// The import sits above the credential fields, as in the approved design:
		// import first, then host/user/password/port, then the test button.
		$this->assertTrue(
			strpos( $html, 'wc_force_auth_otp_smtp_import"' ) < strpos( $html, 'wc_force_auth_otp_smtp_host"' ),
			'the import button comes before the credential fields'
		);

		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$this->assertMatches( '/\.admin-layout-joined-child--full\s*\{[^}]*grid-column:\s*1\s*\/\s*-1/', $css, 'the full-row child spans every column' );
	}

	public function test_test_email_endpoint_requires_capability(): void {
		$page = new WcForceAuthSettings( 'x', '2' );

		wp_set_current_user( 0 );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_force_auth_test_email' );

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
			$page->ajax_test_email();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );
		unset( $_REQUEST['_ajax_nonce'] );

		$response = (array) json_decode( (string) $output, true );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot send a test email' );
		$this->assertNotEmpty( $response['data']['message'] ?? '', 'the refusal carries a message' );
	}

	public function test_the_admin_test_action_saves_the_form_before_sending(): void {
		$save = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-save-fields.js' );
		$smtp = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'window.wcForceAuthSaveSettings', $save, 'the save routine is reusable' );
		$this->assertContains( 'window.wcForceAuthSaveSettings', $smtp, 'the test action reuses the screen save routine' );
		$this->assertMatches(
			'/\$\(document\)\.on\(\s*\'click\',\s*\'\.wcfa-smtp-test\'[\s\S]*?wcForceAuthSaveSettings\([\s\S]*?runTest\(\)/',
			$smtp,
			'the test button saves the form before calling the test endpoint'
		);
	}

	public function test_the_password_field_looks_filled_when_a_password_is_stored(): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'smtp_password', 'segredo-salvo' );
		$html_with = $this->render_smtp_tab();
		$mask      = str_repeat( '*', 13 );

		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_password"[^>]*placeholder="' . preg_quote( $mask, '/' ) . '"/',
			$html_with,
			'the field shows one asterisk per stored character'
		);
		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_password"[^>]*data-wcfa-password-saved="1"/',
			$html_with,
			'the field is flagged as already filled'
		);
		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_password"[^>]*data-wcfa-password-length="13"/',
			$html_with,
			'the field carries the stored length so the mask can be rebuilt'
		);

		delete_option( $p . 'smtp_password' );
		$html_without = $this->render_smtp_tab();

		$this->assertMatches(
			'/id="wc_force_auth_otp_smtp_password"[^>]*data-wcfa-password-saved="0"/',
			$html_without,
			'without a stored password the field is not marked as filled'
		);
		$this->assertFalse(
			false !== strpos( $html_without, 'placeholder="' . $mask . '"' ),
			'no mask is printed while nothing is stored'
		);

		$ref  = new \ReflectionMethod( new WcForceAuthSettings( 'x', '2' ), 'get_extra_script_data' );
		$ref->setAccessible( true );
		update_option( $p . 'smtp_password', 'abcdef' );
		$data = $ref->invoke( new WcForceAuthSettings( 'x', '2' ) );
		$this->assertSame( 6, (int) ( $data['passwordLength'] ?? -1 ), 'the script learns only how long the stored password is' );
		delete_option( $p . 'smtp_password' );
	}

	public function test_the_password_field_uses_the_light_blue_when_filled_like_state(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );

		$this->assertMatches(
			'/\.admin-layout-input\[data-wcfa-password-saved="1"\]\s*\{[^}]*background[^:]*:\s*#EAF3FB/i',
			$css,
			'the filled-like state paints the input light blue'
		);
	}

	public function test_the_password_mask_toggles_while_editing(): void {
		$smtp = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'data-wcfa-password-saved', $smtp, 'the script toggles the filled-like flag' );
		$this->assertContains( 'data-wcfa-password-length', $smtp, 'the script rebuilds the mask from the stored length' );
		$this->assertContains( 'passwordMask', $smtp, 'the mask is generated by one helper' );
		$this->assertContains( "on('focus'", $smtp, 'focusing the field drops the mask' );
		$this->assertContains( "on('blur'", $smtp, 'leaving an empty field restores the mask' );
		$this->assertContains( "on('input'", $smtp, 'typing or clearing updates the mask' );
		$this->assertContains( 'wcForceAuthSettings.passwordLength', $smtp, 'the script reads the stored length from the screen config' );
	}
}
