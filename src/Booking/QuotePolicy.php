<?php
namespace HVACB\Booking;

use HVACB\Admin\Bookings\Scope;
use HVACB\Core\AccessControl;

defined( 'ABSPATH' ) || exit;

/**
 * Quote sending policy. The business owner configures one set of rules on
 * Booking Rules; staff can draft any quote, but cannot send unsupported
 * discounts, markups, changed scopes or custom labour without manager review.
 *
 * "Manager review" is performed when a manager/owner sends the exact saved
 * revision. The audit log records that actor and revision. No extra approval
 * form is needed for small businesses.
 */
final class QuotePolicy {
	const OPTION = 'hvacb_quote_policy';

	public static function settings(): array {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'staff_can_send' => ! empty( $raw['staff_can_send'] ),
			'staff_max_discount_pct' => max( 0, min( 100, (int) ( $raw['staff_max_discount_pct'] ?? 10 ) ) ),
			'staff_max_markup_pct' => max( 0, min( 100, (int) ( $raw['staff_max_markup_pct'] ?? 25 ) ) ),
		);
	}

	/** Owner/manager controlled; never accepts client-supplied policy values in booking APIs. */
	public static function save_from_post( array $posted ): void {
		if ( ! current_user_can( 'hvacb_manage_settings' ) ) { return;
		}
		$settings = array(
			'staff_can_send' => ! empty( $posted['quote_staff_can_send'] ) ? 1 : 0,
			'staff_max_discount_pct' => max( 0, min( 100, (int) ( $posted['quote_staff_max_discount_pct'] ?? 10 ) ) ),
			'staff_max_markup_pct' => max( 0, min( 100, (int) ( $posted['quote_staff_max_markup_pct'] ?? 25 ) ) ),
		);
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * Evaluate the current SAVED quote, not the POST values. This assessment
	 * is a staff autonomy policy, not a total tax or checkout calculation.
	 * Every change of quoted scope is manager-reviewed by default.
	 */
	public static function assessment( array $booking, array $quote, ?array $policy = null ): array {
		$policy = $policy ?? self::settings();
		$reasons = array();
		if ( (int) ( $quote['booking_id'] ?? 0 ) !== (int) ( $booking['id'] ?? 0 )
			|| (int) ( $quote['business_id'] ?? 0 ) !== (int) ( $booking['business_id'] ?? 0 ) ) {
			return array( 'staff_eligible' => false, 'reasons' => array( 'Quotation and booking do not match.' ) );
		}
		if ( QuoteOptions::enabled( $quote ) ) {
			return array( 'staff_eligible' => false, 'reasons' => array( 'Multiple quote alternatives require a manager to review and send.' ) );
		}
		$quote_lines = QuoteDrafts::lines( $quote );
		if ( ! $quote_lines ) {
			return array( 'staff_eligible' => false, 'reasons' => array( 'Quotation is empty.' ) );
		}

		$original = array();
		foreach ( ( new BookingRepository() )->items( (int) $booking['id'] ) as $item ) {
			$key = (int) ( $item['variant_id'] ?? 0 );
			$original[$key] = (int) ( $original[$key] ?? 0 ) + (int) ( $item['quantity'] ?? 0 );
		}
		$scope = array();
		foreach ( $quote_lines as $item ) {
			if ( 'custom' === (string) ( $item['kind'] ?? '' ) ) {
				$reasons['custom'] = 'One-off labour or parts require manager review.';
				continue;
			}
			$key = (int) ( $item['variation_id'] ?? 0 );
			$qty = (int) ( $item['quantity'] ?? 0 );
			$unit = (int) ( $item['unit_minor'] ?? -1 );
			$catalogue = (int) ( $item['catalogue_minor'] ?? 0 );
			if ( $key < 1 || $qty < 1 || $unit < 0 || $catalogue < 1 ) {
				$reasons['invalid'] = 'A line has no valid catalogue reference for a staff price exception.';
				continue;
			}
			$scope[$key] = (int) ( $scope[$key] ?? 0 ) + $qty;
			$discount_pct = 100 * max( 0, $catalogue - $unit ) / $catalogue;
			$markup_pct = 100 * max( 0, $unit - $catalogue ) / $catalogue;
			if ( $discount_pct > (int) $policy['staff_max_discount_pct'] + 0.000001 ) {
				$reasons['discount'] = sprintf( 'A line exceeds the %d%% staff discount limit.', (int) $policy['staff_max_discount_pct'] );
			}
			if ( $markup_pct > (int) $policy['staff_max_markup_pct'] + 0.000001 ) {
				$reasons['markup'] = sprintf( 'A line exceeds the %d%% staff price-increase limit.', (int) $policy['staff_max_markup_pct'] );
			}
		}
		ksort( $original, SORT_NUMERIC );
		ksort( $scope, SORT_NUMERIC );
		if ( $original !== $scope ) {
			$reasons['scope'] = 'Added, removed or changed service quantities require manager review.';
		}
		return array( 'staff_eligible' => empty( $reasons ), 'reasons' => array_values( $reasons ) );
	}

	/**
	 * Scope and configured autonomy are checked at the point of SEND, never
	 * inferred from whether the Send button was visible in a stale browser tab.
	 */
	public static function can_send( array $booking, array $quote, int $actor ) {
		if ( $actor < 1 || $actor !== get_current_user_id()
			|| ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return new \WP_Error( 'quote_permission_denied', __( 'You cannot send this quotation.', 'hvacb' ) );
		}
		if ( (int) ( $quote['booking_id'] ?? 0 ) !== (int) ( $booking['id'] ?? 0 )
			|| (int) ( $quote['business_id'] ?? 0 ) !== (int) ( $booking['business_id'] ?? 0 ) ) {
			return new \WP_Error( 'quote_tenant_mismatch', __( 'Quotation does not belong to this booking.', 'hvacb' ) );
		}
		if ( ! Scope::can_see( $booking ) ) {
			return new \WP_Error( 'quote_not_assigned', __( 'This booking is not assigned to you.', 'hvacb' ) );
		}
		if ( current_user_can( 'hvacb_manage_settings' ) ) { return true;
		}
		$user = wp_get_current_user();
		if ( ! in_array( AccessControl::STAFF_ROLE, (array) $user->roles, true ) ) {
			return new \WP_Error( 'quote_staff_role_required', __( 'A manager must review this quotation.', 'hvacb' ) );
		}
		$policy = self::settings();
		if ( ! $policy['staff_can_send'] ) {
			return new \WP_Error( 'quote_manager_review_required', __( 'The business requires a manager to review and send quotations.', 'hvacb' ) );
		}
		$assessment = self::assessment( $booking, $quote, $policy );
		if ( ! $assessment['staff_eligible'] ) {
			return new \WP_Error( 'quote_manager_review_required', implode( ' ', $assessment['reasons'] ) );
		}
		return true;
	}
}
