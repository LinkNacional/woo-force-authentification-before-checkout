<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SMTP delivery for the code flow driven by a Gutenberg block.
 *
 * The login page built with the "LKN Forms" block sends its own code, so it gets
 * its own delivery configuration: a page can use authenticated SMTP while the
 * store's OTP screen keeps the PHP mailer, and the other way round. Each set has
 * its own options and neither reads the other.
 *
 * This class lives here, not in the block plugin, on purpose: SMTP delivery,
 * plans and the test send are this plugin's feature. The block only declares the
 * place it is drawn in.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthBlockSmtp {

	/**
	 * Prefix of the options this class owns.
	 */
	public const OPTION_PREFIX = 'wc_force_auth_block_';

	/**
	 * AJAX action that persists the block's delivery settings.
	 */
	public const AJAX_SAVE = 'wc_force_auth_save_block_smtp';

	/**
	 * AJAX action that sends a test message with the saved block settings.
	 */
	public const AJAX_TEST = 'wc_force_auth_test_block_smtp';

	/**
	 * Default values, mirroring the store screen.
	 *
	 * @return array<string,string>
	 */
	public static function defaults(): array {
		return array(
			'mail_delivery' => 'php',
			'smtp_host'     => '',
			'smtp_user'     => '',
			'smtp_password' => '',
			'smtp_port'     => '587',
		);
	}

	/**
	 * Persist a set of values, sanitizing each known key.
	 *
	 * @param array<string,mixed> $values Values keyed without the prefix.
	 */
	public static function save( array $values ): void {
		$defaults = self::defaults();

		foreach ( $values as $key => $value ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			update_option( self::OPTION_PREFIX . $key, self::sanitize( $key, $value ), false );
		}
	}

	/**
	 * Sanitize one value according to its key.
	 *
	 * @param string $key   Setting key (without prefix).
	 * @param mixed  $value Raw value.
	 * @return string
	 */
	public static function sanitize( $key, $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';

		switch ( $key ) {
			case 'mail_delivery':
				return in_array( $value, array( 'php', 'smtp' ), true ) ? $value : 'php';

			case 'smtp_host':
				$host = strtolower( sanitize_text_field( $value ) );

				return preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) ? $host : '';

			case 'smtp_user':
				return sanitize_email( $value ) !== '' ? sanitize_email( $value ) : sanitize_text_field( $value );

			case 'smtp_password':
				// Stored verbatim (minus line breaks): altering a password breaks
				// the SMTP login. It is never printed back anywhere.
				return str_replace( array( "\r", "\n" ), '', $value );

			case 'smtp_port':
				$port = absint( $value );

				return ( $port > 0 && $port <= 65535 ) ? (string) $port : '587';

			default:
				return sanitize_text_field( $value );
		}
	}

	/**
	 * Proxy kept for the test suite, which inspects a single value.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Raw value.
	 * @return string
	 */
	protected function sanitize_option( $key, $value ) {
		return self::sanitize( $key, $value );
	}

	/**
	 * Everything the block editor needs to draw this section.
	 *
	 * The stored password is never part of it: the editor only learns whether one
	 * exists, so an empty field means "keep the saved one".
	 *
	 * @return array<string,mixed>
	 */
	public static function payload(): array {
		$config = WcForceAuthSmtpMailer::config( 'block' );

		$foreign = WcForceAuthSmtpPlugins::is_active();

		return array(
			'values'      => array(
				// With a third-party SMTP plugin active this plugin is not the one
				// delivering, so the dialog shows the native mailer locked.
				'delivery' => $foreign ? 'php' : $config['delivery'],
				'host'     => $config['host'],
				'user'     => $config['user'],
				'port'     => (string) $config['port'],
			),
			'hasPassword' => '' !== $config['password'],
			'plans'       => WcForceAuthSettings::smtp_plans(),
			'saveAction'  => self::AJAX_SAVE,
			'testAction'  => self::AJAX_TEST,
			'saveNonce'   => wp_create_nonce( self::AJAX_SAVE ),
			'testNonce'   => wp_create_nonce( self::AJAX_TEST ),
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			// Purchase flow of the cards on this surface: its own scope, code
			// and token, separate from the plugin screen.
			'planCheckout' => WcForceAuthPlanCheckout::script_data( 'block' ),
			// Another SMTP plugin already delivers the site's mail: the dialog
			// shows where to finish the configuration instead of the fields.
			'externalSmtp' => array(
				'active' => $foreign,
				'name'   => WcForceAuthSmtpPlugins::detected_names(),
				'title'  => WcForceAuthSmtpCopy::external_title(),
				'text'   => WcForceAuthSmtpCopy::external_text( WcForceAuthSmtpPlugins::detected_names() ),
			),
			'canSave'     => current_user_can( 'manage_woocommerce' ),
			'i18n'        => array_merge(
				// The delivery wording is shared with the plugin's own screen, so
				// both surfaces say the same thing. Only what the dialog needs on top
				// of that — the sidebar state and the transient feedback — is local.
				WcForceAuthSmtpCopy::for_block(),
				array(
					'panelTitle'  => __( 'Authenticated SMTP', 'woo-force-authentification-before-checkout' ),
					'noSmtpTitle' => __( 'No authenticated SMTP', 'woo-force-authentification-before-checkout' ),
					'noSmtpText'  => __( 'About 95% of the messages sent this way land in spam or junk.', 'woo-force-authentification-before-checkout' ),
					'viewPlans'   => __( 'See SMTP plans', 'woo-force-authentification-before-checkout' ),
					'configure'   => __( 'Configure delivery', 'woo-force-authentification-before-checkout' ),
					'readyTitle'  => __( 'Authenticated SMTP is on', 'woo-force-authentification-before-checkout' ),
					'modalTitle'  => WcForceAuthSmtpCopy::delivery_title(),
					'modalDesc'   => WcForceAuthSmtpCopy::delivery_desc(),
					'importHelp'  => __( 'Reads a .txt or .csv exported by the Link Nacional panel and fills the fields below.', 'woo-force-authentification-before-checkout' ),
					'imported'    => __( 'File read. Review the fields and save.', 'woo-force-authentification-before-checkout' ),
					'host'        => __( 'host', 'woo-force-authentification-before-checkout' ),
					'user'        => __( 'user', 'woo-force-authentification-before-checkout' ),
					'password'    => __( 'password', 'woo-force-authentification-before-checkout' ),
					'port'        => __( 'port', 'woo-force-authentification-before-checkout' ),
					'save'        => __( 'Save settings', 'woo-force-authentification-before-checkout' ),
					'cancel'      => __( 'Cancel', 'woo-force-authentification-before-checkout' ),
					'saving'      => __( 'Saving…', 'woo-force-authentification-before-checkout' ),
					'saved'       => __( 'Settings saved.', 'woo-force-authentification-before-checkout' ),
					'testing'     => __( 'Sending…', 'woo-force-authentification-before-checkout' ),
					'error'        => __( 'Could not save the settings.', 'woo-force-authentification-before-checkout' ),
					'noPermission' => __( 'Only the store manager can change these settings.', 'woo-force-authentification-before-checkout' ),
				)
			),
		);
	}

	/**
	 * AJAX handler: save the block's delivery settings.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_SAVE );

		if ( WcForceAuthSmtpPlugins::is_active() ) {
			wp_send_json_error( array( 'message' => WcForceAuthSmtpCopy::external_text( WcForceAuthSmtpPlugins::detected_names() ) ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded below; each value is sanitized per field.
		$raw      = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		$settings = json_decode( (string) $raw, true );

		if ( ! is_array( $settings ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid settings data.', 'woo-force-authentification-before-checkout' ) ) );
		}

		// An empty password keeps the stored one: the editor never receives it.
		if ( isset( $settings['smtp_password'] ) && '' === (string) $settings['smtp_password'] ) {
			unset( $settings['smtp_password'] );
		}

		self::save( $settings );

		wp_send_json_success(
			array(
				'message' => __( 'Settings saved successfully!', 'woo-force-authentification-before-checkout' ),
				'smtp'    => self::payload(),
			)
		);
	}

	/**
	 * AJAX handler: send a test message with the saved block settings.
	 *
	 * Hook: wp_ajax_<action>.
	 */
	public function ajax_test(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'woo-force-authentification-before-checkout' ) ) );
		}

		check_ajax_referer( self::AJAX_TEST );

		if ( WcForceAuthSmtpPlugins::is_active() ) {
			wp_send_json_error( array( 'message' => WcForceAuthSmtpCopy::external_text( WcForceAuthSmtpPlugins::detected_names() ) ) );
		}

		$config = WcForceAuthSmtpMailer::config( 'block' );

		if ( 'smtp' !== $config['delivery'] || '' === $config['host'] ) {
			wp_send_json_error( array( 'message' => __( 'Select Authenticated SMTP and fill in the host before testing.', 'woo-force-authentification-before-checkout' ) ) );
		}

		$to = sanitize_email( (string) get_option( 'admin_email' ) );

		if ( '' === $to ) {
			wp_send_json_error( array( 'message' => __( 'The store admin e-mail is not configured.', 'woo-force-authentification-before-checkout' ) ) );
		}

		$mailer = WcForceAuthSmtpMailer::instance();
		$mailer->arm( 'block' );

		try {
			$sent = wp_mail(
				$to,
				__( 'SMTP test from your store', 'woo-force-authentification-before-checkout' ),
				__( 'This message was delivered through the authenticated SMTP server configured in the plugin.', 'woo-force-authentification-before-checkout' )
			);
		} finally {
			$mailer->disarm();
		}

		if ( ! $sent ) {
			wp_send_json_error( array( 'message' => __( 'The test message could not be sent. Check the host, user, password and port.', 'woo-force-authentification-before-checkout' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: recipient e-mail address. */
					__( 'Test message sent to %s.', 'woo-force-authentification-before-checkout' ),
					$to
				),
			)
		);
	}
}
