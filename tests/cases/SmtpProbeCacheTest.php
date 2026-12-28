<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthMailDetector;
use WcfaTests\Lib\WpTestCase;

/**
 * The SMTP probe is the equivalent of a simulated send: it must not run on
 * every page load. Its result is cached for 8 hours (three runs a day) and
 * re-probed when the cache expires.
 */
class SmtpProbeCacheTest extends WpTestCase {

	/** @var array<int,callable> */
	private $foreign_callbacks = array();

	public function tearDown(): void {
		$this->remove_foreign();

		WcForceAuthMailDetector::flush_cache();
		parent::tearDown();
	}

	private function with_foreign_smtp(): void {
		$callback = static function ( $phpmailer ) {
			$phpmailer->isSMTP();
			$phpmailer->Host = 'smtp.foreign.test';
		};

		add_action( 'phpmailer_init', $callback );
		$this->foreign_callbacks[] = $callback;
	}

	private function remove_foreign(): void {
		foreach ( $this->foreign_callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback );
		}

		$this->foreign_callbacks = array();
	}

	private function age_cache( int $seconds ): void {
		$cached = get_option( WcForceAuthMailDetector::CACHE_OPTION );

		$this->assertTrue( is_array( $cached ), 'the probe result is cached' );

		$cached['expires_at'] = time() - $seconds;

		update_option( WcForceAuthMailDetector::CACHE_OPTION, $cached, false );
	}

	public function test_the_probe_result_is_cached_between_calls(): void {
		WcForceAuthMailDetector::flush_cache();

		$first = WcForceAuthMailDetector::is_active();

		$this->assertFalse( $first, 'a clean site is not using SMTP' );

		// The site changes, but the cache is still fresh: no new probe.
		$this->with_foreign_smtp();

		$this->assertFalse( WcForceAuthMailDetector::is_active(), 'a fresh cache answers without probing again' );
	}

	public function test_an_expired_cache_runs_the_probe_again(): void {
		WcForceAuthMailDetector::flush_cache();
		WcForceAuthMailDetector::is_active();

		$this->with_foreign_smtp();
		$this->age_cache( 60 );

		$this->assertTrue( WcForceAuthMailDetector::is_active(), 'the probe runs again after the cache expires' );
	}

	public function test_the_cache_lasts_eight_hours(): void {
		WcForceAuthMailDetector::flush_cache();

		$before = time();
		WcForceAuthMailDetector::is_active();
		$after = time();

		$cached = get_option( WcForceAuthMailDetector::CACHE_OPTION );
		$ttl    = (int) $cached['expires_at'];

		$this->assertTrue( $ttl >= $before + WcForceAuthMailDetector::CACHE_TTL, 'the expiry honours the TTL' );
		$this->assertTrue( $ttl <= $after + WcForceAuthMailDetector::CACHE_TTL, 'the expiry is set from the probe time' );
		$this->assertSame( 8 * HOUR_IN_SECONDS, WcForceAuthMailDetector::CACHE_TTL, 'three probes a day: 8 hours' );
	}

	public function test_flushing_the_cache_forces_a_new_probe(): void {
		WcForceAuthMailDetector::flush_cache();
		WcForceAuthMailDetector::is_active();

		$this->with_foreign_smtp();
		WcForceAuthMailDetector::flush_cache();

		$this->assertTrue( WcForceAuthMailDetector::is_active(), 'after the flush the probe sees the new SMTP' );
	}

	public function test_the_probe_option_is_not_autoloaded(): void {
		global $wpdb;

		WcForceAuthMailDetector::flush_cache();
		WcForceAuthMailDetector::is_active();

		$autoload = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
				WcForceAuthMailDetector::CACHE_OPTION
			)
		);

		$this->assertTrue( in_array( (string) $autoload, array( 'no', 'off' ), true ), 'the cache is read only when needed' );
	}
}
