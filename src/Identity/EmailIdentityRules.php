<?php
namespace HVACB\Identity;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Rules for confirming a customer's email by one click. Pure: no WordPress calls beyond translation. */
final class EmailIdentityRules {

	/** Should this booking get a "Confirm your email" message? Real address, not yet verified, a live non-test booking. */
	public static function needs_confirmation( array $b ): bool {
		$email = trim( (string) ( $b['customer_email'] ?? '' ) );
		if ( '' === $email || false === strpos( $email, '@' ) || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			return false;
		}
		return empty( $b['email_verified'] ) && empty( $b['is_test'] ) && ! in_array( (string) ( $b['status'] ?? '' ), array( 'cancelled', 'failed' ), true );
	}

	/**
	 * @param array $v name, business, link, portal (bool: the business has set up a customer portal)
	 * @return array{subject:string,html:string}
	 */
	public static function mail( array $v ): array {
		$h     = static function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
		$lines = array( __( 'invoices and receipts', 'hvacb' ), __( 'updates about your booking', 'hvacb' ) );
		if ( ! empty( $v['portal'] ) ) {
			$lines[] = __( 'loyalty points', 'hvacb' );
		}
		$html  = '<p>' . $h( sprintf( __( 'Hello %s,', 'hvacb' ), '' !== trim( (string) $v['name'] ) ? $v['name'] : __( 'there', 'hvacb' ) ) ) . '</p>';
		$html .= '<p>' . $h( __( 'Please confirm your email address so we can send you:', 'hvacb' ) ) . '</p><ul>';
		foreach ( $lines as $l ) {
			$html .= '<li>' . $h( $l ) . '</li>';
		}
		$html .= '</ul><p><a href="' . $h( $v['link'] ) . '" style="display:inline-block;padding:12px 22px;background:#1d4ed8;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600">' . $h( __( 'Confirm my email', 'hvacb' ) ) . '</a></p>';
		$html .= '<p>' . $h( __( 'If you did not make this booking, you can ignore this email.', 'hvacb' ) ) . '</p><p>' . $h( $v['business'] ) . '</p>';
		return array( 'subject' => __( 'Confirm your email to get your booking updates', 'hvacb' ), 'html' => $html );
	}

	/**
	 * Which Bit CRM contact keeps the email once it is confirmed, and what moves. Contacts are never deleted.
	 *
	 * @param int   $owner_contact the contact that already owns this email in Bit CRM, or 0
	 * @param int[] $booking_contacts contact ids on this customer's bookings
	 * @return array{target:int,set_email:bool,relink:int[]}
	 */
	public static function crm_plan( int $owner_contact, array $booking_contacts ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_contacts ) ) ) );
		if ( $owner_contact > 0 ) {
			return array( 'target' => $owner_contact, 'set_email' => false, 'relink' => array_values( array_diff( $ids, array( $owner_contact ) ) ) );
		}
		if ( ! $ids ) {
			return array( 'target' => 0, 'set_email' => false, 'relink' => array() );
		}
		return array( 'target' => $ids[0], 'set_email' => true, 'relink' => array_slice( $ids, 1 ) );
	}
}
