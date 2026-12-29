<?php
namespace HVACB\Loyalty;

use HVACB\Support\EmailVerification;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Who may apply a customer's benefits (points, vouchers, a service plan, the
 * first-booking gift) on a booking a team member is typing.
 *
 * The owner chooses once, under Team:
 *  - customer_code (default): the customer proves the email with the normal
 *    booking one-time code; benefits then unlock exactly as they do in the
 *    customer's own browser.
 *  - trusted_team: an authorized team member applies benefits directly for
 *    the customer they identified; asking for the code stays optional.
 *
 * Every staff-applied benefit is recorded in the booking activity either way.
 */
final class StaffBenefits {
	const OPTION = 'hvacb_staff_benefits_auth';

	const CUSTOMER_CODE = 'customer_code';
	const TRUSTED_TEAM  = 'trusted_team';

	/** The owner's choice; anything unknown falls back to the safe default. */
	public static function mode(): string {
		return self::TRUSTED_TEAM === get_option( self::OPTION, self::CUSTOMER_CODE ) ? self::TRUSTED_TEAM : self::CUSTOMER_CODE;
	}

	public static function trusted(): bool {
		return self::TRUSTED_TEAM === self::mode();
	}

	/**
	 * May THIS logged-in team member apply benefits for this customer email now?
	 * Trusted team: yes (the owner authorized the team; an empty email still
	 * allows a phone-only plan). Customer code: only once the customer proved
	 * this email with the normal booking one-time code in this browser.
	 */
	public static function authorized( string $email ): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return false;
		}
		if ( self::trusted() ) {
			return true;
		}
		$email = strtolower( trim( sanitize_email( $email ) ) );
		return '' !== $email && is_email( $email ) && EmailVerification::is_verified( 'booking', $email );
	}

	/**
	 * Record what a team member applied, on the booking's own activity trail.
	 * Append-only and best-effort: a logging problem never blocks the booking.
	 */
	public static function log_applied( array $booking, int $actor_user_id ): void {
		try {
			$bits = array();
			if ( (int) ( $booking['redeemed_points'] ?? 0 ) > 0 ) {
				$bits[] = sprintf( '%d points redeemed', (int) $booking['redeemed_points'] );
			}
			if ( (int) ( $booking['entitlement_id'] ?? 0 ) > 0 ) {
				$bits[] = sprintf( 'service plan #%d used (%d unit(s))', (int) $booking['entitlement_id'], (int) ( $booking['entitlement_units'] ?? 0 ) );
			}
			$discount = (int) ( $booking['discount_minor'] ?? 0 );
			if ( $discount > 0 && ! $bits ) {
				$bits[] = 'a reward discount applied';
			}
			if ( ! $bits ) {
				return;
			}
			$user = get_userdata( $actor_user_id );
			$who  = $user ? (string) $user->display_name : ( 'user #' . $actor_user_id );
			global $wpdb;
			$wpdb->insert( $wpdb->prefix . 'hvacb_booking_activity', array(
				'business_id' => (int) ( $booking['business_id'] ?? 0 ),
				'booking_id'  => (int) ( $booking['id'] ?? 0 ),
				'dedupe_key'  => 'staff-benefit:' . (int) ( $booking['id'] ?? 0 ),
				'event_type'  => 'staff_benefit_applied',
				'title'       => 'Benefits applied by ' . sanitize_text_field( $who ),
				'message'     => 'Applied with the booking (' . ( self::trusted() ? 'owner trusts the team' : 'customer-verified email' ) . '): ' . implode( '; ', $bits ) . '.',
				'created_at'  => current_time( 'mysql', true ),
			) );
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
