<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Contract for FluentCart 2.2.0 admin-order subscriptions.
 * One recurring variation per checkout, quantity 1. FluentCart's
 * AdminOrderProcessor::prepareSubscriptionData() only creates ONE native
 * Subscription for an order. Refuse ambiguous mixed carts before reserving
 * a booking or creating any native money record.
 */
final class SubscriptionCartRules {
	/** @return array|\WP_Error {recurring:bool,variation_id:int} */
	public static function classify( array $lines ) {
		$recurring = array_values( array_filter( $lines, static function ( $l ) {
			return 'subscription' === (string) ( $l['pricing_mode'] ?? '' );
		} ) );
		if ( ! $recurring ) {
			return array( 'recurring' => false, 'variation_id' => 0 );
		}
		if ( count( $recurring ) !== 1 || count( $lines ) !== 1
			|| (int) ( $recurring[0]['quantity'] ?? 0 ) !== 1 ) {
			return new \WP_Error( 'subscription_cart_limit', 'Purchase one recurring subscription variation per booking. Other services can be booked separately.' );
		}
		return array( 'recurring' => true, 'variation_id' => (int) $recurring[0]['variant_id'] );
	}

	/** A plan/points entitlement must not discount future subscription cycles. */
	public static function validate_discounts( bool $recurring, array $data ) {
		if ( $recurring && ( ! empty( $data['plan_entitlement_id'] ) || ! empty( $data['redeem_points'] ) ) ) {
			return new \WP_Error( 'subscription_discounts_unavailable', 'Use plans or loyalty points on individual bookings, not on a recurring subscription.' );
		}
		return true;
	}
}
