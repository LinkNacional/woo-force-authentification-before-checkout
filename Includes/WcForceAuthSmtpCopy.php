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
	 * Title of the delivery choice block.
	 *
	 * @return string
	 */
	public static function delivery_title(): string {
		return __( 'Delivery options', 'woo-force-authentification-before-checkout' );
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
		return __( 'Choose how WordPress delivers your e-mails.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the native mailer option.
	 *
	 * @return string
	 */
	public static function php_label(): string {
		return __( 'WordPress default', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Description of the native mailer option.
	 *
	 * @return string
	 */
	public static function php_desc(): string {
		return __( 'Delivered by the native PHP mailer. There is no domain authentication.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the authenticated SMTP option.
	 *
	 * @return string
	 */
	public static function smtp_label(): string {
		return __( 'Authenticated SMTP', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Description of the authenticated SMTP option.
	 *
	 * @return string
	 */
	public static function smtp_desc(): string {
		return __( 'Delivered through authenticated SMTP, with a validated domain.', 'woo-force-authentification-before-checkout' );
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
		return __( 'Using the native PHP mail() function', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Body of the notice shown while the native mailer is in use.
	 *
	 * @return string
	 */
	public static function warning_text(): string {
		return __( 'There is no SMTP authentication in this configuration. Messages sent this way have a high chance of landing in spam. Select Authenticated SMTP to configure a reliable service.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Title above the plan cards.
	 *
	 * @return string
	 */
	public static function plans_title(): string {
		return __( 'Cloud SMTP plans', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Explanation above the plan cards.
	 *
	 * @return string
	 */
	public static function plans_desc(): string {
		return __( 'Every plan includes an authenticated domain with SPF, DKIM and DMARC, plus delivery reports.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Header note of the plans card: the DNS step the customer has to confirm.
	 *
	 * @return string
	 */
	public static function plans_sub(): string {
		return __( 'To finish the setup you need access to the DNS manager to confirm the domain — spam is not allowed.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Footnote under the plan cards.
	 *
	 * @return string
	 */
	public static function plans_note(): string {
		return __( 'After filling in the form and clicking the button, you will be redirected to the Link Nacional checkout to finish the purchase.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the plan action.
	 *
	 * @return string
	 */
	public static function choose_plan(): string {
		return __( 'Choose plan', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label above the cards once a plan is chosen.
	 *
	 * @return string
	 */
	public static function chosen_plan(): string {
		return __( 'Chosen plan', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the locked button on the card that is already in use.
	 *
	 * @return string
	 */
	public static function active_plan(): string {
		return __( 'Active plan', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the control that clears the chosen plan.
	 *
	 * @return string
	 */
	public static function cancel_plan(): string {
		return __( 'Cancel plan', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the switch that shows or hides the SMTP plan cards.
	 *
	 * @return string
	 */
	public static function switch_plans(): string {
		return __( 'Show SMTP plans', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the switch while the SMTP plan cards are visible.
	 *
	 * @return string
	 */
	public static function hide_plans(): string {
		return __( 'Hide SMTP plans', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the control that goes back to the checkout after a purchase
	 * attempt, shown only as a last resort next to the plans switch.
	 *
	 * @return string
	 */
	public static function finish_order(): string {
		return __( 'Finish Order', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the link that opens the Link Nacional account.
	 *
	 * @return string
	 */
	public static function view_details(): string {
		return __( 'View plans', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Price period of a plan.
	 *
	 * @return string
	 */
	public static function per_month(): string {
		return __( '/month', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Volume unit of a plan.
	 *
	 * @return string
	 */
	public static function per_month_mail(): string {
		return __( 'e-mails per month', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Help under the password field.
	 *
	 * @return string
	 */
	public static function password_hint(): string {
		return __( 'Leave it empty to keep the saved password. It is never displayed again.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Placeholder shown in the password field when a password is already stored.
	 *
	 * @return string
	 */
	public static function password_saved_placeholder(): string {
		return __( 'Saved — leave empty to keep', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the test action.
	 *
	 * @return string
	 */
	public static function test_label(): string {
		return __( 'Send test', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Help under the test action.
	 *
	 * @return string
	 */
	public static function test_hint(): string {
		return __( 'The test uses the settings saved above, not what is on screen.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Title of the source choice block shown when an external SMTP is detected.
	 *
	 * @return string
	 */
	public static function source_title(): string {
		return __( 'SMTP source', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Explanation of the source choice block.
	 *
	 * @return string
	 */
	public static function source_desc(): string {
		return __( 'Choose where the authenticated SMTP comes from.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the external SMTP option.
	 *
	 * @return string
	 */
	public static function external_source_label(): string {
		return __( 'External SMTP', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Description of the external SMTP option.
	 *
	 * @return string
	 */
	public static function external_source_desc(): string {
		return __( 'Keep the plugin already configured on this site.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Label of the Cloud SMTP option.
	 *
	 * @return string
	 */
	public static function cloud_source_label(): string {
		return __( 'Cloud SMTP', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Description of the Cloud SMTP option.
	 *
	 * @return string
	 */
	public static function cloud_source_desc(): string {
		return __( 'Use a professional SMTP plan with authentication.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Description of the Cloud SMTP credentials block.
	 *
	 * Kept apart from the option sentence: the block below the choice explains
	 * what to fill in, instead of repeating the same line twice on the screen.
	 *
	 * @return string
	 */
	public static function cloud_block_desc(): string {
		return __( 'Fill in the credentials delivered with your professional SMTP plan.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Subtitle of the Cloud SMTP credentials card header.
	 *
	 * @return string
	 */
	public static function cloud_block_sub(): string {
		return __( 'Host, user, password and port for the chosen plan.', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Heading of the notice shown when another SMTP plugin is active.
	 *
	 * @return string
	 */
	public static function external_title(): string {
		return __( 'Another SMTP plugin is active', 'woo-force-authentification-before-checkout' );
	}

	/**
	 * Body of the notice shown when another SMTP plugin is active.
	 *
	 * @param string $names Name(s) of the detected plugin(s), ready to print.
	 * @return string
	 */
	public static function external_text( string $names = '' ): string {
		if ( '' === $names ) {
			return __( 'This site already has an SMTP plugin configured. Finish the configuration in that plugin, or deactivate it to fill in the credentials here instead.', 'woo-force-authentification-before-checkout' );
		}

		return sprintf(
			/* translators: %s: name of the SMTP plugin already active. */
			__( '%s is already configured on this site. Finish the configuration in that plugin, or deactivate it to fill in the credentials here instead.', 'woo-force-authentification-before-checkout' ),
			$names
		);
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
			'plansSub'      => self::plans_sub(),
			'plansNote'     => self::plans_note(),
			'choosePlan'    => self::choose_plan(),
			'chosenPlan'    => self::chosen_plan(),
			'activePlan'    => self::active_plan(),
			'cancelPlan'    => self::cancel_plan(),
			'viewDetails'   => self::view_details(),
			'switchPlans'   => self::switch_plans(),
			'switchPlansHide' => self::hide_plans(),
			'finishOrder'   => self::finish_order(),
			'perMonth'      => self::per_month(),
			'perMonthMail'  => self::per_month_mail(),
			'passwordKept'  => self::password_hint(),
			'passwordSavedPlaceholder' => self::password_saved_placeholder(),
			'test'          => self::test_label(),
			'testHint'      => self::test_hint(),
			'sourceTitle'   => self::source_title(),
			'sourceDesc'    => self::source_desc(),
			'sourceExternal' => self::external_source_label(),
			'sourceExternalDesc' => self::external_source_desc(),
			'sourceCloud'   => self::cloud_source_label(),
			'sourceCloudDesc' => self::cloud_source_desc(),
			'externalTitle' => self::external_title(),
			'externalText'  => self::external_text(),
		);
	}
}
