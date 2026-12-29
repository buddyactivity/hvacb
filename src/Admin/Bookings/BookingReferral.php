<?php
namespace HVACB\Admin\Bookings;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The referral part of the "Loyalty and plan" card. A booking has a referral only when a customer booked with a friend's
 * referral code; this booking is then the friend's booking, and both the referrer's and the friend's reward belong to it.
 * Prints nothing for any other booking. Read-only.
 */
final class BookingReferral {

	private const PRE = 'hvacb_referral_';

	/** @return array|null null when this booking was not referred */
	public static function for_booking( int $booking_id ): ?array {
		global $wpdb;
		$pre = $wpdb->prefix;
		$ref = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT * FROM {$pre}hvacb_referral_attributions WHERE booking_id = %d ORDER BY id DESC LIMIT 1",
			$booking_id
		), ARRAY_A );
		if ( ! $ref ) {
			return null;
		}
		$rid      = (int) $ref['id'];
		$status   = (string) $ref['status'];
		$snapshot = json_decode( (string) $ref['benefit_snapshot'], true );
		$snapshot = is_array( $snapshot ) ? $snapshot : array();
		$reversed = 'reversed' === $status;

		$user     = (int) $ref['referrer_user_id'] > 0 ? get_userdata( (int) $ref['referrer_user_id'] ) : false;
		$referrer = $user ? (string) $user->display_name : __( 'a customer', 'hvacb' );

		$chips = array(
			'pending'               => array( 'wait', __( 'Waiting: the booking must be completed and paid', 'hvacb' ) ),
			'qualified'             => array( 'good', __( 'Reward given', 'hvacb' ) ),
			'manual_review'         => array( 'warn', __( 'Needs a check', 'hvacb' ) ),
			'refund_review'         => array( 'warn', __( 'Refund review', 'hvacb' ) ),
			'partial_refund_review' => array( 'warn', __( 'Partial refund review', 'hvacb' ) ),
			'reversed'              => array( 'muted', __( 'Taken back after a refund', 'hvacb' ) ),
		);
		$chip = $chips[ $status ] ?? array( 'muted', ucfirst( str_replace( '_', ' ', $status ) ) );

		$sides = array();
		foreach ( array( 'referrer' => __( 'Reward for the person who referred', 'hvacb' ), 'friend' => __( 'Reward for this customer', 'hvacb' ) ) as $side => $title ) {
			$row = self::side( $side, $title, $rid, is_array( $snapshot[ $side ] ?? null ) ? $snapshot[ $side ] : array(), $reversed );
			if ( $row ) {
				$sides[] = $row;
			}
		}

		return array( 'referrer' => $referrer, 'chip' => $chip, 'sides' => $sides );
	}

	/** What was promised, and whether it has been given. */
	private static function side( string $side, string $title, int $rid, array $b, bool $reversed ): ?array {
		global $wpdb;
		$pre = $wpdb->prefix;
		$key = 'referrer' === $side ? self::PRE . $rid : self::PRE . 'friend_' . $rid;

		$event   = $wpdb->get_row( $wpdb->prepare( "SELECT status, points FROM {$pre}hvacb_growth_events WHERE event_key = %s LIMIT 1", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$voucher = $wpdb->get_row( $wpdb->prepare( "SELECT status, reward_type, reward_label FROM {$pre}hvacb_growth_redemptions WHERE redemption_key = %s LIMIT 1", $key . '_voucher' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$kind = (string) ( $b['kind'] ?? '' );
		if ( '' === $kind ) { // an older record without saved terms: say what was actually given
			$kind = $event ? 'points' : '';
		}
		if ( '' === $kind ) {
			return null;
		}

		$what  = '';
		$state = 'wait';
		$chip  = __( 'Not given yet', 'hvacb' );

		if ( 'friend' === $side && in_array( $kind, array( 'amount', 'percentage' ), true ) ) {
			// The friend's first-order discount is taken off the price at checkout.
			$what  = 'amount' === $kind
				? sprintf( /* translators: %s: amount */ __( '%s off this booking', 'hvacb' ), Currency::show( (int) round( (float) ( $b['amount'] ?? 0 ) * 100 ) ) )
				: sprintf( /* translators: 1: percent, 2: amount */ __( '%1$s%% off this booking, up to %2$s', 'hvacb' ), rtrim( rtrim( number_format( (float) ( $b['percent'] ?? 0 ), 2, '.', '' ), '0' ), '.' ), Currency::show( (int) round( (float) ( $b['cap'] ?? 0 ) * 100 ) ) );
			$state = 'good';
			$chip  = __( 'Applied at checkout', 'hvacb' );
		} elseif ( 'points' === $kind ) {
			$pts   = $event ? (int) $event['points'] : (int) ( $b['points'] ?? 0 );
			$what  = '+' . number_format_i18n( $pts ) . ' ' . ( 1 === $pts ? __( 'point', 'hvacb' ) : __( 'points', 'hvacb' ) );
			if ( $event ) {
				$es = (string) $event['status'];
				if ( 'processed' === $es ) {
					$state = 'good';
					$chip  = __( 'Added', 'hvacb' );
				} elseif ( in_array( $es, array( 'pending_user', 'pending_reward' ), true ) ) {
					$chip = __( 'Waiting for account', 'hvacb' );
				} elseif ( 'held_refund_review' === $es ) {
					$state = 'warn';
					$chip  = __( 'On hold', 'hvacb' );
				} else {
					$state = 'muted';
					$chip  = __( 'Cancelled', 'hvacb' );
				}
			}
		} else {
			if ( 'amount' === $kind ) {
				$what = sprintf( /* translators: %s: amount */ __( '%s off voucher', 'hvacb' ), Currency::show( (int) round( (float) ( $b['amount'] ?? 0 ) * 100 ) ) );
			} elseif ( 'percentage' === $kind ) {
				$what = sprintf( /* translators: 1: percent, 2: amount */ __( '%1$s%% off voucher, up to %2$s', 'hvacb' ), rtrim( rtrim( number_format( (float) ( $b['percent'] ?? 0 ), 2, '.', '' ), '0' ), '.' ), Currency::show( (int) round( (float) ( $b['cap'] ?? 0 ) * 100 ) ) );
			} else {
				$what = __( 'Free service voucher', 'hvacb' );
			}
			if ( $voucher ) {
				$vs  = (string) $voucher['status'];
				$map = array( 'issued' => array( 'good', __( 'Ready to use', 'hvacb' ) ), 'applied' => array( 'wait', __( 'On a booking', 'hvacb' ) ), 'used' => array( 'good', __( 'Used', 'hvacb' ) ) );
				$set = $map[ $vs ] ?? array( 'muted', __( 'Cancelled', 'hvacb' ) );
				$state = $set[0];
				$chip  = $set[1];
			}
		}

		if ( $reversed ) {
			$state = 'muted';
			$chip  = __( 'Taken back after a refund', 'hvacb' );
		}
		return array( 'title' => $title, 'what' => $what, 'state' => $state, 'chip' => $chip );
	}

	/** Prints the referral panel, or nothing. Everything is escaped here. */
	public static function render( int $booking_id ): void {
		$r = self::for_booking( $booking_id );
		if ( ! $r ) {
			return;
		}
		echo '<div class="hvacb-lc-ref"><div class="hvacb-lc-ref-head"><h3>' . esc_html__( 'Referral', 'hvacb' ) . '</h3><span class="hvacb-lc-chip is-' . esc_attr( $r['chip'][0] ) . '">' . esc_html( $r['chip'][1] ) . '</span></div>';
		echo '<p class="hvacb-lc-ref-lead">' . esc_html( sprintf( /* translators: %s: name */ __( 'This customer was referred by %s.', 'hvacb' ), $r['referrer'] ) ) . '</p><ul>';
		foreach ( $r['sides'] as $s ) {
			echo '<li class="hvacb-lc-row"><div class="hvacb-lc-what"><strong>' . esc_html( $s['title'] ) . '</strong><small>' . esc_html( $s['what'] ) . '</small></div>' .
				'<div class="hvacb-lc-val is-' . esc_attr( $s['state'] ) . '"><span class="hvacb-lc-chip is-' . esc_attr( $s['state'] ) . '">' . esc_html( $s['chip'] ) . '</span></div></li>';
		}
		echo '</ul></div>';
	}
}
