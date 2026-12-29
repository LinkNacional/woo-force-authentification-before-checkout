<?php

namespace WcfaTests\Cases;

// phpcs:disable WordPress.Security.EscapeOutput -- CLI test case; not shipped in the plugin release.

use Lkn\WcForceAuth\Includes\WcForceAuthBlockSmtp;
use Lkn\WcForceAuth\Includes\WcForceAuthMailDetector;
use Lkn\WcForceAuth\Includes\WcForceAuthOtp;
use Lkn\WcForceAuth\Includes\WcForceAuthSmtpMailer;
use WcfaTests\Lib\WpTestCase;

/**
 * Cloud SMTP is this plugin's own delivery service: once its credentials are
 * configured (Gutenberg block first, plugin screen second), they win over any
 * other SMTP plugin on the site. Incomplete credentials never fight a working
 * external SMTP.
 */
class CloudPriorityTest extends WpTestCase {

	/** @var array<int,callable> Foreign callbacks registered by the test. */
	private $foreign_callbacks = array();

	/** @var array<int,callable> Foreign pre_wp_mail callbacks registered by the test. */
	private $pre_callbacks = array();

	public function tearDown(): void {
		foreach ( $this->foreign_callbacks as $callback ) {
			remove_action( 'phpmailer_init', $callback );
		}

		foreach ( $this->pre_callbacks as $callback ) {
			remove_filter( 'pre_wp_mail', $callback, 10 );
		}

		$this->foreign_callbacks = array();
		$this->pre_callbacks     = array();

		parent::tearDown();
	}

	/**
	 * Simulates any SMTP plugin configuring PHPMailer through the hook.
	 */
	private function with_foreign_smtp( string $host = 'smtp.foreign.test' ): void {
		$callback = static function ( $phpmailer ) use ( $host ) {
			$phpmailer->isSMTP();
			$phpmailer->Host = $host;
		};

		add_action( 'phpmailer_init', $callback );
		$this->foreign_callbacks[] = $callback;
	}

	private function phpmailer_class(): string {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		}

		return 'PHPMailer\\PHPMailer\\PHPMailer';
	}

	/**
	 * Store a complete Cloud SMTP set on the plugin screen.
	 */
	private function store_cloud( string $host = 'smtp.store.cloud' ): void {
		$p = WcForceAuthOtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_host', $host );
		update_option( $p . 'smtp_user', 'store@cloud.test' );
		update_option( $p . 'smtp_password', 'store-cloud-secret' );
		update_option( $p . 'smtp_port', '465' );
		update_option( $p . 'smtp_source', 'cloud' );
	}

	/**
	 * Store a complete Cloud SMTP set on the Gutenberg block.
	 */
	private function block_cloud( string $host = 'smtp.block.cloud' ): void {
		$p = WcForceAuthBlockSmtp::OPTION_PREFIX;

		update_option( $p . 'mail_delivery', 'smtp' );
		update_option( $p . 'smtp_host', $host );
		update_option( $p . 'smtp_user', 'block@cloud.test' );
		update_option( $p . 'smtp_password', 'block-cloud-secret' );
		update_option( $p . 'smtp_port', '587' );
		update_option( $p . 'smtp_source', 'cloud' );
	}

	/**
	 * Delete every credential pair so the case starts clean.
	 */
	private function clear_credentials(): void {
		foreach ( array( WcForceAuthOtp::OPTION_PREFIX, WcForceAuthBlockSmtp::OPTION_PREFIX ) as $p ) {
			delete_option( $p . 'mail_delivery' );
			delete_option( $p . 'smtp_host' );
			delete_option( $p . 'smtp_user' );
			delete_option( $p . 'smtp_password' );
			delete_option( $p . 'smtp_port' );
			delete_option( $p . 'smtp_source' );
		}
	}

	public function test_the_mailer_hook_runs_after_the_other_smtp_plugins(): void {
		$priority = has_action( 'phpmailer_init', array( WcForceAuthSmtpMailer::instance(), 'apply' ) );

		$this->assertTrue( false !== $priority, 'the mailer is hooked on phpmailer_init' );
		$this->assertGreaterThan( 9999, (int) $priority, 'the hook runs after the other SMTP plugins (SolidWP uses 9999)' );
	}

	public function test_cloud_credentials_win_over_a_foreign_smtp(): void {
		$this->clear_credentials();
		$this->with_foreign_smtp();
		$this->block_cloud();

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		$mailer->apply( $phpmailer );

		$this->assertSame( 'smtp', $phpmailer->Mailer, 'Cloud SMTP takes the delivery' );
		$this->assertSame( 'smtp.block.cloud', $phpmailer->Host, 'the Cloud host wins over the foreign host' );
		$this->assertSame( 'block@cloud.test', $phpmailer->Username, 'the Cloud user is applied' );
		$this->assertSame( 'block-cloud-secret', $phpmailer->Password, 'the Cloud password is applied' );
	}

	public function test_the_block_cloud_wins_over_the_store_cloud(): void {
		$this->clear_credentials();
		$this->with_foreign_smtp();
		$this->block_cloud( 'smtp.block.cloud' );
		$this->store_cloud( 'smtp.store.cloud' );

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		$mailer->apply( $phpmailer );

		$this->assertSame( 'smtp.block.cloud', $phpmailer->Host, 'the block credentials have priority' );
	}

	public function test_the_store_cloud_wins_when_the_block_has_none(): void {
		$this->clear_credentials();
		$this->with_foreign_smtp();
		$this->store_cloud( 'smtp.store.cloud' );

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		$mailer->apply( $phpmailer );

		$this->assertSame( 'smtp.store.cloud', $phpmailer->Host, 'the store Cloud credentials win the fallback' );
	}

	public function test_incomplete_cloud_credentials_never_fight_a_working_foreign_smtp(): void {
		$this->clear_credentials();
		$this->with_foreign_smtp();
		$this->block_cloud();

		update_option( WcForceAuthBlockSmtp::OPTION_PREFIX . 'smtp_password', '' );

		$class     = $this->phpmailer_class();
		$mailer    = WcForceAuthSmtpMailer::instance();
		$phpmailer = new $class( true );

		$mailer->apply( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer, 'without a complete set the foreign SMTP keeps delivering' );
		$this->assertSame( 'localhost', $phpmailer->Host, 'the foreign host stays untouched' );
	}

	public function test_a_swapped_mailer_is_restored_when_cloud_is_ready(): void {
		$this->clear_credentials();
		$this->block_cloud();

		$swap = static function () {
			global $phpmailer;

			$phpmailer = new class() extends \PHPMailer\PHPMailer\PHPMailer {
			};

			return null;
		};

		add_filter( 'pre_wp_mail', $swap, 10 );
		$this->pre_callbacks[] = $swap;
		WcForceAuthMailDetector::flush_cache();

		$had    = array_key_exists( 'phpmailer', $GLOBALS );
		$before = $had ? $GLOBALS['phpmailer'] : null;

		try {
			apply_filters(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, probed on purpose.
				'pre_wp_mail',
				null,
				array(
					'to'          => array( 'probe@example.com' ),
					'subject'     => 'probe',
					'message'     => 'probe',
					'headers'     => array(),
					'attachments' => array(),
					'embeds'      => array(),
				)
			);

			$instance = $GLOBALS['phpmailer'] ?? null;
			$class    = is_object( $instance ) ? get_class( $instance ) : '';
		} finally {
			if ( $had ) {
				$GLOBALS['phpmailer'] = $before;
			} else {
				unset( $GLOBALS['phpmailer'] );
			}
		}

		$this->assertTrue(
			in_array( $class, array( 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ), true ),
			'the foreign mailer swap is undone so the Cloud host is what sends'
		);
	}

	public function test_a_ready_cloud_still_probes_the_foreign_smtp(): void {
		$this->clear_credentials();
		$this->with_foreign_smtp();
		$this->block_cloud();
		WcForceAuthMailDetector::flush_cache();

		$this->assertTrue( WcForceAuthMailDetector::is_active(), 'the probe still sees the other plugin' );
	}
}
