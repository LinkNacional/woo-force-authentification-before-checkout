<?php
/**
 * OTP email — initial block content for the WooCommerce block email editor.
 *
 * This is the block markup the editor starts with. The dynamic part (code,
 * messages, instructions) is the plugin's content template and is injected in
 * the WooCommerce content block below.
 *
 * @package Lkn\WcForceAuth
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to the including method, not globals.
// phpcs:disable Squiz.PHP.EmbeddedPhp.ContentBeforeOpen, Squiz.PHP.EmbeddedPhp.ContentAfterEnd -- Block markup output.

$wcfa_placeholder = class_exists( '\Automattic\WooCommerce\Internal\EmailEditor\BlockEmailRenderer' )
	? \Automattic\WooCommerce\Internal\EmailEditor\BlockEmailRenderer::WOO_EMAIL_CONTENT_PLACEHOLDER
	: '##WOO_CONTENT##';
?>
<!-- wp:woocommerce/email-content {"lock":{"move":false,"remove":true}} -->
<div class="wp-block-woocommerce-email-content"> <?php echo esc_html( $wcfa_placeholder ); ?> </div>
<!-- /wp:woocommerce/email-content -->
