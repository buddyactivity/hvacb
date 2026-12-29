<?php
namespace HVACB\Loyalty;

use HVACB\Automation\WorkflowEvents;
use HVACB\Booking\BookingRepository;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Says, in plain words and in one place, why a booking line costs nothing or why a
 * booking total is lower than the services added up.
 *
 *  - The free first-booking service keeps its label on the saved booking line, so the
 *    admin, the emails and the invoice all read "... Free with your first booking (worth X)"
 *    instead of an unexplained zero.
 *  - The booking history gets one entry per reward given.
 *  - Customer emails say how much was saved (saved_text).
 *
 * The label is plain text on purpose: it needs no extra column and survives every place
 * that already copies a line name.
 */
final class RewardLabels {
	/** Separator that marks a reward-free line. Everything after it is the label. */
	const MARK = ' — Free with your first booking';

	/** Longest name the booking item column stores. */
	const MAX_NAME = 191;

	/** "AC Service" + 499 minor => "AC Service — Free with your first booking (worth ₹499.00)". */
	public static function free_name( string $name, int $worth_minor ): string {
		$suffix = self::MARK . ' (worth ' . Currency::format( max( 0, $worth_minor ), Currency::code() ) . ')';
		$room   = max( 10, self::MAX_NAME - self::length( $suffix ) );
		if ( self::length( $name ) > $room ) {
			$name = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, $room - 1 ) : substr( $name, 0, $room - 1 ) ) . '…';
		}
		return $name . $suffix;
	}

	/** Is this saved booking line the free first-booking service? */
	public static function is_free( array $item ): bool {
		return false !== strpos( (string) ( $item['product_name'] ?? '' ), self::MARK ) && 0 === (int) ( $item['line_minor'] ?? 0 );
	}

	/** The service name without the label. */
	public static function base_name( string $name ): string {
		$at = strpos( $name, self::MARK );
		return false === $at ? $name : substr( $name, 0, $at );
	}

	/**
	 * What the free line was worth, in minor units, read back from its label. Currency::format always
	 * writes a fixed number of decimals, so the digits of "₹1,499.00" are exactly 149900 minor units.
	 */
	public static function worth_minor( array $item ): int {
		if ( ! self::is_free( $item ) ) {
			return 0;
		}
		if ( ! preg_match( '/\(worth ([^)]*)\)/u', (string) $item['product_name'], $m ) ) {
			return 0;
		}
		return (int) preg_replace( '/\D+/', '', $m[1] );
	}

	/** Separator that marks a line a prepaid plan paid for. Everything after it is the label. */
	const COVER_MARK = ' — Covered by your plan';

	/** "AC Service" + 99900 minor => "AC Service — Covered by your plan (worth ₹999.00)". */
	public static function covered_name( string $name, int $cover_minor ): string {
		$name   = self::covered_base( $name );
		$suffix = self::COVER_MARK . ' (worth ' . Currency::format( max( 0, $cover_minor ), Currency::code() ) . ')';
		$room   = max( 10, self::MAX_NAME - self::length( $suffix ) );
		if ( self::length( $name ) > $room ) {
			$name = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $name, 0, $room - 1 ) : substr( $name, 0, $room - 1 ) ) . '…';
		}
		return $name . $suffix;
	}

	/** Is this saved booking line one a prepaid plan paid for (in whole or part)? */
	public static function is_covered( array $item ): bool {
		return false !== strpos( (string) ( $item['product_name'] ?? '' ), self::COVER_MARK );
	}

	/** The service name without the plan-cover label. */
	public static function covered_base( string $name ): string {
		$at = strpos( $name, self::COVER_MARK );
		return false === $at ? $name : substr( $name, 0, $at );
	}

	/** Total saved on a booking: free services at their worth, plus every discount except prepaid plan cover. */
	public static function savings_minor( array $booking, array $items ): int {
		$free = 0;
		foreach ( $items as $item ) {
			$free += self::worth_minor( (array) $item );
		}
		$discount = max( 0, (int) ( $booking['discount_minor'] ?? 0 ) - (int) ( $booking['plan_discount_minor'] ?? 0 ) );
		return $free + $discount;
	}

	/** Hooked to `hvacb_booking_created`: one history entry per reward the booking received. Idempotent. */
	public static function log_applied( $booking ): void {
		$booking = (array) $booking;
		if ( empty( $booking['id'] ) || ! empty( $booking['is_enquiry'] ) ) {
			return;
		}
		$cur   = (string) ( $booking['currency'] ?? Currency::code() );
		$items = ( new BookingRepository() )->items( (int) $booking['id'] );
		foreach ( $items as $item ) {
			if ( self::is_free( $item ) ) {
				WorkflowEvents::log(
					$booking, 'reward_free_service', __( 'Free first-booking service applied', 'hvacb' ),
					sprintf(
						/* translators: 1: service name, 2: its normal price */
						__( '%1$s was included free (worth %2$s). It is the customer\'s first booking, they chose to add the service, and their qualifying paid services passed the reward threshold.', 'hvacb' ),
						self::base_name( (string) $item['product_name'] ), Currency::format( self::worth_minor( $item ), $cur )
					),
					'v' . (int) $item['variant_id']
				);
			}
		}
		$plan = (int) ( $booking['plan_discount_minor'] ?? 0 );
		$off  = max( 0, (int) ( $booking['discount_minor'] ?? 0 ) - $plan );
		if ( $off > 0 ) {
			$points = (int) ( $booking['redeemed_points'] ?? 0 );
			$names  = self::applied_reward_names( (int) $booking['id'] );
			WorkflowEvents::log(
				$booking, 'reward_discount', __( 'Discount applied', 'hvacb' ),
				sprintf( __( 'The total is reduced by %s.', 'hvacb' ), Currency::format( $off, $cur ) )
					. ( $points > 0 ? ' ' . sprintf( __( '%d reward points were redeemed for it.', 'hvacb' ), $points ) : '' )
					. ' ' . ( $names
						? sprintf( /* translators: %s: reward names */ __( 'Applied: %s.', 'hvacb' ), implode( ', ', $names ) )
						: __( 'Reductions come from points, rewards, vouchers or a referral benefit; the order has the exact amounts.', 'hvacb' ) )
			);
		}
		if ( $plan > 0 ) {
			WorkflowEvents::log(
				$booking, 'plan_cover', __( 'Plan cover applied', 'hvacb' ),
				sprintf( __( 'The customer\'s service plan covers %s of this booking.', 'hvacb' ), Currency::format( $plan, $cur ) )
			);
		}
	}

	/**
	 * Plain words for a booking's reductions, for the invoice: a short label and a one-sentence reason.
	 * Plan cover is named as such; anything else is named after the rewards applied to the booking
	 * (falling back to "Reward points" or "Rewards and credits" when none is on record).
	 *
	 * @return array{label:string,reason:string}
	 */
	public static function discount_summary( int $booking_id, int $discount_minor, int $plan_minor, int $points, string $cur = '' ): array {
		$cur   = '' !== $cur ? $cur : Currency::code();
		$plan  = min( max( 0, $plan_minor ), max( 0, $discount_minor ) );
		$rest  = max( 0, $discount_minor - $plan );
		$parts = array();
		if ( $plan > 0 ) {
			$parts[] = array( __( 'Service plan cover', 'hvacb' ), $plan );
		}
		if ( $rest > 0 ) {
			$names   = self::applied_reward_names( $booking_id );
			$parts[] = array( $names ? implode( ' + ', $names ) : ( $points > 0 ? __( 'Reward points', 'hvacb' ) : __( 'Rewards and credits', 'hvacb' ) ), $rest );
		}
		$label  = array();
		$reason = array();
		foreach ( $parts as $p ) {
			$label[]  = $p[0];
			$reason[] = $p[0] . ' ' . Currency::format( (int) $p[1], $cur );
		}
		$label = implode( ' + ', $label );
		if ( self::length( $label ) > 80 ) {
			$label = ( function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 79 ) : substr( $label, 0, 79 ) ) . '…';
		}
		return array( 'label' => $label, 'reason' => implode( '; ', $reason ) );
	}

	/** Labels of the rewards applied to a booking, oldest first. Empty when there is no record. */
	public static function applied_reward_names( int $booking_id ): array {
		global $wpdb;
		if ( $booking_id < 1 || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return array();
		}
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT reward_label FROM {$wpdb->prefix}hvacb_growth_redemptions WHERE booking_id=%d AND status IN ('applied','redeemed') ORDER BY id", $booking_id
		) );
		return array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) $rows ) ) ) );
	}

	/** What to tell the customer they saved, formatted, or '' when nothing was saved. */
	public static function saved_text( array $booking, array $items ): string {
		$saved = self::savings_minor( $booking, $items );
		return $saved > 0 ? Currency::format( $saved, (string) ( $booking['currency'] ?? Currency::code() ) ) : '';
	}

	private static function length( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s ) : strlen( $s );
	}
}
