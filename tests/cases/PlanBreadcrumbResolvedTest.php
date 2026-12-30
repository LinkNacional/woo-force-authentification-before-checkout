<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthPlanCheckout;
use WcfaTests\Lib\WpTestCase;

/**
 * The breadcrumb remembers which steps are already resolved: a step the
 * customer completed can be revisited in either direction, so going back to
 * fix a field never forces walking the whole flow again.
 */
class PlanBreadcrumbResolvedTest extends WpTestCase {

	private function file( string $path ): string {
		return (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/' . $path );
	}

	public function test_the_admin_remembers_resolved_steps(): void {
		$js = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'resolved', $js, 'the admin keeps a resolved step map' );
		$this->assertMatches(
			'/wcfa-plan-modal__step-item\.is-clickable/',
			$js,
			'the breadcrumb still navigates through the clickable class'
		);
		$this->assertMatches(
			'/pos\s*>\s*pos\s*&&|resolved\[|state\.resolved/',
			$js,
			'the click handler accepts a step marked resolved'
		);
	}

	public function test_the_block_remembers_resolved_steps(): void {
		$js = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches( '/useState\(\s*\{\s*\}\s*\)[\s\S]{0,200}resolved|resolvedState/', $js, 'the block keeps a resolved step map' );
		$this->assertMatches(
			'/reached\s*=\s*[^;]*resolved/',
			$js,
			'a resolved step is reachable even ahead of the current one'
		);
	}

	public function test_advancing_marks_the_step_resolved(): void {
		$admin = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches(
			'/resolved\[\s*[\'"](identity|confirm|domain|country|link)[\'"]\s*\]\s*=\s*true/',
			$admin,
			'the admin marks the finished step as resolved'
		);
		$this->assertMatches(
			"/resolveStep\(\s*'(identity|confirm|domain|domainConfirm|country|link)'\s*\)/",
			$block,
			'the block marks the finished step as resolved'
		);
	}

	public function test_the_resolved_steps_are_persisted_with_the_purchase(): void {
		$admin = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches(
			'/resolved:\s*resolvedList\(/',
			$admin,
			'the admin sends the resolved steps with the purchase'
		);
		$this->assertMatches(
			'/resolved:\s*resolvedList\(/',
			$block,
			'the block sends the resolved steps with the purchase'
		);
	}

	public function test_the_stored_resolved_steps_come_back_after_a_refresh(): void {
		$admin = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches(
			'/resolvedFromStored\(/',
			$admin,
			'the admin reads the resolved steps from the stored form'
		);
		$this->assertMatches(
			'/resumedForm\.resolved/',
			$block,
			'the block reads the resolved steps from the stored form'
		);
	}

	public function test_the_remembered_form_keeps_the_resolved_steps(): void {
		$record = WcForceAuthPlanCheckout::remember(
			'store',
			array(
				'product_id' => '120093',
				'plan_name'  => 'Growth SMTP 200K',
				'firstname'  => 'Ana',
				'lastname'   => 'Silva',
				'email'      => 'wcfa-resolved-' . uniqid() . '@wpengine.local',
				'domain'     => 'www.site1.com.br',
				'country'    => 'BR',
				'resolved'   => array( 'identity', 'confirm', 'domain', 'unknown-step' ),
			)
		);

		$this->assertSame(
			array( 'identity', 'confirm', 'domain' ),
			(array) ( $record['resolved'] ?? array() ),
			'the stored record keeps only the real resolved steps'
		);
		$this->assertSame(
			array( 'identity', 'confirm', 'domain' ),
			(array) ( WcForceAuthPlanCheckout::resumed( 'store' )['resolved'] ?? array() ),
			'the option carries the resolved steps'
		);
	}
}
