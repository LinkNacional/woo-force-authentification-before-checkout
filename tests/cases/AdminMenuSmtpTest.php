<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Admin\WcForceAuthMenu;
use Lkn\WcForceAuth\Includes\WcForceAuthCheckoutSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthRedirectSettings;
use Lkn\WcForceAuth\Includes\WcForceAuthSettings;
use WcfaTests\Lib\WpTestCase;

/**
 * The "Authentication" sidebar menu offers an "SMTP" entry that lands on the
 * OTP screen already on the Authenticated SMTP tab.
 */
class AdminMenuSmtpTest extends WpTestCase {

	/**
	 * Register the plugin menu and return its submenu items, restoring the
	 * global menu state afterwards so the test leaves nothing behind.
	 *
	 * @return array<int,array<int,string>>
	 */
	private function submenu_items(): array {
		global $menu, $submenu, $_registered_pages, $_parent_pages;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$menu_backup    = $menu;
		$submenu_backup = $submenu;
		$pages_backup   = $_registered_pages;
		$parents_backup = $_parent_pages;

		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 1 ) );

		$instance = new WcForceAuthMenu(
			new WcForceAuthCheckoutSettings( 'x', '2' ),
			new WcForceAuthSettings( 'x', '2' ),
			new WcForceAuthRedirectSettings( 'x', '2' )
		);
		$instance->register();

		$items = isset( $submenu[ WcForceAuthCheckoutSettings::PAGE_SLUG ] ) ? $submenu[ WcForceAuthCheckoutSettings::PAGE_SLUG ] : array();

		$menu    = $menu_backup;
		$submenu = $submenu_backup;
		$_registered_pages = $pages_backup;
		$_parent_pages     = $parents_backup;
		wp_set_current_user( 0 );

		return (array) $items;
	}

	/**
	 * Find the submenu item whose slug points at the SMTP tab.
	 *
	 * @param array<int,array<int,string>> $items Submenu items.
	 * @return array<int,string>|null
	 */
	private function smtp_item( array $items ): ?array {
		foreach ( $items as $item ) {
			$slug = (string) ( $item[2] ?? '' );

			if ( 0 === strpos( $slug, WcForceAuthSettings::PAGE_SLUG . '&' ) && false !== strpos( $slug, 'wcfa_tab=smtp' ) ) {
				return $item;
			}
		}

		return null;
	}

	public function test_the_menu_has_an_smtp_entry_pointing_at_the_smtp_tab(): void {
		$items = $this->submenu_items();
		$item  = $this->smtp_item( $items );

		$this->assertTrue( null !== $item, 'the Authentication menu offers an SMTP entry' );

		if ( null === $item ) {
			return;
		}

		$this->assertSame( 'SMTP', (string) $item[0], 'the menu label is SMTP' );
		$this->assertSame( 'manage_woocommerce', (string) $item[1], 'the entry keeps the menu capability' );
		$this->assertContains( 'wcfa_tab=smtp', (string) $item[2], 'the entry asks the page script for the SMTP tab' );
		$this->assertNotEmpty( (string) $item[3], 'the entry has a page title' );
	}

	public function test_the_smtp_tab_exists_on_the_otp_screen(): void {
		$blocks = array();

		foreach ( ( new WcForceAuthSettings( 'x', '2' ) )->get_fields() as $field ) {
			if ( 'title' === ( $field['type'] ?? '' ) && ! empty( $field['block_id'] ) ) {
				$blocks[] = (string) $field['block_id'];
			}
		}

		$this->assertContains( 'smtp', implode( ',', $blocks ), 'the OTP screen has an smtp tab block for the menu to target' );
	}

	public function test_the_tab_script_reads_the_requested_tab_parameter(): void {
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/Admin/js/wc-force-auth-admin-tabs.js' );

		$this->assertContains( "params.get('wcfa_tab')", $js, 'the tab script honours the wcfa_tab parameter' );
		$this->assertContains( '#nav-', $js, 'the tab script finds the tab by its nav id' );
	}

	public function test_the_smtp_entry_is_the_active_one_on_the_smtp_tab(): void {
		$instance = new \Lkn\WcForceAuth\Admin\WcForceAuthMenu(
			new \Lkn\WcForceAuth\Includes\WcForceAuthCheckoutSettings( 'x', '2' ),
			new WcForceAuthSettings( 'x', '2' ),
			new \Lkn\WcForceAuth\Includes\WcForceAuthRedirectSettings( 'x', '2' )
		);

		$this->assertTrue(
			method_exists( $instance, 'highlight_smtp_tab' ),
			'the menu knows how to mark the SMTP entry as the current one'
		);

		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) ( $admins[0] ?? 1 ) );

		$_GET = array(
			'page'     => WcForceAuthSettings::PAGE_SLUG,
			'wcfa_tab' => 'smtp',
		);

		$highlighted = $instance->highlight_smtp_tab( WcForceAuthSettings::PAGE_SLUG );

		$_GET = array();
		wp_set_current_user( 0 );

		$this->assertSame(
			WcForceAuthSettings::PAGE_SLUG . '&wcfa_tab=smtp',
			(string) $highlighted,
			'the SMTP submenu item is the current one when the tab is requested'
		);
	}

	public function test_the_active_tab_filter_leaves_other_pages_alone(): void {
		$instance = new \Lkn\WcForceAuth\Admin\WcForceAuthMenu(
			new \Lkn\WcForceAuth\Includes\WcForceAuthCheckoutSettings( 'x', '2' ),
			new WcForceAuthSettings( 'x', '2' ),
			new \Lkn\WcForceAuth\Includes\WcForceAuthRedirectSettings( 'x', '2' )
		);

		$_GET = array(
			'page'     => WcForceAuthSettings::PAGE_SLUG,
			'wcfa_tab' => 'general',
		);

		$highlighted = $instance->highlight_smtp_tab( WcForceAuthSettings::PAGE_SLUG );

		$_GET = array();

		$this->assertSame(
			WcForceAuthSettings::PAGE_SLUG,
			(string) $highlighted,
			'another tab keeps the OTP entry highlighted'
		);
	}
}
