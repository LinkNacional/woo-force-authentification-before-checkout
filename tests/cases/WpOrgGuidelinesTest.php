<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * WordPress.org review guidelines that are documentation/packaging basics:
 * readme metadata, external services disclosure, literal text domains and the
 * uninstall cleanup.
 */
class WpOrgGuidelinesTest extends WpTestCase {

	private function plugin_dir(): string {
		return WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout';
	}

	/**
	 * Raw option row, bypassing the default_option filters the plugin adds.
	 *
	 * @param string $name Option name.
	 * @return bool Whether the row exists in wp_options.
	 */
	private function option_row_exists( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s",
				$name
			)
		);
	}

	private function readme(): string {
		return (string) file_get_contents( $this->plugin_dir() . '/readme.txt' );
	}

	public function test_readme_tested_up_to_matches_the_current_wordpress(): void {
		$current = get_bloginfo( 'version' );
		$current = preg_replace( '/-.*$/', '', (string) $current );

		$this->assertMatches(
			'/^Tested up to:\s*' . preg_quote( (string) $current, '/' ) . '\s*$/m',
			$this->readme(),
			'the readme declares the WordPress it was tested against'
		);
	}

	public function test_readme_and_header_agree_on_the_wordpress_floor(): void {
		$readme = $this->readme();

		$this->assertMatches( '/^Requires at least:\s*6\.0\s*$/m', $readme, 'the readme keeps its own floor; WooCommerce enforces its own' );

		$header = (string) file_get_contents( $this->plugin_dir() . '/woo-force-authentification-before-checkout.php' );

		$this->assertMatches( '/Requires at least:\s*6\.0/', $header, 'the plugin header declares the same floor' );
		$this->assertMatches( '/Requires at least:\s*6\.0/', $readme, 'readme and header agree' );
	}

	public function test_readme_discloses_the_external_service(): void {
		$readme = $this->readme();

		$this->assertContains( '== External services ==', $readme, 'the readme has the external services section' );
		$this->assertContains( 'cliente.linknacional.com.br', $readme, 'the checkout host is named' );
		$this->assertContains( 'www.linknacional.com.br/politicas', $readme, 'the terms and privacy link is given' );
		$this->assertContains( 'domain', $readme, 'the data sent is listed' );
	}

	public function test_smtp_copy_uses_a_literal_text_domain(): void {
		$copy = (string) file_get_contents( $this->plugin_dir() . '/Includes/WcForceAuthSmtpCopy.php' );

		$this->assertFalse(
			false !== strpos( $copy, 'self::DOMAIN' ),
			'every translation call uses the literal domain'
		);
		$this->assertContains(
			"'woo-force-authentification-before-checkout'",
			$copy,
			'the literal domain is the plugin slug'
		);
	}

	public function test_no_other_plugin_text_domain_is_translated(): void {
		$settings = (string) file_get_contents( $this->plugin_dir() . '/Includes/WcForceAuthSettings.php' );

		$this->assertFalse(
			(bool) preg_match( "/__\([^)]*'woocommerce'\s*\)/", $settings ),
			'the plugin does not call __() with the WooCommerce text domain'
		);
	}

	public function test_uninstall_removes_the_plugin_options_and_keeps_foreign_ones(): void {
		$uninstall = $this->plugin_dir() . '/uninstall.php';

		$this->assertTrue( is_file( $uninstall ), 'the plugin ships an uninstall script' );

		$contents = (string) file_get_contents( $uninstall );

		$this->assertContains( 'WP_UNINSTALL_PLUGIN', $contents, 'the uninstall script is guarded' );

		$own = array(
			'wc_force_auth_otp_enable_type',
			'wc_force_auth_otp_smtp_password',
			'wc_force_auth_block_smtp_host',
			'wc_force_auth_enable',
			'wc_force_auth_login_page_id',
			'wc_force_auth_login_page_installed',
			WcForceAuthPlanCheckout::token_option( 'store' ),
			WcForceAuthPlanCheckout::watch_option( 'store' ),
			WcForceAuthPlanCheckout::chosen_option( 'store' ),
			WcForceAuthPlanCheckout::KEY_OPTION,
			\Lkn\WcForceAuth\Includes\WcForceAuthMailDetector::CACHE_OPTION,
		);

		foreach ( $own as $name ) {
			update_option( $name, 'x', false );
		}

		$record = 'wc_force_auth_otp_auth_' . md5( 'someone@example.com' );
		update_option( $record, array( 'expires_at' => time() + 60 ), false );

		$foreign = 'wcfa_guidelines_foreign_option';
		update_option( $foreign, 'keep-me', false );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- core guard the uninstall script expects.
			define( 'WP_UNINSTALL_PLUGIN', 'woo-force-authentification-before-checkout/woo-force-authentification-before-checkout.php' );
		}

		include $uninstall;

		foreach ( $own as $name ) {
			$this->assertFalse( $this->option_row_exists( $name ), $name . ' is removed' );
		}

		$this->assertFalse( $this->option_row_exists( $record ), 'the stored code record is removed' );
		$this->assertTrue( $this->option_row_exists( $foreign ), 'a foreign option is untouched' );
		$this->assertSame( 'keep-me', (string) get_option( $foreign ), 'a foreign option keeps its value' );

		delete_option( $foreign );
	}
}
