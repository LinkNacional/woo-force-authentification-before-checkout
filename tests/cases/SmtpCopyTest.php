<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpCopy;
use WcfaTests\Lib\WpTestCase;

/**
 * The SMTP copy is the same wherever it is shown.
 *
 * The same delivery settings appear on the plugin's own screen and inside the
 * "LKN Forms" block editor. One surface may show more than the other, but a
 * text that exists in both says the same thing: the two read a single source,
 * so a fix can never land on one side only.
 */
class SmtpCopyTest extends WpTestCase {

	/**
	 * The delivery field of the plugin's own screen.
	 *
	 * @return array<string,mixed>
	 */
	private function admin_delivery_field(): array {
		$fields = ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();
		$key    = WcForceAuthOtp::OPTION_PREFIX . 'mail_delivery';

		$this->assertArrayHasKey( $key, $fields, 'the delivery field exists on the plugin screen' );

		return (array) $fields[ $key ];
	}

	/**
	 * The plans field of the plugin's own screen.
	 *
	 * @return array<string,mixed>
	 */
	private function admin_plans_field(): array {
		$fields = ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();
		$key    = WcForceAuthOtp::OPTION_PREFIX . 'plans';

		$this->assertArrayHasKey( $key, $fields, 'the plans field exists on the plugin screen' );

		return (array) $fields[ $key ];
	}

	/**
	 * The strings the block editor receives.
	 *
	 * @return array<string,string>
	 */
	private function block_copy(): array {
		$payload = WcForceAuthBlockSmtp::payload();

		$this->assertArrayHasKey( 'i18n', $payload, 'the block payload carries its texts' );

		return (array) $payload['i18n'];
	}


	/**
	 * Render the settings page with an administrator and return the HTML.
	 *
	 * @return string
	 */
	private function render_settings_page(): string {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 0 ) );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		return $html;
	}

	public function test_delivery_choice_reads_the_same_copy_on_both_surfaces(): void {
		$admin  = $this->admin_delivery_field();
		$block  = $this->block_copy();

		$this->assertSame( $admin['block_title'], $block['deliveryTitle'], 'the delivery heading is the same' );
		$this->assertSame( $admin['block_sub_title'], $block['deliveryDesc'], 'the delivery explanation is the same' );
		$this->assertSame( $admin['options']['php']['label'], $block['phpLabel'], 'the native mailer label is the same' );
		$this->assertSame( $admin['options']['php']['desc'], $block['phpDesc'], 'the native mailer description is the same' );
		$this->assertSame( $admin['options']['smtp']['label'], $block['smtpLabel'], 'the SMTP label is the same' );
		$this->assertSame( $admin['options']['smtp']['desc'], $block['smtpDesc'], 'the SMTP description is the same' );
	}

	public function test_plan_section_reads_the_same_copy_on_both_surfaces(): void {
		$admin = $this->admin_plans_field();
		$block = $this->block_copy();

		$this->assertSame( $admin['block_title'], $block['plansTitle'], 'the plans heading is the same' );
		$this->assertSame( $admin['block_sub_title'], $block['plansSub'], 'the plans dns note is the same' );
		$this->assertSame( WcForceAuthSmtpCopy::plans_sub(), (string) $admin['block_sub_title'], 'the plans header carries the dns note' );
		$this->assertSame( WcForceAuthSmtpCopy::plans_desc(), $block['plansDesc'], 'the plans explanation stays the same' );
	}

	public function test_password_and_test_copy_read_the_same_source(): void {
		$fields = ( new WcForceAuthSettings( 'x', '2' ) )->get_fields();
		$p      = WcForceAuthOtp::OPTION_PREFIX;
		$block  = $this->block_copy();

		$this->assertSame(
			WcForceAuthSmtpCopy::password_hint(),
			$block['passwordKept'],
			'the password hint is the same on both surfaces'
		);
		$this->assertSame(
			WcForceAuthSmtpCopy::password_hint(),
			$fields[ $p . 'smtp_password' ]['input_description'],
			'the plugin screen uses the shared password hint'
		);
		$this->assertSame(
			WcForceAuthSmtpCopy::test_label(),
			$fields[ $p . 'smtp_test' ]['label'],
			'the test action label is the same'
		);
		$this->assertSame( WcForceAuthSmtpCopy::test_label(), $block['test'], 'the block test label is the same' );
	}

	public function test_the_php_warning_says_the_same_thing_on_both_surfaces(): void {
		$admin = $this->admin_delivery_field();
		$block = $this->block_copy();

		// The plugin screen renders markup; the block draws elements. Both must
		// carry the same heading and the same body.
		$this->assertContains( WcForceAuthSmtpCopy::warning_title(), (string) $admin['input_warning'], 'the screen shows the shared heading' );
		$this->assertContains( WcForceAuthSmtpCopy::warning_text(), (string) $admin['input_warning'], 'the screen shows the shared body' );

		$this->assertSame( WcForceAuthSmtpCopy::warning_title(), $block['warningTitle'], 'the block shows the shared heading' );
		$this->assertSame( WcForceAuthSmtpCopy::warning_text(), $block['warning'], 'the block shows the shared body' );
	}

	public function test_no_surface_carries_its_own_duplicate_sentence(): void {
		// The sentences that had drifted apart must be gone from both files: if a
		// copy comes back inline, the next fix will land on one side only.
		$settings = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthSettings.php' );
		$block    = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthBlockSmtp.php' );

		foreach ( array(
			'Set how WordPress delivers the e-mails of this page.',
			'How WordPress delivers your form messages today.',
			'Authenticated SMTP plans',
			'Pick the monthly volume. The purchase happens on the Link Nacional checkout.',
			'Choose how WordPress delivers your e-mails.',
			'Every plan includes an authenticated domain with SPF, DKIM and DMARC, plus delivery reports.',
			'Leave it empty to keep the saved password.',
		) as $drifted ) {
			$this->assertNotContains( $drifted, $settings, 'the plugin screen carries no inline copy of: ' . $drifted );
			$this->assertNotContains( $drifted, $block, 'the block carries no inline copy of: ' . $drifted );
		}
	}

	public function test_the_provider_is_the_only_place_the_plans_wording_lives(): void {
		$source = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Includes/WcForceAuthSettings.php' );

		// The plan cards themselves keep reading the provider for their labels.
		$this->assertContains( 'WcForceAuthSmtpCopy::choose_plan()', $source, 'the plan action label comes from the provider' );
	}

	public function test_plan_badges_keep_the_same_casing_on_both_surfaces(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		// The plugin screen shows "Starter SMTP 50k"; the block used to shout it in caps.
		$this->assertMatches(
			'/\\.wcfa-block-smtp__plan-badge\\s*\\{[^}]*\\}/',
			$css,
			'the block badge has its own rule'
		);
		$badge_rule = '';
		if ( preg_match( '/\.wcfa-block-smtp__plan-badge\s*\{([^}]*)\}/', $css, $m ) ) {
			$badge_rule = $m[1];
		}

		$this->assertTrue( '' !== $badge_rule, 'the badge rule was found' );
		$this->assertNotContains( 'text-transform', $badge_rule, 'the block badge does not change the casing the provider gives' );
	}

	public function test_the_shared_subtitle_is_printed_once_on_the_plugin_screen(): void {
		$html = $this->render_settings_page();

		// The layout has two text slots (the label column and the block header).
		// Both reading the same shared sentence printed it twice on one screen.
		$this->assertSame(
			2,
			substr_count( $html, WcForceAuthSmtpCopy::delivery_desc() ),
			'the delivery explanation shows in the label column and in the card header'
		);
		$this->assertGreaterThan( 1, substr_count( $html, WcForceAuthSmtpCopy::source_desc() ), 'source_desc repeats in the card header' );
		$this->assertSame(
			1,
			substr_count( $html, WcForceAuthSmtpCopy::cloud_source_desc() ),
			'the cloud option sentence stays on the option, not on the block'
		);
		$this->assertSame(
			1,
			substr_count( $html, WcForceAuthSmtpCopy::cloud_block_desc() ),
			'the cloud block describes the credentials in its own words'
		);
		$this->assertSame(
			1,
			substr_count( $html, WcForceAuthSmtpCopy::cloud_block_sub() ),
			'the cloud card header carries its own subtitle'
		);
		$this->assertSame(
			1,
			substr_count( $html, WcForceAuthSmtpCopy::plans_desc() ),
			'the shared plans explanation appears once on the screen'
		);
		$this->assertSame(
			1,
			substr_count( $html, WcForceAuthSmtpCopy::plans_sub() ),
			'the plans card header carries the dns note'
		);
	}

	public function test_the_cloud_sentences_never_ask_to_buy(): void {
		foreach ( array( 'cloud_source_desc', 'cloud_block_desc', 'cloud_block_sub' ) as $copy ) {
			$text = strtolower( WcForceAuthSmtpCopy::$copy() );

			$this->assertNotContains( 'buy', $text, $copy . ' does not ask to buy' );
			$this->assertNotContains( 'purchase', $text, $copy . ' does not mention a purchase' );
		}
	}

	public function test_the_plans_note_explains_the_redirect_after_the_form(): void {
		$note = strtolower( WcForceAuthSmtpCopy::plans_note() );

		$this->assertNotContains( 'prices are defined', $note, 'the footnote no longer talks about who defines the prices' );
		$this->assertContains( 'checkout', $note, 'the footnote names the Link Nacional checkout' );
		$this->assertContains( 'redirect', $note, 'the footnote says the customer is redirected' );
		$this->assertContains( 'form', $note, 'the footnote says the form comes first' );
	}

	public function test_the_plans_sub_warns_that_spam_is_not_allowed(): void {
		$sub = strtolower( WcForceAuthSmtpCopy::plans_sub() );

		$this->assertContains( 'dns manager', $sub, 'the header note still explains the dns step' );
		$this->assertContains( 'spam', $sub, 'the header note warns about spam' );
		$this->assertContains( 'not allowed', $sub, 'the warning says spam is not allowed' );
	}
}
