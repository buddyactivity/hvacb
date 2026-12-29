<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRules;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: may the invoice go to the customer now, wait, or is there nothing to send? */
final class InvoiceRules {
	const SEND = 'send';
	const HOLD = 'hold';
	const SKIP = 'skip';

	/**
	 * An invoice goes only to a real address on a real order. While the address is unconfirmed it waits, and
	 * is released when the customer confirms. Receipts, reminders and updates are not affected by this.
	 */
	public static function decide( array $b, bool $verified, bool $hold_on ): string {
		$email = strtolower( trim( (string) ( $b['customer_email'] ?? '' ) ) );
		if ( '' === $email || BookingRules::is_sentinel( $email ) || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return self::SKIP;
		}
		if ( ! empty( $b['is_test'] ) || ! empty( $b['is_enquiry'] ) || 'success' !== ( $b['status'] ?? '' ) || (int) ( $b['total_minor'] ?? 0 ) < 1 ) {
			return self::SKIP;
		}
		return $hold_on && ! $verified && empty( $b['email_verified'] ) ? self::HOLD : self::SEND;
	}
}
