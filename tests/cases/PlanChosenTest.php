<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The plan chosen by the customer: the purchase start marks an option per
 * surface, the card stays marked, and a cancel control lets them pick another
 * plan. The checkout form opens in a new tab again.
 */
class PlanChosenTest extends WpTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( method_exists( WcForceAuthPlanCheckout::class, 'cancel' ) ) {
			WcForceAuthPlanCheckout::cancel( 'store' );
			WcForceAuthPlanCheckout::cancel( 'block' );
		}
	}

	/**
	 * Invoke an AJAX callback and decode what it printed.
	 *
	 * @param callable $callback Callback.
	 * @return array<string,mixed>
	 */
	private function invoke_ajax( callable $callback ): array {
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
			$callback();
		} catch ( WpdfExitSignal $e ) {
			// Expected termination.
		}
		$output = ob_get_clean();

		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );

		return (array) json_decode( (string) $output, true );
	}

	private function issue( string $scope, string $pid ): array {
		$email = 'wcfa-chosen-' . uniqid() . '@wpengine.local';

		return WcForceAuthPlanCheckout::validate_email( $scope, $pid, 'www.site1.com.br', $email, 'Ana', 'Silva', 'BR' );
	}

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	public function test_starting_the_purchase_marks_the_chosen_plan_per_surface(): void {
		$this->assertTrue(
			method_exists( WcForceAuthPlanCheckout::class, 'chosen' ),
			'the flow exposes the chosen plan'
		);
		$this->assertTrue(
			method_exists( WcForceAuthPlanCheckout::class, 'chosen_option' ),
			'the flow exposes the chosen option name'
		);

		$result = $this->issue( 'store', '51920' );

		$this->assertTrue( ! empty( $result['success'] ), 'the purchase starts' );

		$chosen = WcForceAuthPlanCheckout::chosen( 'store' );

		$this->assertSame( '51920', (string) ( $chosen['product_id'] ?? '' ), 'the store remembers the chosen product id' );
		$this->assertSame( 192, (int) ( $chosen['pid'] ?? 0 ), 'the store remembers the plan pid' );
		$this->assertSame( 'Starter SMTP 50k', (string) ( $chosen['name'] ?? '' ), 'the store remembers the plan name' );
		$this->assertSame( array(), WcForceAuthPlanCheckout::chosen( 'block' ), 'the block surface stays untouched' );

		$this->issue( 'block', '110095' );

		$this->assertSame( '110095', (string) ( WcForceAuthPlanCheckout::chosen( 'block' )['product_id'] ?? '' ), 'the block remembers its own plan' );
		$this->assertSame( '51920', (string) ( WcForceAuthPlanCheckout::chosen( 'store' )['product_id'] ?? '' ), 'the store choice is preserved' );
		$this->assertTrue(
			WcForceAuthPlanCheckout::chosen_option( 'store' ) !== WcForceAuthPlanCheckout::chosen_option( 'block' ),
			'each surface owns its chosen option'
		);
	}

	public function test_cancelling_the_plan_clears_the_choice(): void {
		$this->assertTrue(
			method_exists( WcForceAuthPlanCheckout::class, 'cancel' ),
			'the flow exposes the cancel method'
		);

		$this->issue( 'store', '120093' );

		$this->assertSame( '120093', (string) ( WcForceAuthPlanCheckout::chosen( 'store' )['product_id'] ?? '' ), 'a plan is chosen' );

		$cancelled = WcForceAuthPlanCheckout::cancel( 'store' );

		$this->assertTrue( ! empty( $cancelled['success'] ), 'cancel succeeds' );
		$this->assertSame( array(), WcForceAuthPlanCheckout::chosen( 'store' ), 'the choice is cleared' );
		$this->assertFalse( is_array( get_option( WcForceAuthPlanCheckout::chosen_option( 'store' ) ) ), 'the option is removed' );
	}

	public function test_cancel_requires_an_authorized_user_and_nonce(): void {
		$this->assertTrue(
			defined( 'Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout::AJAX_CANCEL' ),
			'the flow exposes the cancel action'
		);

		wp_set_current_user( 0 );
		$_POST                   = array( 'scope' => 'store' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( WcForceAuthPlanCheckout::AJAX_CANCEL );

		$response = $this->invoke_ajax(
			static function () {
				( new WcForceAuthPlanCheckout() )->ajax_cancel();
			}
		);

		$_POST = array();
		unset( $_REQUEST['_ajax_nonce'] );

		$this->assertFalse( ! empty( $response['success'] ), 'a logged-out visitor cannot cancel the plan' );
	}

	public function test_script_data_carries_the_chosen_plan_and_the_cancel_action(): void {
		$this->issue( 'store', '51920' );

		$data = WcForceAuthPlanCheckout::script_data( 'store' );

		$this->assertSame( '51920', (string) ( $data['chosen']['product_id'] ?? '' ), 'the script knows the chosen plan' );
		$this->assertSame( WcForceAuthPlanCheckout::AJAX_CANCEL, $data['cancelAction'] ?? '', 'the script knows the cancel action' );
		$this->assertNotEmpty( $data['cancelNonce'] ?? '', 'the cancel request carries a nonce' );
		$this->assertNotEmpty( $data['i18n']['cancelPlan'] ?? '', 'the cancel control has a label' );
	}

	public function test_admin_marks_the_chosen_card_and_offers_the_cancel_control(): void {
		$this->as_admin();

		$this->issue( 'store', '110095' );

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$this->assertContains( 'wcfa-plan--chosen', $html, 'the chosen card is marked' );
		$this->assertContains( 'data-wcfa-plan-chosen', $html, 'the cards block has the chosen state holder' );
		$this->assertContains( 'data-wcfa-plan-cancel', $html, 'the cancel control sits above the cards' );
		$this->assertTrue(
			strpos( $html, 'data-wcfa-plan-cancel' ) < strpos( $html, 'class="wcfa-plans"' ),
			'the cancel control comes before the cards'
		);
	}

	public function test_the_cards_are_unmarked_when_no_plan_is_chosen(): void {
		$this->as_admin();

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		$this->assertFalse( false !== strpos( $html, 'wcfa-plan--chosen' ), 'no card is marked without a choice' );
		$this->assertMatches( '/data-wcfa-plan-chosen[^>]*hidden/', $html, 'the cancel bar starts hidden' );
	}

	public function test_both_scripts_open_the_checkout_in_a_new_tab_and_handle_cancel(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		foreach ( array( 'admin' => $admin, 'block' => $block ) as $name => $js ) {
			$this->assertTrue(
				false !== strpos( $js, 'wcfaPlanCheckout' ),
				$name . ' targets the checkout tab'
			);
			$this->assertTrue(
				(bool) preg_match( '/window\.open\(\s*[\'"]{2}\s*,\s*[\'"]wcfaPlanCheckout[\'"]\s*\)/', $js ),
				$name . ' opens the new tab on the click'
			);
			$this->assertContains( 'cancelAction', $js, $name . ' reads the cancel action' );
			$this->assertContains( 'cancelNonce', $js, $name . ' reads the cancel nonce' );
			$this->assertContains( 'wcfa-plan--chosen', $js, $name . ' marks the chosen card' );
			$this->assertContains( 'data-wcfa-plan-cancel', $js, $name . ' wires the cancel control' );
		}
	}
}
