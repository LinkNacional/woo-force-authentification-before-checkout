<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use WcfaTests\Lib\WpTestCase;

/**
 * The purchase dialog breadcrumb is navigable and the last step can go back.
 */
class PlanStepNavTest extends WpTestCase {

	private function file( string $path ): string {
		return (string) file_get_contents( WP_PLUGIN_DIR . '/woo-force-authentification-before-checkout/' . $path );
	}

	public function test_the_admin_breadcrumb_steps_are_clickable(): void {
		$js = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );

		$this->assertContains( 'data-step', $js, 'each breadcrumb item carries its step key' );
		$this->assertMatches( '/click.*wcfa-plan-modal__step-item|wcfa-plan-modal__step-item[\s\S]{0,200}click/s', $js, 'clicking a breadcrumb step navigates' );
		$this->assertContains( 'is-clickable', $js, 'only reached steps are clickable' );
	}

	public function test_the_block_breadcrumb_steps_are_clickable(): void {
		$js = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertContains( 'is-clickable', $js, 'the block marks reached steps as clickable' );
		$this->assertMatches( '/setStep\( key \)/', $js, 'clicking a step moves to it' );
	}

	public function test_the_final_step_can_go_back(): void {
		$admin = $this->file( 'Admin/js/wc-force-auth-admin-smtp.js' );
		$block = $this->file( 'Admin/js/wc-force-auth-block-panel.js' );

		$this->assertMatches( '/state\.step === \'link\'[\s\S]{0,200}country/s', $admin, 'the admin last step goes back to the country step' );
		$this->assertMatches( "/'domain' === step \\|\\| 'domainConfirm' === step \\|\\| 'country' === step \\|\\| 'link' === step/", $block, 'the block last step shows the back action' );
	}

	public function test_the_steps_are_laid_out_three_per_line(): void {
		foreach ( array( 'Admin/css/wc-force-auth-admin-settings.css', 'Admin/css/wc-force-auth-block-panel.css' ) as $css ) {
			$source = $this->file( $css );

			$this->assertMatches( '/\.wcfa-plan-modal__steps\s*\{[^}]*display:\s*grid/', $source, $css . ' lays the steps out on more than one line' );
			$this->assertMatches( '/\.wcfa-plan-modal__steps\s*\{[^}]*grid-template-columns:\s*repeat\(\s*3,/', $source, $css . ' puts three steps on each line' );
			$this->assertMatches( '/\.wcfa-plan-modal__step-item:nth-child\(\s*4\s*\)::before\s*\{[^}]*content:\s*none/', $source, $css . ' drops the arrow that would open the second line' );
		}
	}

	public function test_clickable_steps_look_clickable(): void {
		foreach ( array( 'Admin/css/wc-force-auth-admin-settings.css', 'Admin/css/wc-force-auth-block-panel.css' ) as $css ) {
			$source = $this->file( $css );
			$this->assertMatches( '/\.wcfa-plan-modal__step-item\.is-clickable\s*\{[^}]*cursor:\s*pointer/', $source, $css . ' gives the reached steps a pointer cursor' );
		}
	}
}
