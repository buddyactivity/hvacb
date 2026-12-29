<?php
/**
 * What loyalty points, vouchers and service plans did one booking give or use? Read-only.
 * (BookingLoyalty is the booking sheet's preview; this is the after-the-fact report shown on the booking page.)
 *
 * Points and vouchers earned come from the growth event records of the booking (the same records the points ledger uses).
 * Points spent are on the booking itself; returned points come from myCred. Vouchers used are those attached to the booking.
 * A service plan "given" is a plan whose source booking is this one; a plan "used" is a plan-visit ledger row for this booking.
 * Referral rewards are not listed here; the booking page shows them in their own Referral panel.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class BookingLoyaltyReport {

	/** @return array{points_earned:array[],points_spent:int,points_returned:int,vouchers_earned:array[],vouchers_used:array[],plan_given:array[],plan_used:array[],discount_minor:int,plan_cover_minor:int} */
	public static function for_booking( array $b ): array {
		global $wpdb;
		$id  = (int) $b['id'];
		$pre = $wpdb->prefix;

		/* Awards and vouchers earned from this booking. */
		$events = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT id, event_key, event_type, points, status FROM {$pre}hvacb_growth_events WHERE source_id = %d AND event_type IN ('booking_completed','booking_milestone') ORDER BY id ASC",
			$id
		), ARRAY_A ) as $e ) {
			if ( 0 === strpos( (string) $e['event_key'], 'hvacb_referral_' ) ) {
				continue; // shown in the Referral panel instead
			}
			$events[] = $e;
		}

		$keys = array();
		foreach ( $events as $e ) {
			$keys[] = (string) $e['event_key'];
		}
		$by_key = array();
		if ( $keys ) {
			$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$pre}hvacb_growth_redemptions WHERE redemption_key IN ({$in})", $keys ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$by_key[ (string) $r['redemption_key'] ] = $r;
			}
		}

		$points_earned   = array();
		$vouchers_earned = array();
		foreach ( $events as $e ) {
			$status = (string) $e['status'];
			$state  = self::event_state( $status );
			$pts    = (int) $e['points'];
			if ( $pts > 0 ) {
				$points_earned[] = array(
					'label' => 'booking_completed' === $e['event_type'] ? __( 'Points for this visit', 'hvacb' ) : __( 'Milestone bonus points', 'hvacb' ),
					'points' => $pts, 'state' => $state[0], 'chip' => $state[1],
				);
				continue;
			}
			$r = $by_key[ (string) $e['event_key'] ] ?? null;
			if ( $r && 'void' !== (string) $r['status'] ) {
				$data = json_decode( (string) $r['data'], true );
				$data = is_array( $data ) ? $data : array();
				$vouchers_earned[] = array(
					'label' => (string) $r['reward_label'],
					'terms' => StatementClassifier::describe_reward( (string) $r['reward_type'], $data ),
					'state' => 'good', 'chip' => self::voucher_chip( (string) $r['status'], $data ),
				);
			} elseif ( ! $r && 'pending_reward' === $status ) {
				$vouchers_earned[] = array( 'label' => __( 'Reward due', 'hvacb' ), 'terms' => '', 'state' => 'wait', 'chip' => __( 'Waiting for account', 'hvacb' ) );
			}
		}

		/* Points returned for this booking (spent points are on the booking itself). */
		$returned = 0;
		$log      = $pre . 'myCRED_log';
		$prev     = $wpdb->suppress_errors( true );
		$sum      = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT SUM(creds) FROM {$log} WHERE ref IN ('hvacb_redeem_cancel','hvacb_redeem_undo') AND ref_id = %d",
			$id
		) );
		$wpdb->suppress_errors( $prev );
		if ( null !== $sum ) {
			$returned = max( 0, (int) round( (float) $sum ) );
		}

		/* Vouchers put on or used by this booking. */
		$vouchers_used = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT * FROM {$pre}hvacb_growth_redemptions WHERE booking_id = %d AND status IN ('applied','used') ORDER BY id ASC",
			$id
		), ARRAY_A ) as $r ) {
			$data    = json_decode( (string) $r['data'], true );
			$data    = is_array( $data ) ? $data : array();
			$applied = (int) ( $data['applied_minor'] ?? 0 );
			$vouchers_used[] = array(
				'label' => (string) $r['reward_label'],
				'terms' => $applied > 0 ? sprintf( /* translators: %s: amount */ __( 'Saved %s', 'hvacb' ), Currency::show( $applied ) ) : StatementClassifier::describe_reward( (string) $r['reward_type'], $data ),
				'state' => 'used' === $r['status'] ? 'good' : 'wait', 'chip' => 'used' === $r['status'] ? __( 'Used', 'hvacb' ) : __( 'On this booking', 'hvacb' ),
			);
		}

		/* Service plan given by this booking. */
		$plan_given = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT e.id, e.code, e.granted_units, e.expires_on, e.status, p.name, p.unit_label FROM {$pre}hvacb_entitlements e LEFT JOIN {$pre}hvacb_plans p ON p.id = e.plan_id WHERE e.source_booking_id = %d ORDER BY e.id ASC",
			$id
		), ARRAY_A ) as $e ) {
			$plan_given[] = array(
				'label' => '' !== (string) $e['name'] ? (string) $e['name'] : __( 'Service plan', 'hvacb' ),
				'units' => (int) $e['granted_units'], 'unit' => (string) $e['unit_label'], 'code' => (string) $e['code'],
				'until' => ! empty( $e['expires_on'] ) && '0000-00-00' !== $e['expires_on'] ? date_i18n( 'j M Y', strtotime( (string) $e['expires_on'] ) ) : '',
				'state' => 'active' === $e['status'] ? 'good' : 'muted', 'chip' => ucfirst( (string) $e['status'] ),
			);
		}

		/* Service plan visits used (or given back) on this booking. */
		$plan_used = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT l.entitlement_id, SUM(l.delta) AS net, p.name, p.unit_label FROM {$pre}hvacb_entitlement_ledger l LEFT JOIN {$pre}hvacb_entitlements e ON e.id = l.entitlement_id LEFT JOIN {$pre}hvacb_plans p ON p.id = e.plan_id WHERE l.booking_id = %d AND l.reason NOT IN ('grant','adjust') GROUP BY l.entitlement_id, p.name, p.unit_label",
			$id
		), ARRAY_A ) as $l ) {
			$net = (int) $l['net'];
			if ( 0 === $net ) {
				continue; // used and given back: nothing to show
			}
			$plan_used[] = array(
				'label' => '' !== (string) $l['name'] ? (string) $l['name'] : __( 'Service plan', 'hvacb' ),
				'units' => abs( $net ), 'unit' => (string) $l['unit_label'], 'returned' => $net > 0,
			);
		}
		if ( ! $plan_used && (int) ( $b['entitlement_id'] ?? 0 ) > 0 && (int) ( $b['entitlement_units'] ?? 0 ) > 0 ) {
			$plan_used[] = array( 'label' => __( 'Service plan', 'hvacb' ), 'units' => (int) $b['entitlement_units'], 'unit' => '', 'returned' => false );
		}

		return array(
			'points_earned'    => $points_earned,
			'points_spent'     => (int) ( $b['redeemed_points'] ?? 0 ),
			'points_returned'  => $returned,
			'vouchers_earned'  => $vouchers_earned,
			'vouchers_used'    => $vouchers_used,
			'plan_given'       => $plan_given,
			'plan_used'        => $plan_used,
			'discount_minor'   => (int) ( $b['discount_minor'] ?? 0 ),
			'plan_cover_minor' => (int) ( $b['plan_discount_minor'] ?? 0 ),
		);
	}

	/** @return array{0:string,1:string} tone, plain label */
	private static function event_state( string $status ): array {
		if ( 'processed' === $status ) {
			return array( 'good', __( 'Added', 'hvacb' ) );
		}
		if ( in_array( $status, array( 'pending_user', 'pending_reward' ), true ) ) {
			return array( 'wait', __( 'Waiting for account', 'hvacb' ) );
		}
		if ( 'credit_verify' === $status ) {
			return array( 'wait', __( 'Being checked', 'hvacb' ) );
		}
		if ( 'held_refund_review' === $status ) {
			return array( 'warn', __( 'On hold', 'hvacb' ) );
		}
		return array( 'muted', __( 'Cancelled', 'hvacb' ) );
	}

	private static function voucher_chip( string $status, array $data ): string {
		if ( 'issued' === $status ) {
			return StatementClassifier::expired( $data, time() ) ? __( 'Expired', 'hvacb' ) : __( 'Ready to use', 'hvacb' );
		}
		$map = array( 'applied' => __( 'On a booking', 'hvacb' ), 'used' => __( 'Used', 'hvacb' ), 'pending' => __( 'Waiting for approval', 'hvacb' ), 'rejected' => __( 'Not approved', 'hvacb' ) );
		return $map[ $status ] ?? ucfirst( $status );
	}
}
