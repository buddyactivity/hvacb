<?php
/**
 * Keeps an "introduction" design and the native record looking like one email.
 *
 * Invoice, payment, points, plan and reward emails may carry an owner-approved design, but the design is only an
 * introduction: the real figures, dates and links must stay in the native message. The contracts append that native
 * message under the design, and the native message is a full email (header, content, footer), so the customer used
 * to see two headers. After the contracts have merged, this class cuts the native message down to its content and
 * sets it directly under the design, followed by one footer.
 *
 * It changes layout only. It reads nothing, sends nothing, and when anything is not exactly as expected it returns
 * the HTML it was given. It also gives every kit email a plain-text alternative, and can attach one calendar file
 * to the very next email.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EmailRecordMerge {

	private static $on = false;

	/** A calendar file waiting to ride on the next email, or ''. */
	private static $ics = '';

	/** Attach to every sender's final filter, once. Late priority: after the contracts have merged. */
	public static function ensure(): void {
		if ( self::$on || ! function_exists( 'add_filter' ) ) {
			return;
		}
		self::$on = true;
		add_action( 'phpmailer_init', array( __CLASS__, 'add_plain_text' ) );
		if ( function_exists( 'did_action' ) && did_action( 'init' ) ) {
			EmailDesignSeed::maybe_run();
		} else {
			EmailDesignSeed::register();
		}
		add_filter( 'hvacb_booking_email', array( __CLASS__, 'on_mail' ), 1000100, 4 );
		add_filter( 'hvacb_plan_email_wrapped', array( __CLASS__, 'on_mail' ), 1000, 4 );
		add_filter( 'hvacb_expiry_email_wrapped', array( __CLASS__, 'on_mail' ), 1000, 3 );
		add_filter( 'hvacb_reward_card_email_wrapped', array( __CLASS__, 'on_mail' ), 1000, 3 );
		add_filter( 'hvacb_account_reward_wrapped', array( __CLASS__, 'on_html' ), 1000, 4 );
	}

	/** Queue (or with '' clear) the calendar file for the next email only. */
	public static function attach_ics( string $ics ): void {
		self::$ics = $ics;
	}

	/**
	 * Gives every email made from the kit a plain-text alternative, and adds the queued calendar file.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer
	 */
	public static function add_plain_text( $mailer ): void {
		if ( ! is_object( $mailer ) ) {
			return;
		}
		if ( 'text/html' === ( $mailer->ContentType ?? '' ) && is_string( $mailer->Body ?? null ) && false !== strpos( $mailer->Body, EmailKit::MARK ) && '' === (string) ( $mailer->AltBody ?? '' ) ) {
			$mailer->AltBody = EmailKit::plain( $mailer->Body );
		}
		if ( '' !== self::$ics && method_exists( $mailer, 'addStringAttachment' ) ) {
			try {
				$mailer->addStringAttachment( self::$ics, 'appointment.ics', 'base64', 'text/calendar; charset=utf-8; method=PUBLISH' );
			} catch ( \Throwable $e ) {
				// the email goes without the calendar file rather than not at all
			}
			self::$ics = '';
		}
	}

	/** @param mixed $mail array with 'html' */
	public static function on_mail( $mail ) {
		if ( is_array( $mail ) && is_string( $mail['html'] ?? null ) ) {
			$mail['html'] = self::tidy( $mail['html'] );
		}
		return $mail;
	}

	/** @param mixed $html */
	public static function on_html( $html ) {
		return is_string( $html ) ? self::tidy( $html ) : $html;
	}

	/**
	 * Design on top, native record below it, one footer. Returns $html unchanged unless a design really was merged
	 * (the contracts mark the native block they append with a data-hvacb-native attribute).
	 */
	public static function tidy( string $html ): string {
		$a = strpos( $html, TransactionalLayout::RECORD_OPEN );
		$b = strrpos( $html, TransactionalLayout::RECORD_CLOSE );
		if ( false === $a || false === $b || $b < $a ) {
			return $html;
		}
		$before = substr( $html, 0, $a );
		$div    = strripos( $before, '<div' );
		if ( false === $div || false === strpos( substr( $before, $div ), 'data-hvacb-native' ) ) {
			return $html; // no design was merged: this is the plain native email
		}
		$record = substr( $html, $a + strlen( TransactionalLayout::RECORD_OPEN ), $b - $a - strlen( TransactionalLayout::RECORD_OPEN ) );
		if ( '' === trim( $record ) ) {
			return $html;
		}
		$top = substr( $html, 0, $div );
		return $top . EmailKit::standalone( $record, EmailCopy::brand( array() ) ) . '</body></html>';
	}
}
