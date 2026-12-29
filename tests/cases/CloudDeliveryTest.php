<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthMailDetector;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use WcfaTests\Lib\FakeSmtp;
use WcfaTests\Lib\WpTestCase;

/**
 * Cloud SMTP must win over every other delivery path on the site, including
 * plugins that replace wp_mail() and configure PHPMailer after phpmailer_init
 * (FluentSMTP, Post SMTP) or swap the global mailer (SolidWP).
 *
 * The only hook all of them honour is `pre_wp_mail`, so Cloud delivers the
 * message itself there and hands back the result.
 */
class CloudDeliveryTest extends WpTestCase {

	/** @var FakeSmtp|null */
	private $smtp = null;

	/** @var array<int,callable> */
	private $callbacks = array();

	/** @var array<int,callable> */
	private $pre_callbacks = array();

	public function tearDown(): void {
		foreach ( $this->callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback, PHP_INT_MAX );
		}

		foreach ( $this->pre_callbacks as $callback ) {
			remove_filter( 'pre_wp_mail', $callback, 10 );
		}

		$this->callbacks     = array();
		$this->pre_callbacks = array();

		if ( $this->smtp ) {
			$this->smtp->stop();
			$this->smtp = null;
		}

		parent::tearDown();
	}

	private function atts( string $subject ): array {
		return array(
			'to'          => array( 'customer@example.com' ),
			'subject'     => $subject,
			'message'     => 'corpo da mensagem',
			'headers'     => array(),
			'attachments' => array(),
			'embeds'      => array(),
		);
	}

	private function clear_credentials(): void {
		foreach ( array( WcForceAuthOtp::OPTION_PREFIX, WcForceAuthBlockSmtp::OPTION_PREFIX ) as $p ) {
			foreach ( array( 'mail_delivery', 'smtp_host', 'smtp_user', 'smtp_password', 'smtp_port', 'smtp_source' ) as $f ) {
				delete_option( $p . $f );
			}
		}
	}

	private function store_cloud( string $host, int $port, string $password = 'cloud-secret' ): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_host', $host );
		update_option( $p . 'smtp_user', 'store@cloud.test' );
		update_option( $p . 'smtp_password', $password );
		update_option( $p . 'smtp_port', (string) $port );
		update_option( $p . 'smtp_source', 'cloud' );
	}

	/**
	 * A competitor that owns delivery: it swaps the global mailer (SolidWP) and
	 * points PHPMailer at a dead host after phpmailer_init (WP Mail SMTP queue).
	 */
	private function with_hostile_competitor(): void {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		$swap = static function ( $pre ) {
			global $phpmailer;

			$phpmailer = new class() extends \PHPMailer\PHPMailer\PHPMailer {
			};

			return $pre;
		};

		add_filter( 'pre_wp_mail', $swap, 10, 2 );
		$this->pre_callbacks[] = $swap;

		$late = static function ( $phpmailer ) {
			$phpmailer->isSMTP();
			$phpmailer->Host = 'dead.competitor.invalid';
			$phpmailer->Port = 587;
		};

		add_action( 'phpmailer_init', $late, PHP_INT_MAX );
		$this->callbacks[] = $late;
	}

	public function test_cloud_delivers_over_a_hostile_competitor(): void {
		$this->clear_credentials();
		$this->smtp = FakeSmtp::start();
		$this->store_cloud( '127.0.0.1', $this->smtp->port() );
		$this->with_hostile_competitor();
		WcForceAuthMailDetector::flush_cache();

		$subject = 'WC-FA-CLOUD ' . uniqid();
		$pre     = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, exercised on purpose.
			'pre_wp_mail',
			null,
			$this->atts( $subject )
		);

		$this->assertTrue( true === $pre, 'Cloud short-circuits the foreign delivery path' );

		$payload = $this->smtp->waitForMessage();
		$this->assertTrue( '' !== $payload, 'the message arrived through the Cloud host' );
		$this->assertContains( $subject, $payload, 'the Cloud host received the message being sent' );
	}

	public function test_incomplete_cloud_never_short_circuits(): void {
		$this->clear_credentials();
		$this->store_cloud( '127.0.0.1', 2525, '' );
		WcForceAuthMailDetector::flush_cache();

		$pre = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, exercised on purpose.
			'pre_wp_mail',
			null,
			$this->atts( 'WC-FA-CLOUD incomplete' )
		);

		$this->assertTrue( null === $pre, 'without a complete credential set the normal path stays in charge' );
	}

	public function test_external_source_never_short_circuits(): void {
		$this->clear_credentials();
		$this->store_cloud( 'smtp.external.test', 587 );
		update_option( WcForceAuthOtp::OPTION_PREFIX . 'smtp_source', 'external' );
		WcForceAuthMailDetector::flush_cache();

		$pre = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, exercised on purpose.
			'pre_wp_mail',
			null,
			$this->atts( 'WC-FA-CLOUD external' )
		);

		$this->assertTrue( null === $pre, 'an external SMTP keeps delivering on its own' );
	}
}
