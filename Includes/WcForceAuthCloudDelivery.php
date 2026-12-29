<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delivers a message through Cloud SMTP without letting another mail plugin
 * take it over.
 *
 * Plugins such as FluentSMTP and Post SMTP replace wp_mail() itself, and
 * SolidWP swaps the global PHPMailer for its own subclass; none of them can be
 * outrun by hook priority because they pick the connection inside their own
 * send(). `pre_wp_mail` is the one hook all of them honour, so Cloud builds and
 * sends the message there, mirroring what core wp_mail() does.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthCloudDelivery {

	/**
	 * Build the message from the wp_mail() arguments and send it through Cloud.
	 *
	 * @param array $atts   wp_mail() arguments (to, subject, message, headers, attachments, embeds).
	 * @param array $config Complete Cloud SMTP credentials.
	 * @return bool Whether the message was accepted by the Cloud server.
	 */
	public static function deliver( array $atts, array $config ) {
		$to          = isset( $atts['to'] ) ? $atts['to'] : '';
		$subject     = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';
		$message     = isset( $atts['message'] ) ? (string) $atts['message'] : '';
		$headers     = isset( $atts['headers'] ) ? $atts['headers'] : array();
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		$embeds      = isset( $atts['embeds'] ) ? $atts['embeds'] : array();

		if ( ! is_array( $to ) ) {
			$to = explode( ',', (string) $to );
		}

		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}

		if ( ! is_array( $embeds ) ) {
			$embeds = explode( "\n", str_replace( "\r\n", "\n", (string) $embeds ) );
		}

		$content_type = null;
		$charset      = null;
		$from_name    = null;
		$from_email   = null;

		$cc       = array();
		$bcc      = array();
		$reply_to = array();
		$parsed   = array();

		if ( ! empty( $headers ) ) {
			$tempheaders = is_array( $headers )
				? $headers
				: explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );

			foreach ( (array) $tempheaders as $header ) {
				if ( false === strpos( (string) $header, ':' ) ) {
					continue;
				}

				list( $name, $content ) = explode( ':', trim( (string) $header ), 2 );
				$name                   = trim( $name );
				$content                = trim( $content );

				switch ( strtolower( $name ) ) {
					case 'from':
						$bracket_pos = strpos( $content, '<' );

						if ( false !== $bracket_pos ) {
							if ( $bracket_pos > 0 ) {
								$from_name = trim( str_replace( '"', '', substr( $content, 0, $bracket_pos ) ) );
							}

							$from_email = trim( str_replace( '>', '', substr( $content, $bracket_pos + 1 ) ) );
						} elseif ( '' !== $content ) {
							$from_email = $content;
						}
						break;
					case 'content-type':
						if ( false !== strpos( $content, ';' ) ) {
							list( $type, $charset_content ) = explode( ';', $content );
							$content_type                   = trim( $type );

							if ( false !== stripos( $charset_content, 'charset=' ) ) {
								$charset = trim( str_replace( array( 'charset=', '"' ), '', $charset_content ) );
							}
						} elseif ( '' !== $content ) {
							$content_type = $content;
						}
						break;
					case 'cc':
						$cc = array_merge( $cc, explode( ',', $content ) );
						break;
					case 'bcc':
						$bcc = array_merge( $bcc, explode( ',', $content ) );
						break;
					case 'reply-to':
						$reply_to = array_merge( $reply_to, explode( ',', $content ) );
						break;
					default:
						$parsed[ trim( $name ) ] = trim( $content );
						break;
				}
			}
		}

		$phpmailer = self::mailer();
		$previous  = array_key_exists( 'phpmailer', $GLOBALS ) ? $GLOBALS['phpmailer'] : null;
		$had       = array_key_exists( 'phpmailer', $GLOBALS );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- plugins read the global mailer.
		$GLOBALS['phpmailer'] = $phpmailer;

		try {
			$phpmailer->Subject = $subject;
			$phpmailer->Body    = $message;

			if ( null === $from_name ) {
				$from_name = 'WordPress';
			}

			if ( null === $from_email ) {
				$sitename   = wp_parse_url( network_home_url(), PHP_URL_HOST );
				$from_email = 'wordpress@';

				if ( null !== $sitename ) {
					if ( str_starts_with( $sitename, 'www.' ) ) {
						$sitename = substr( $sitename, 4 );
					}

					$from_email .= $sitename;
				}
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, applied on purpose.
			$from_email = apply_filters( 'wp_mail_from', $from_email );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, applied on purpose.
			$from_name  = apply_filters( 'wp_mail_from_name', $from_name );

			$phpmailer->setFrom( $from_email, $from_name, false );

			$addresses = array(
				'to'       => $to,
				'cc'       => $cc,
				'bcc'      => $bcc,
				'reply_to' => $reply_to,
			);

			foreach ( $addresses as $field => $list ) {
				foreach ( (array) $list as $address ) {
					try {
						$recipient_name = '';

						if ( preg_match( '/(.*)<(.+)>/', (string) $address, $matches ) && 3 === count( $matches ) ) {
							$recipient_name = $matches[1];
							$address        = $matches[2];
						}

						switch ( $field ) {
							case 'to':
								$phpmailer->addAddress( $address, $recipient_name );
								break;
							case 'cc':
								$phpmailer->addCC( $address, $recipient_name );
								break;
							case 'bcc':
								$phpmailer->addBCC( $address, $recipient_name );
								break;
							case 'reply_to':
								$phpmailer->addReplyTo( $address, $recipient_name );
								break;
						}
					} catch ( \PHPMailer\PHPMailer\Exception $e ) {
						continue;
					}
				}
			}

			$phpmailer->isMail();

			if ( null === $content_type ) {
				$content_type = 'text/plain';
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, applied on purpose.
			$content_type           = apply_filters( 'wp_mail_content_type', $content_type );
			$phpmailer->ContentType = $content_type;

			if ( 'text/html' === $content_type ) {
				$phpmailer->isHTML( true );
			}

			if ( null === $charset ) {
				$charset = get_bloginfo( 'charset' );
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, applied on purpose.
			$phpmailer->CharSet = apply_filters( 'wp_mail_charset', $charset );

			foreach ( $parsed as $name => $content ) {
				if ( in_array( $name, array( 'MIME-Version', 'X-Mailer' ), true ) ) {
					continue;
				}

				try {
					$phpmailer->addCustomHeader( sprintf( '%1$s: %2$s', $name, $content ) );
				} catch ( \PHPMailer\PHPMailer\Exception $e ) {
					continue;
				}
			}

			foreach ( $attachments as $filename => $attachment ) {
				$filename = is_string( $filename ) ? $filename : '';

				try {
					$phpmailer->addAttachment( $attachment, $filename );
				} catch ( \PHPMailer\PHPMailer\Exception $e ) {
					continue;
				}
			}

			foreach ( $embeds as $key => $embed_path ) {
				$embed_args = apply_filters(
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, applied on purpose.
					'wp_mail_embed_args',
					array(
						'path'        => $embed_path,
						'cid'         => (string) $key,
						'name'        => basename( (string) $embed_path ),
						'encoding'    => 'base64',
						'type'        => '',
						'disposition' => 'inline',
					)
				);

				try {
					$phpmailer->addEmbeddedImage(
						$embed_args['path'],
						$embed_args['cid'],
						$embed_args['name'],
						$embed_args['encoding'],
						$embed_args['type'],
						$embed_args['disposition']
					);
				} catch ( \PHPMailer\PHPMailer\Exception $e ) {
					continue;
				}
			}

			// Same hook core fires, so logging/DKIM plugins keep seeing the mail,
			// and Cloud is applied after it: no listener overrides the credentials.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, fired on purpose.
			do_action_ref_array( 'phpmailer_init', array( &$phpmailer ) );

			WcForceAuthSmtpMailer::apply_cloud( $phpmailer, $config );

			$mail_data = array(
				'to'          => $to,
				'subject'     => $subject,
				'message'     => $message,
				'headers'     => $headers,
				'attachments' => $attachments,
				'embeds'      => $embeds,
			);

			$sent = $phpmailer->send();

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, fired on purpose.
			do_action( 'wp_mail_succeeded', $mail_data );

			return (bool) $sent;
		} catch ( \PHPMailer\PHPMailer\Exception $e ) {
			$mail_data['phpmailer_exception_code'] = $e->getCode();

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook, fired on purpose.
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', $e->getMessage(), $mail_data ) );

			return false;
		} finally {
			if ( $had ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the previous mailer.
				$GLOBALS['phpmailer'] = $previous;
			} else {
				unset( $GLOBALS['phpmailer'] );
			}
		}
	}

	/**
	 * A fresh core PHPMailer, loaded the way wp_mail() loads it.
	 *
	 * @return \PHPMailer\PHPMailer\PHPMailer
	 */
	private static function mailer() {
		if ( ! class_exists( 'WP_PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
		}

		$mailer             = new \WP_PHPMailer( true );
		$mailer::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};

		return $mailer;
	}
}
