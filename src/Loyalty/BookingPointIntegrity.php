<?php
namespace HVACB\Loyalty;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\SettlementRule;
use HVACB\Growth\GrowthEventRepository;
use HVACB\Commerce\OrderLinkStore;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Only the original FluentCart order and the real myCred log can establish
 * whether booking points were earned or whether a delayed award is still due.
 * Current loyalty settings are never consulted for historical reversals.
 */
final class BookingPointIntegrity {
	/**
	 * @return array{user_id:int,points:int}|null null when no points were posted
	 * @throws \RuntimeException on an inconsistent or unreadable native ledger
	 */
	public static function posted_for_order( int $booking_id, int $order_id ): ?array {
		if ( $booking_id < 1 || $order_id < 1 ) { throw new \RuntimeException( 'booking_award_missing_order' );
		}
		$event = ( new GrowthEventRepository() )->find_by_key( 'booking_completed_' . $booking_id );
		if ( $event ) {
			if ( (int) $event['business_id'] !== absint( get_option( 'hvacb_business_id', 1 ) ) ||
				(int) $event['source_id'] !== $booking_id ||
				'booking_completed' !== (string) $event['event_type'] ) {
				throw new \RuntimeException( 'booking_award_source_mismatch' );
			}
			$facts = json_decode( (string) ( $event['data'] ?? '' ), true );
			if ( ! is_array( $facts ) || (int) ( $facts['order_id'] ?? 0 ) !== $order_id ) {
				throw new \RuntimeException( 'booking_award_order_mismatch' );
			}
			$ref = 'hvacb_booking_completed';
			$id = (int) $event['id'];
		} else {
			// The only supported native legacy source for this order, if used.
			$ref = 'hvacb_earn';
			$id = $order_id;
		}
		$rows = self::native_credits( $ref, $id );
		if ( ! $rows ) { return null;
		}
		if ( count( $rows ) !== 1 ) { throw new \RuntimeException( 'booking_award_ambiguous_native_credits' );
		}
		$row = $rows[0];
		$points = (float) $row['creds'];
		if ( $points <= 0 || $points !== (float) (int) $points || (int) $row['user_id'] < 1 ) {
			throw new \RuntimeException( 'booking_award_noninteger_native_credits' );
		}
		if ( $event && (int) $event['points'] !== (int) $points ) {
			throw new \RuntimeException( 'booking_award_credit_drift' );
		}
		return array( 'user_id' => (int) $row['user_id'], 'points' => (int) $points );
	}

	/**
	 * A pending booking/milestone award is never posted merely because a
	 * customer later verifies their email. Inspect the original native order.
	 * @return string eligible|refund|refund_partial|cancelled|hold
	 */
	public static function pending_state( array $event ): string {
		if ( ! in_array( (string) ( $event['event_type'] ?? '' ),
			array( 'booking_completed', 'booking_milestone' ), true ) ) { return 'eligible';
		}
		$bid = (int) ( $event['source_id'] ?? 0 );
		if ( $bid < 1 || (int) ( $event['business_id'] ?? 0 ) !== absint( get_option( 'hvacb_business_id', 1 ) ) ) {
			return 'hold';
		}
		$repo = new BookingRepository();
		$booking = $repo->find( $bid );
		if ( ! $booking ) { return 'hold';
		}
		if ( in_array( (string) $booking['status'], array( 'cancelled', 'canceled' ), true ) ||
			! empty( $booking['cancelled_at'] ) ) { return 'cancelled';
		}
		if ( 'success' !== (string) $booking['status'] ) { return 'hold';
		}
		$link = $repo->order_link( $bid );
		$order_id = (int) ( $link['order_id'] ?? 0 );
		if ( $order_id < 1 || ! class_exists( '\FluentCart\App\Models\Order' ) ) { return 'hold';
		}
		$facts = json_decode( (string) ( $event['data'] ?? '' ), true );
		$linked_id = is_array( $facts ) ? (int) ( $facts['order_id'] ?? 0 ) : 0;
		if ( $linked_id > 0 && $linked_id !== $order_id ) { return 'hold';
		}
		$order = \FluentCart\App\Models\Order::query()->find( $order_id );
		if ( ! $order ) { return 'hold';
		}
		if ( in_array( (string) $order->status, array( 'cancelled', 'canceled' ), true ) ) { return 'cancelled';
		}
		$refunded = (int) ( $order->total_refund ?? 0 );
		if ( $refunded > 0 ) { return $refunded >= (int) $order->total_paid ? 'refund' : 'refund_partial';
		}
		if ( ! SettlementRule::is_settled( (int) $order->total_amount,
			(int) $order->total_paid, (int) ( $order->total_refund ?? 0 ), false ) ) { return 'hold';
		}
		return 'eligible';
	}

	/**
	 * Under one customer's advisory lock, authorize then post pending points.
	 * Returns ok/added so only confirmed new postings create notifications.
	 * An ambiguous native write is quarantined, never automatically repeated.
	 */
	public static function post_pending( array $event, int $user_id, PointsLedger $ledger,
		\HVACB\Growth\GrowthEventRepository $events ): array {
		$lock = CustomerLock::runner();
		return call_user_func( $lock, $user_id, function () use ( $event, $user_id, $ledger, $events ) {
			$id = (int) $event['id'];
			$reference = 'hvacb_' . (string) $event['event_type'];
			$had = $ledger->has_entry( $user_id, $reference, $id );
			$added = false;
			if ( ! $had ) {
				$state = self::pending_state( $event );
				if ( in_array( $state, array( 'refund', 'refund_partial', 'cancelled' ), true ) ) {
					$events->update( $id, array( 'status' =>
						'refund_partial' === $state ? 'held_refund_review' : ( 'refund' === $state ? 'void_refunded' : 'void_cancelled' ) ) );
					return array( 'ok' => false, 'added' => false );
				}
				if ( 'eligible' !== $state ) { return array( 'ok' => false, 'added' => false );
				}
				$added = $ledger->add( $user_id, (int) $event['points'], $reference,
					$id, ucwords( str_replace( '_', ' ', (string) $event['event_type'] ) ) );
				if ( ! $added ) { return array( 'ok' => false, 'added' => false );
				}
				if ( ! $ledger->has_entry( $user_id, $reference, $id ) ) {
					$events->update( $id, array( 'wp_user_id' => $user_id,
						'status' => 'credit_verify' ) );
					return array( 'ok' => false, 'added' => false );
				}
			}
			$saved = $events->update( $id, array(
				'wp_user_id' => $user_id, 'status' => 'processed',
				'processed_at' => current_time( 'mysql', true ),
			) );
			return array( 'ok' => (bool) $saved, 'added' => (bool) $added && (bool) $saved );
		} );
	}

	/** Read actual credited entries, never the current configured earn rate. */
	private static function native_credits( string $ref, int $ref_id ): array {
		global $wpdb;
		if ( ! MyCredLedger::history_available() ) { throw new \RuntimeException( 'mycred_history_unavailable' );
		}
		$table = $wpdb->prefix . 'myCRED_log';
		$type = defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT user_id,creds FROM {$table}
			 WHERE ref=%s AND ref_id=%d AND ctype=%s AND creds>0 LIMIT 3",
			$ref, $ref_id, $type
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'mycred_history_unreadable' );
		}
		return $rows;
	}
}
