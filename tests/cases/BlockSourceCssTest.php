<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use WcfaTests\Lib\WpTestCase;

/**
 * The SMTP source block and the external SMTP notice share the card look of
 * the rest of the delivery dialog.
 */
class BlockSourceCssTest extends WpTestCase {

	public function test_the_source_block_is_a_styled_card(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__source\s*\{[^}]*padding:/', $css, 'the source block has its own padding' );
		$this->assertMatches( '/\.wcfa-block-smtp__source\s*\{[^}]*border:\s*1px solid/', $css, 'the source block has a card border' );
		$this->assertMatches( '/\.wcfa-block-smtp__source\s*\{[^}]*border-radius:/', $css, 'the source block has rounded corners' );
	}

	public function test_the_source_options_look_selectable(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__source-option\s*\{[^}]*cursor:\s*pointer/', $css, 'the option rows are clickable' );
		$this->assertMatches( '/\.wcfa-block-smtp__source-option\.is-selected\s*\{/', $css, 'the selected option is highlighted' );
	}

	public function test_the_external_notice_is_not_nested_in_the_source_card(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertFalse(
			(bool) preg_match( '/wcfa-block-smtp__source-option-desc[\s\S]{0,400}wcfa-block-smtp__foreign/', $js ),
			'the notice leaves the source card, like the PHP warning'
		);
	}

	public function test_the_external_notice_is_its_own_card_like_the_php_warning(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );
		$js  = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches( '/\.wcfa-block-smtp__foreign\s*\{[^}]*border-left:\s*3px solid #172b45/', $css, 'the external notice uses the same dark accent as the PHP warning' );
		$this->assertMatches( '/\.wcfa-block-smtp__foreign\s*\{[^}]*background:\s*#f7f7f7/', $css, 'the external notice uses the same card background' );
		$this->assertMatches( '/\.wcfa-block-smtp__foreign\s*\{[^}]*margin:\s*0 0 14px/', $css, 'the external notice keeps the card gap below' );

		$this->assertContains( 'isSmtp && foreignActive && ! isCloud &&', $js, 'the notice is a top-level card, not nested in the source card' );
	}
}
