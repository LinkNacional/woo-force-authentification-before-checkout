<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * While a plan is chosen the chosen card keeps the blue layout and the other
 * cards turn gray with their button locked until the choice is cancelled.
 */
class PlanLockedTest extends WpTestCase {

	public function setUp(): void {
		parent::setUp();

		WcForceAuthPlanCheckout::cancel( 'store' );
		WcForceAuthPlanCheckout::cancel( 'block' );
	}

	private function as_admin(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		$id     = (int) ( $admins[0] ?? 0 );

		wp_set_current_user( $id );

		return $id;
	}

	private function page_html(): string {
		$this->as_admin();

		$page = new WcForceAuthSettings( 'x', '2' );

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		wp_set_current_user( 0 );

		return $html;
	}

	/**
	 * Cards found in the rendered page: list of class + inner markup.
	 *
	 * @param string $html Page markup.
	 * @return array<int,array{class:string,inner:string}>
	 */
	private function cards( string $html ): array {
		preg_match_all(
			'/<div class="(wcfa-plan(?:\s[^"]*)?)">(.*?)<\/button>\s*<\/div>/s',
			$html,
			$matches,
			PREG_SET_ORDER
		);

		return array_map(
			static function ( $match ) {
				return array(
					'class' => $match[1],
					'inner' => $match[2],
				);
			},
			$matches
		);
	}

	public function test_chosen_card_keeps_blue_and_other_cards_are_gray_and_locked(): void {
		WcForceAuthPlanCheckout::validate_email( 'store', '110095', 'www.site1.com.br', 'wcfa-locked-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$cards = $this->cards( $this->page_html() );

		$this->assertSame( 3, count( $cards ), 'three cards are rendered' );

		$chosen = array_values( array_filter( $cards, static fn( $c ) => false !== strpos( $c['class'], 'wcfa-plan--chosen' ) ) );
		$locked = array_values( array_filter( $cards, static fn( $c ) => false !== strpos( $c['class'], 'wcfa-plan--locked' ) ) );

		$this->assertSame( 1, count( $chosen ), 'exactly one card is the chosen one' );
		$this->assertSame( 2, count( $locked ), 'the other two cards are locked' );
		$this->assertFalse( false !== strpos( $chosen[0]['class'], 'wcfa-plan--locked' ), 'the chosen card is never locked' );
		$this->assertTrue(
			(bool) preg_match( '/<button[^>]*data-wcfa-plan-cta[^>]*\bdisabled\b/', $chosen[0]['inner'] ),
			'the chosen card button is locked too'
		);
		$this->assertContains( 'Active plan', $chosen[0]['inner'], 'the chosen card button carries its own active label' );
		$this->assertNotContains( 'Choose plan', $chosen[0]['inner'], 'the chosen card no longer offers Choose plan' );
		$this->assertNotContains( 'Chosen plan', $chosen[0]['inner'], 'the chosen card button does not echo the bar above' );

		foreach ( $locked as $card ) {
			$this->assertTrue(
				(bool) preg_match( '/<button[^>]*data-wcfa-plan-cta[^>]*\bdisabled\b/', $card['inner'] ),
				'the locked card button is disabled'
			);
		}
	}

	public function test_without_a_chosen_plan_every_card_stays_open(): void {
		$cards = $this->cards( $this->page_html() );

		$this->assertSame( 3, count( $cards ), 'three cards are rendered' );

		foreach ( $cards as $card ) {
			$this->assertFalse( false !== strpos( $card['class'], 'wcfa-plan--locked' ), 'no card is locked without a choice' );
			$this->assertFalse( false !== strpos( $card['class'], 'wcfa-plan--chosen' ), 'no card is marked without a choice' );
			$this->assertFalse(
				(bool) preg_match( '/<button[^>]*data-wcfa-plan-cta[^>]*\bdisabled\b/', $card['inner'] ),
				'the buttons stay enabled without a choice'
			);
		}
	}

	public function test_styles_paint_the_chosen_card_blue_and_the_locked_cards_gray(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertMatches(
			'/\.wcfa-plan--chosen\s*\{[^}]*background:\s*#0368BC/is',
			$admin,
			'admin chosen card has the blue background'
		);
		$this->assertMatches(
			'/\.wcfa-plan--locked\s*\{[^}]*background:\s*#F7F9FC/is',
			$admin,
			'admin locked card has the gray background'
		);
		$this->assertMatches(
			'/\.wcfa-plan--locked[^{]*\{[^}]*cursor:\s*not-allowed/is',
			$admin,
			'admin locked button reads as unavailable'
		);
		$this->assertMatches(
			'/\.wcfa-plan__cta:disabled[^{]*\{[^}]*cursor:\s*not-allowed/is',
			$admin,
			'admin disabled buttons do not show a pointer cursor'
		);
		$this->assertMatches(
			'/\.wcfa-plan--chosen \.wcfa-plan__cta[^{]*\{[^}]*cursor:\s*not-allowed/is',
			$admin,
			'admin chosen card button does not look clickable'
		);
		$this->assertMatches(
			'/\.wcfa-block-smtp__plan-cta:disabled[^{]*\{[^}]*cursor:\s*not-allowed/is',
			$block,
			'block disabled buttons do not show a pointer cursor'
		);
		$this->assertContains( '.wcfa-plan--chosen', $block, 'block chosen card has styles' );
		$this->assertContains( '.wcfa-plan--locked', $block, 'block locked card has styles' );
		$this->assertContains(
			'.wcfa-block-smtp__plan.is-featured.wcfa-plan--locked',
			$block,
			'the featured middle card also locks'
		);
	}

	public function test_the_admin_stylesheet_is_cache_busted_by_the_file_mtime(): void {
		wp_set_current_user( 1 );
		$settings = new WcForceAuthSettings( 'woo-force', '1.7.0' );
		$settings->enqueue_assets();

		$registered = wp_styles()->registered;

		$this->assertTrue( isset( $registered['wc-force-auth-admin-settings'] ), 'the settings stylesheet is enqueued' );

		$file = WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css';

		$this->assertSame(
			(string) filemtime( $file ),
			(string) $registered['wc-force-auth-admin-settings']->ver,
			'the stylesheet version follows the file, so a new build is never served from cache'
		);
	}

	public function test_scripts_toggle_the_lock_with_the_choice(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'wcfa-plan--locked', $admin, 'admin script locks the other cards' );
		$this->assertContains( "prop('disabled'", $admin, 'admin script disables the locked buttons' );
		$this->assertContains( 'wcfa-plan--locked', $block, 'block script locks the other cards' );
		$this->assertContains( 'disabled:', $block, 'block script disables the locked buttons' );
	}
}
