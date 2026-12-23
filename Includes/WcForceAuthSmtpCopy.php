<?php

namespace Lkn\WcForceAuth\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The single source of the copy that describes SMTP delivery.
 *
 * The same settings are shown twice: on the plugin's own screen and inside the
 * "LKN Forms" block editor. They are the same product, so they say the same
 * thing. Keeping the strings here is what makes that true — the two surfaces
 * read this class instead of each carrying its own copy of the sentences, where
 * a fix to one silently left the other behind.
 *
 * A surface may show more than the other (the plugin's screen has room for the
 * longer explanation), but a text that exists in both comes from here.
 *
 * @package Lkn\WcForceAuth
 */
class WcForceAuthSmtpCopy {

	/**
	 * Text domain.
	 */
	private const DOMAIN = 'woo-force-authentification-before-checkout';

	/**
	 * Title of the delivery choice block.
	 *
	 * @return string
	 */
	public static function delivery_title(): string {
		return __( 'Delivery options', self::DOMAIN );
	}

	/**
	 * One-line explanation of the delivery choice.
	 *
	 * Deliberately neutral between the two surfaces: the plugin's screen and a
	 * page built with the block both ask the same question.
	 *
	 * @return string
	 */
	public static function delivery_desc(): string {
		return __( 'Choose how WordPress delivers your e-mails.', self::DOMAIN );
	}

	/**
	 * Label of the native mailer option.
	 *
	 * @return string
	 */
	public static function php_label(): string {
		return __( 'WordPress default', self::DOMAIN );
	}

	/**
	 * Description of the native mailer option.
	 *
	 * @return string
	 */
	public static function php_desc(): string {
		return __( 'Delivered by the native PHP mailer. There is no domain authentication.', self::DOMAIN );
	}

	/**
	 * Label of the authenticated SMTP option.
	 *
	 * @return string
	 */
	public static function smtp_label(): string {
		return __( 'Authenticated SMTP', self::DOMAIN );
	}

	/**
	 * Description of the authenticated SMTP option.
	 *
	 * @return string
	 */
	public static function smtp_desc(): string {
		return __( 'Delivered through authenticated SMTP, with a validated domain.', self::DOMAIN );
	}

	/**
	 * Heading of the notice shown while the native mailer is in use.
	 *
	 * Kept apart from the body so each surface can render it as a heading (the
	 * plugin's screen) or as strong text (the block, which draws elements, not
	 * markup).
	 *
	 * @return string
	 */
	public static function warning_title(): string {
		return __( 'Using the native PHP mail() function', self::DOMAIN );
	}

	/**
	 * Body of the notice shown while the native mailer is in use.
	 *
	 * @return string
	 */
	public static function warning_text(): string {
		return __( 'There is no SMTP authentication in this configuration. Messages sent this way have a high chance of landing in spam. Select Authenticated SMTP to configure a reliable service.', self::DOMAIN );
	}

	/**
	 * Title above the plan cards.
	 *
	 * @return string
	 */
	public static function plans_title(): string {
		return __( 'Cloud SMTP plans', self::DOMAIN );
	}

	/**
	 * Explanation above the plan cards.
	 *
	 * @return string
	 */
	public static function plans_desc(): string {
		return __( 'Every plan includes an authenticated domain with SPF, DKIM and DMARC, plus delivery reports.', self::DOMAIN );
	}

	/**
	 * Footnote under the plan cards.
	 *
	 * @return string
	 */
	public static function plans_note(): string {
		return __( 'Prices are defined by the Link Nacional checkout. The plugin only sends the customer to the chosen plan.', self::DOMAIN );
	}

	/**
	 * Label of the plan action.
	 *
	 * @return string
	 */
	public static function choose_plan(): string {
		return __( 'Choose plan', self::DOMAIN );
	}

	/**
	 * Label above the cards once a plan is chosen.
	 *
	 * @return string
	 */
	public static function chosen_plan(): string {
		return __( 'Chosen plan', self::DOMAIN );
	}

	/**
	 * Label of the locked button on the card that is already in use.
	 *
	 * @return string
	 */
	public static function active_plan(): string {
		return __( 'Active plan', self::DOMAIN );
	}

	/**
	 * Label of the control that clears the chosen plan.
	 *
	 * @return string
	 */
	public static function cancel_plan(): string {
		return __( 'Cancel plan', self::DOMAIN );
	}

	/**
	 * Price period of a plan.
	 *
	 * @return string
	 */
	public static function per_month(): string {
		return __( '/month', self::DOMAIN );
	}

	/**
	 * Volume unit of a plan.
	 *
	 * @return string
	 */
	public static function per_month_mail(): string {
		return __( 'e-mails per month', self::DOMAIN );
	}

	/**
	 * Help under the password field.
	 *
	 * @return string
	 */
	public static function password_hint(): string {
		return __( 'Leave it empty to keep the saved password. It is never displayed again.', self::DOMAIN );
	}

	/**
	 * Placeholder shown in the password field when a password is already stored.
	 *
	 * @return string
	 */
	public static function password_saved_placeholder(): string {
		return __( 'Saved — leave empty to keep', self::DOMAIN );
	}

	/**
	 * Label of the test action.
	 *
	 * @return string
	 */
	public static function test_label(): string {
		return __( 'Send test', self::DOMAIN );
	}

	/**
	 * Help under the test action.
	 *
	 * @return string
	 */
	public static function test_hint(): string {
		return __( 'The test uses the settings saved above, not what is on screen.', self::DOMAIN );
	}

	/**
	 * Label of the import action.
	 *
	 * @return string
	 */
	public static function import_label(): string {
		return __( 'Import Cloud SMTP', self::DOMAIN );
	}

	/**
	 * Every shared string, keyed for the block editor payload.
	 *
	 * The block draws elements instead of markup, so the warning arrives split
	 * into its heading and body.
	 *
	 * @return array<string,string>
	 */
	public static function for_block(): array {
		return array(
			'deliveryTitle' => self::delivery_title(),
			'deliveryDesc'  => self::delivery_desc(),
			'phpLabel'      => self::php_label(),
			'phpDesc'       => self::php_desc(),
			'smtpLabel'     => self::smtp_label(),
			'smtpDesc'      => self::smtp_desc(),
			'warningTitle'  => self::warning_title(),
			'warning'       => self::warning_text(),
			'plansTitle'    => self::plans_title(),
			'plansDesc'     => self::plans_desc(),
			'plansNote'     => self::plans_note(),
			'choosePlan'    => self::choose_plan(),
			'chosenPlan'    => self::chosen_plan(),
			'activePlan'    => self::active_plan(),
			'cancelPlan'    => self::cancel_plan(),
			'perMonth'      => self::per_month(),
			'perMonthMail'  => self::per_month_mail(),
			'passwordKept'  => self::password_hint(),
			'passwordSavedPlaceholder' => self::password_saved_placeholder(),
			'test'          => self::test_label(),
			'testHint'      => self::test_hint(),
			'import'        => self::import_label(),
		);
	}
}
