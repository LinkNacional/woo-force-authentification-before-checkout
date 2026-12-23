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

	public function test_the_cards_stay_standard_even_with_a_chosen_plan(): void {
		WcForceAuthPlanCheckout::validate_email( 'store', '110095', 'www.site1.com.br', 'wcfa-locked-' . uniqid() . '@wpengine.local', 'Ana', 'Silva', 'BR' );

		$cards = $this->cards( $this->page_html() );

		$this->assertSame( 3, count( $cards ), 'three cards are rendered' );

		foreach ( $cards as $card ) {
			$this->assertFalse( false !== strpos( $card['class'], 'wcfa-plan--locked' ), 'no card is locked by a choice' );
			$this->assertFalse( false !== strpos( $card['class'], 'wcfa-plan--chosen' ), 'no card is repainted by a choice' );
			$this->assertFalse(
				(bool) preg_match( '/<button[^>]*data-wcfa-plan-cta[^>]*\bdisabled\b/', $card['inner'] ),
				'the card buttons stay enabled with a chosen plan'
			);
			$this->assertContains( 'Choose plan', $card['inner'], 'every card still offers Choose plan' );
			$this->assertNotContains( 'Active plan', $card['inner'], 'the Active plan label is gone' );
		}

		$featured = array_values( array_filter( $cards, static fn( $c ) => false !== strpos( $c['class'], 'wcfa-plan--featured' ) ) );

		$this->assertSame( 1, count( $featured ), 'only the default middle card stays featured' );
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

	public function test_styles_no_longer_paint_chosen_or_locked_cards(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-admin-settings.css' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/css/wc-force-auth-block-panel.css' );

		$this->assertNotContains( '.wcfa-plan--chosen', $admin, 'the admin chosen paint is gone' );
		$this->assertNotContains( '.wcfa-plan--locked', $admin, 'the admin locked paint is gone' );
		$this->assertNotContains( 'wcfa-plan--chosen', $block, 'the block chosen paint is gone' );
		$this->assertNotContains( 'wcfa-plan--locked', $block, 'the block locked paint is gone' );
		$this->assertMatches( '/\.wcfa-plan--featured\s*\{[^}]*background:\s*#0368BC/is', $admin, 'the featured middle card keeps the blue background' );
	}

	public function test_scripts_no_longer_mark_or_lock_the_cards(): void {
		$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-smtp.js' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-block-panel.js' );

		$this->assertNotContains( 'wcfa-plan--locked', $admin, 'admin script no longer locks the other cards' );
		$this->assertNotContains( 'wcfa-plan--chosen', $admin, 'admin script no longer marks a chosen card' );
		$this->assertNotContains( 'wcfa-plan--locked', $block, 'block script no longer locks the other cards' );
		$this->assertNotContains( 'wcfa-plan--chosen', $block, 'block script no longer marks a chosen card' );
	}
}
