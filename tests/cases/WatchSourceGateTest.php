<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * The post-checkout watch (webhook listener) belongs to the Cloud SMTP origin only.
 * With an external SMTP the credentials are typed by the store itself and there
 * is nothing to wait for.
 */
class WatchSourceGateTest extends WpTestCase {

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	public function test_start_watch_is_refused_when_the_source_is_external(): void {
		$this->as_admin();

		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'external' );
		delete_option( WcForceAuthPlanCheckout::chosen_option( 'store' ) );

		$started = WcForceAuthPlanCheckout::start_watch( 'store', 'store' );

		$this->assertFalse( ! empty( $started['active'] ), 'an external SMTP never starts the watch' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'store' ) ) ), 'no watch flag is written' );
	}

	public function test_start_watch_runs_when_the_source_is_cloud(): void {
		$this->as_admin();

		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'cloud' );

		$started = WcForceAuthPlanCheckout::start_watch( 'store', 'store' );

		$this->assertTrue( ! empty( $started['active'] ), 'a cloud plan starts the watch' );
		$this->assertTrue( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'store' ) ) ), 'the flag is written' );
	}

	public function test_watch_state_drops_a_flag_left_by_a_non_cloud_source(): void {
		$this->as_admin();

		$prefix = WcForceAuthBlockSmtp::OPTION_PREFIX;

		update_option( $prefix . 'smtp_source', 'cloud' );
		WcForceAuthPlanCheckout::start_watch( 'block', '55' );

		update_option( $prefix . 'smtp_source', 'external' );
		delete_option( WcForceAuthPlanCheckout::chosen_option( 'block' ) );

		$state = WcForceAuthPlanCheckout::watch_state( 'block', '55' );

		$this->assertFalse( ! empty( $state['active'] ), 'the poll is off once the source is external' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::watch_option( 'block' ) ) ), 'the stale flag is dropped' );
	}

	public function test_the_flow_config_tells_the_scripts_the_smtp_source(): void {
		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'cloud' );

		$store = WcForceAuthPlanCheckout::script_data( 'store' );
		$this->assertSame( 'cloud', (string) ( $store['source'] ?? '' ), 'the store config carries its source' );

		update_option( WcForceAuthBlockSmtp::OPTION_PREFIX . 'smtp_source', 'external' );

		$block = WcForceAuthPlanCheckout::script_data( 'block' );
		$this->assertSame( 'external', (string) ( $block['source'] ?? '' ), 'the block config carries its own source' );
	}

	public function test_both_scripts_only_watch_the_cloud_source(): void {
		foreach ( array( 'Admin/js/wc-force-auth-admin-smtp.js', 'Admin/js/wc-force-auth-block-panel.js' ) as $path ) {
			$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/' . $path );

			$this->assertMatches( "/'cloud'/", $js, $path . ' knows the cloud source' );
			$this->assertMatches( '/source[\s\S]{0,120}cloud|cloud[\s\S]{0,120}source/', $js, $path . ' gates the watch on the source' );
		}
	}

	public function test_a_chosen_plan_authorizes_the_watch_before_the_source_is_saved(): void {
		$this->as_admin();

		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'external' );
		update_option( WcForceAuthPlanCheckout::chosen_option( 'store' ), array( 'product_id' => '120093' ), false );

		$started = WcForceAuthPlanCheckout::start_watch( 'store', 'store' );

		$this->assertTrue( ! empty( $started['active'] ), 'a Cloud SMTP purchase attempt is enough to wait for the webhook' );
	}
}
