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

	public function test_the_external_notice_sits_inside_the_source_card(): void {
		$css = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches( '/\.wcfa-block-smtp__foreign\s*\{[^}]*margin-top:/', $css, 'the notice keeps a gap from the options above' );
	}
}
