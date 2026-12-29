<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Enquiry bookings: the customer or team asks for a service whose price is not final, so no order is made
 * yet. Staff price it and create the order from the booking. Pure rules, no WordPress calls.
 */
final class EnquiryRules {
	const MAX_QTY = 20;

	/**
	 * @param bool  $has_estimate any line is priced as an estimate
	 * @param bool  $staff_entry  placed by the team for a customer
	 * @param array $settings     enquiry_estimates, enquiry_team (booleans)
	 */
	public static function applies( bool $has_estimate, bool $staff_entry, array $settings ): bool {
		if ( $has_estimate && ! empty( $settings['enquiry_estimates'] ) ) {
			return true;
		}
		return $staff_entry && ! empty( $settings['enquiry_team'] );
	}


}
