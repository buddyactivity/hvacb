<?php
namespace HVACB\Admin\Bookings;

use HVACB\Loyalty\BookingLoyaltyReport;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** The "Loyalty and plan" card on the booking page: points, vouchers and service plan for this one booking. Read-only. */
final class BookingLoyaltyCard {

	private static function chip( string $tone, string $text ): string {
		return '' === $text ? '' : '<span class="hvacb-lc-chip is-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
	}

	/** One line: what, small note, value, optional status chip. Everything is escaped here. */
	private static function row( string $label, string $note, string $value, string $tone = 'good', string $chip = '' ): string {
		return '<li class="hvacb-lc-row"><div class="hvacb-lc-what"><strong>' . esc_html( $label ) . '</strong>' . ( '' !== $note ? '<small>' . esc_html( $note ) . '</small>' : '' ) . '</div>' .
			'<div class="hvacb-lc-val is-' . esc_attr( $tone ) . '">' . ( '' !== $value ? '<b>' . esc_html( $value ) . '</b>' : '' ) . self::chip( $tone, $chip ) . '</div></li>';
	}

	private static function none( string $text ): string {
		return '<li class="hvacb-lc-none">' . esc_html( $text ) . '</li>';
	}

	private static function pts( int $n ): string {
		return number_format_i18n( $n ) . ' ' . ( 1 === $n ? __( 'point', 'hvacb' ) : __( 'points', 'hvacb' ) );
	}

	private static function units( int $n, string $unit ): string {
		$unit = '' !== $unit ? $unit : __( 'visit', 'hvacb' );
		return number_format_i18n( $n ) . ' ' . $unit . ( 1 === $n || 's' === substr( $unit, -1 ) ? '' : 's' );
	}

	/** A booking that gives a plan earns no regular points unless the owner allowed it (the plan is the reward). */
	private static function plan_blocks_points(): bool {
		return class_exists( '\\HVACB\\Growth\\RewardsService' ) && ! \HVACB\Growth\RewardsService::plan_purchase_points();
	}

	public static function render( array $b ): void {
		if ( ! empty( $b['is_enquiry'] ) ) {
			return; // An enquiry has no order, so nothing can have been earned or used yet.
		}
		$d    = BookingLoyaltyReport::for_booking( $b );
		$done = 'completed' === (string) ( $b['fulfilment_status'] ?? '' );
		$css  = HVACB_PATH . 'assets/css/hvacb-booking-loyalty.css';
		echo '<link rel="stylesheet" href="' . esc_url( HVACB_URL . 'assets/css/hvacb-booking-loyalty.css?ver=' . ( file_exists( $css ) ? filemtime( $css ) : HVACB_VERSION ) ) . '">';

		echo '<section id="hvacb-loyalty" class="hvacb-card hvacb-lc" aria-labelledby="hvacb-lc-h"><div class="hvacb-lc-head"><h2 id="hvacb-lc-h">' . esc_html__( 'Loyalty and plan', 'hvacb' ) . '</h2>';
		$cid = (int) ( $b['crm_contact_id'] ?? 0 );
		if ( $cid > 0 && current_user_can( 'hvacb_manage_rewards' ) ) {
			echo '<a href="' . esc_url( add_query_arg( array( 'page' => 'hvacb-rewards-settings', 'tab' => 'history', 'customer' => $cid ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( "Customer's full points ledger", 'hvacb' ) . ' &rarr;</a>';
			if ( current_user_can( 'hvacb_issue_rewards' ) && \HVACB\Loyalty\RewardGrantService::enabled() ) {
				$bid = (int) ( $b['id'] ?? 0 );
				echo ' <a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'hvacb-rewards-settings', 'tab' => 'history', 'customer' => $cid, 'gift_booking' => $bid ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Give a reward', 'hvacb' ) . '</a>';
			}
		}
		echo '</div><div class="hvacb-lc-grid">';

		/* Points */
		echo '<div class="hvacb-lc-col"><h3>' . esc_html__( 'Points', 'hvacb' ) . '</h3><ul>';
		if ( $d['points_earned'] ) {
			foreach ( $d['points_earned'] as $p ) {
				echo self::row( $p['label'], '', '+' . self::pts( (int) $p['points'] ), $p['state'], $p['chip'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in row()
			}
		} elseif ( $d['plan_given'] && self::plan_blocks_points() ) {
			echo self::none( __( 'None. A booking that gives a service plan earns no regular points.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo self::none( $done ? __( 'No points earned from this booking.', 'hvacb' ) : __( 'None yet. Points are awarded after the service is completed.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( $d['points_spent'] > 0 ) {
			echo self::row( __( 'Points spent on this booking', 'hvacb' ), '', '−' . self::pts( $d['points_spent'] ), 'spent' ); // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $d['points_returned'] > 0 ) {
				echo self::row( __( 'Points returned', 'hvacb' ), __( 'Given back, for example after a cancellation', 'hvacb' ), '+' . self::pts( $d['points_returned'] ), 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		} else {
			echo self::none( __( 'No points spent on this booking.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</ul></div>';

		/* Vouchers */
		echo '<div class="hvacb-lc-col"><h3>' . esc_html__( 'Vouchers', 'hvacb' ) . '</h3><ul>';
		foreach ( $d['vouchers_used'] as $v ) {
			echo self::row( $v['label'], __( 'Used on this booking', 'hvacb' ), $v['terms'], 'spent', $v['chip'] ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $d['vouchers_used'] ) {
			echo self::none( __( 'No voucher used on this booking.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		foreach ( $d['vouchers_earned'] as $v ) {
			echo self::row( $v['label'], __( 'Earned from this booking', 'hvacb' ), $v['terms'], $v['state'], $v['chip'] ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $d['vouchers_earned'] ) {
			echo self::none( __( 'No voucher earned from this booking.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</ul></div>';

		/* Service plan */
		echo '<div class="hvacb-lc-col"><h3>' . esc_html__( 'Service plan', 'hvacb' ) . '</h3><ul>';
		foreach ( $d['plan_given'] as $p ) {
			$note = trim( sprintf( /* translators: %s: plan code */ __( 'Plan given by this booking %s', 'hvacb' ), '' !== $p['code'] ? '(' . $p['code'] . ')' : '' ) . ( '' !== $p['until'] ? ' · ' . sprintf( /* translators: %s: date */ __( 'valid until %s', 'hvacb' ), $p['until'] ) : '' ) );
			echo self::row( $p['label'], $note, self::units( (int) $p['units'], $p['unit'] ), $p['state'], $p['chip'] ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $d['plan_given'] ) {
			echo self::none( __( 'No service plan given by this booking.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		foreach ( $d['plan_used'] as $p ) {
			echo self::row( $p['label'], $p['returned'] ? __( 'Plan visit given back', 'hvacb' ) : __( 'Plan visit used on this booking', 'hvacb' ), ( $p['returned'] ? '+' : '−' ) . self::units( (int) $p['units'], $p['unit'] ), $p['returned'] ? 'good' : 'spent' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( ! $d['plan_used'] ) {
			echo self::none( __( 'No plan visit used on this booking.', 'hvacb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</ul></div></div>';

		/* Referral: prints nothing unless this booking came from a referral. */
		BookingReferral::render( (int) $b['id'] );

		if ( $d['discount_minor'] > 0 || $d['plan_cover_minor'] > 0 ) {
			$bits = array();
			if ( $d['discount_minor'] > 0 ) {
				$bits[] = sprintf( /* translators: %s: amount */ __( 'Taken off the price by points and vouchers: %s', 'hvacb' ), Currency::show( $d['discount_minor'] ) );
			}
			if ( $d['plan_cover_minor'] > 0 ) {
				$bits[] = sprintf( /* translators: %s: amount */ __( 'Covered by the plan: %s', 'hvacb' ), Currency::show( $d['plan_cover_minor'] ) );
			}
			echo '<p class="hvacb-lc-foot">' . esc_html( implode( ' · ', $bits ) ) . '</p>';
		}
		echo '</section>';
	}
}