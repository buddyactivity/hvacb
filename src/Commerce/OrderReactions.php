<?php
namespace HVACB\Commerce;

use HVACB\Booking\BookingRepository;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\PointsSettler;
use HVACB\Loyalty\Services as Loyalty;
use HVACB\Plans\EntitlementStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reacts to native FluentCart order changes. Triggers: FluentCart events, a
 * 5-minute sweep, and on open. All three call reconcile(), which is safe to
 * repeat: ReactionRunner only runs what has not run yet.
 *
 * FluentCart column names and event names below are from the 2.2.0 source
 * reading and are verified in the G2 staging run (marked G2).
 */
final class OrderReactions {

	const EVENTS = array( 'order_created', 'order_paid', 'order_status_changed', 'order_refunded', 'order_updated' ); // G2
	const SWEEP  = 'hvacb_order_sweep';

	public static function register() {
		foreach ( self::EVENTS as $e ) {
			add_action( 'fluent_cart/' . $e, array( __CLASS__, 'on_event' ), 20, 1 );
		}
		add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );
		add_filter( 'cron_schedules', function ( $s ) {
			$s['hvacb_five_minutes'] = array( 'interval' => 300, 'display' => 'Every five minutes' );
			return $s;
		} );
		if ( ! wp_next_scheduled( self::SWEEP ) ) { wp_schedule_event( time() + 300, 'hvacb_five_minutes', self::SWEEP );
		}
	}

	/** FluentCart passes an event object or array; the order id is all we take from it. */
	public static function on_event( $payload ) {
		$order = is_object( $payload ) && isset( $payload->order ) ? $payload->order : ( is_array( $payload ) && isset( $payload['order'] ) ? $payload['order'] : $payload );
		$id    = is_object( $order ) ? (int) ( $order->id ?? 0 ) : (int) ( $order['id'] ?? 0 );
		if ( $id ) { self::reconcile( $id );
		}
	}

	/** Orders whose link says created/ready and that are not finished (recent first, bounded). */
	public static function sweep() {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT order_id FROM {$wpdb->prefix}hvacb_order_links
			WHERE state IN ('created','ready') AND order_id IS NOT NULL AND cancel_done = 0
			AND (paid_event_fired = 0 OR last_synced_at IS NULL OR last_synced_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY))
			ORDER BY updated_at DESC LIMIT 50" );
		foreach ( (array) $ids as $id ) { self::reconcile( (int) $id );
		}
	}

	public static function reconcile( int $order_id ) {
		$links = new OrderLinkStore();
		$link  = $links->by_order_id( $order_id );
		if ( ! $link || ! class_exists( '\FluentCart\App\Models\Order' ) ) { return;
		}
		$order = \FluentCart\App\Models\Order::query()->find( $order_id );
		if ( ! $order ) { return;
		}

		$repo    = new BookingRepository();
		$booking = $repo->find( (int) $link['booking_id'] );
		if ( ! $booking ) { return;
		}
		// Capture the old mirrored balance before FluentCart reconciliation.
		$previous_paid_minor = (int) ( $booking['paid_minor'] ?? 0 );

		$o = array(
			'total'              => (int) $order->total_amount,
			'paid'               => (int) $order->total_paid,
			'refunded'           => (int) ( $order->total_refund ?? 0 ),            // G2
			'tax'                => (int) ( $order->tax_total ?? 0 ),               // G2
			'cancelled'          => in_array( (string) $order->status, array( 'canceled', 'cancelled' ), true ),
			'has_pending_report' => 'none' !== (string) $booking['payment_evidence_status'] && 'reported' === (string) $booking['payment_evidence_status'],
			// A partial refund on a PURCHASE that granted a service pack also
			// needs staff review, even if none of its units have been used yet.
			// Never revoke units automatically from a partial refund.
			'used_plan_or_reward'=> (int) $booking['entitlement_units'] > 0
				|| self::used_reward( (int) $booking['id'] )
				|| ( (int) ( $order->total_refund ?? 0 ) > 0
					&& (int) ( $order->total_refund ?? 0 ) < (int) $order->total_paid
					&& EntitlementStore::has_source_grant( (int) $booking['id'] ) ),
		);

		// Sync the native product lines and subtotal as well as financial totals.
		// Fixed bookings can be amended natively; a quotation still owns estimate scope.
		$lines_synced = OrderLineSync::sync( $booking, $order );
		// Even if a nonfinancial line mirror fails, settle and refund reactions must run.
		// The booking mirrors the order; nothing here writes money back to FluentCart.
		$repo->update( (int) $booking['id'], array(
			'tax_minor'     => $o['tax'], 'total_minor' => $o['total'], 'paid_minor' => $o['paid'],
			'payment_state' => SettlementRule::state( $o['total'], $o['paid'], $o['refunded'] ),
		) );
		$booking = $repo->find( (int) $booking['id'] );
		// Pay now: money has reached the order of a hidden placeholder booking, so it
		// becomes a real, confirmed booking here, before anything below reacts to it.
		// Returns at once, with no query, for every booking that is not a placeholder.
		$booking = \HVACB\Payments\OnlineActivation::maybe_activate( $booking, $o ) ?: $booking;
		// Update marketing metrics after every FluentCart mirror, including partial payments and refunds.
		do_action( 'hvacb_booking_financials_updated', $booking );
		if ( 'failed' === (string) ( $order->payment_status ?? '' ) ) { // G2: FluentCart's failed payment status
			do_action( 'hvacb_payment_failed', (int) $booking['id'], $order_id ); // the mailer sends once per order
		}

		$handlers = array(
			ReactionPlanner::SETTLED => function () use ( $booking, $o, $order_id ) { self::settled( $booking, $o, $order_id ); },
			ReactionPlanner::REFUND  => function () use ( $booking, $o, $link, $links ) { self::refunded( $booking, $o, $link, $links ); },
			ReactionPlanner::CANCEL  => function () use ( $booking, $repo ) { self::cancelled( $booking, $repo ); },
			ReactionPlanner::DECIDE  => function () use ( $booking ) { do_action( 'hvacb_needs_decision', (int) $booking['id'], 'partial_refund_with_plan_or_reward' ); },
		);
		try {
			$changes = ReactionRunner::run( $o, $link, $handlers );
		} catch ( \Throwable $e ) {
			$links->update( (int) $link['id'], array( 'last_error' => substr( 'reaction: ' . $e->getMessage(), 0, 191 ) ) );
			return; // state unchanged: the sweep retries
		}
		$saved = $links->update( (int) $link['id'], $changes + array( 'last_synced_at' => current_time( 'mysql', true ), 'last_error' => $lines_synced ? '' : 'booking_lines_sync_attention' ) );
		// Settlement consumers that need paid_event_fired=1 must run AFTER the
		// link write, not inside settled(). A completion-before-final-payment job
		// otherwise misses its spend/visit reward permanently.
		if ( $saved && ! empty( $changes['paid_event_fired'] ) ) {
			do_action( 'hvacb_order_settlement_committed', (int) $booking['id'], $order_id );
		}
		// A newly verified part payment is a real receipt event, not final settlement.
		// Only a NEW increased FluentCart balance triggers it; no historical replays.
		// BookingPartialPaymentReceipt owns a separate cumulative notice-log key,
		// so the future complete-order payment_received remains exactly once.
		if ( $saved && $o['paid'] > $previous_paid_minor
			&& $o['paid'] > 0 && $o['paid'] < $o['total']
			&& 'partial' === (string) ( $booking['payment_state'] ?? '' )
			&& 'reported' !== (string) ( $booking['payment_evidence_status'] ?? '' ) ) {
			do_action( 'hvacb_booking_partial_payment_recorded', $booking, (int) $o['paid'] );
		}
	}

	private static function settled( array $b, array $o, int $order_id ) {
		$directory = new CustomerDirectory();
		$user      = (int) $directory->user_id_for_email( $b['customer_email'] );
		$contact   = $user ? (int) $directory->contact_id_for_user( $user ) : 0;
		Loyalty::issuer()->mark_used( (int) $b['id'] );
		\HVACB\Automation\WorkflowEvents::log( $b, 'order_settled', 'Order settled',
			'The store recorded native paid amount ' . (int) $o['paid'] . ' minor units for order #' . $order_id . '.',
			(string) $order_id . ':' . (string) $o['paid'] );
		do_action( 'hvacb_order_settled', array(
			'booking_id' => (int) $b['id'], 'order_id' => $order_id, 'contact_id' => $contact,
			'paid_minor' => $o['paid'], 'tax_minor' => $o['tax'], 'visits' => self::settled_visits( $b['customer_email'] ) + 1,
		) );
	}

	private static function refunded( array $b, array $o, array $link, OrderLinkStore $links ) {
		// Refund propagation is independent of optional loyalty features.
		$credited = \HVACB\Loyalty\BookingPointIntegrity::posted_for_order(
			(int) $b['id'], (int) $link['order_id']
		);
		// The original posted GrowthEvent and native myCred entry are the
		// historic source of truth. Today's loyalty rate, customer email or
		// current enabled setting must never change a past refund obligation.
		if ( $credited ) {
			$took = ( new PointsSettler( Loyalty::ledger() ) )->reverse(
				(int) $credited['user_id'], (int) $link['order_id'],
				(int) $credited['points'], $o['paid'], $o['refunded'],
				(int) $link['points_reversed']
			);
			if ( $took > 0 && ! $links->advance_points_reversed( (int) $link['id'],
				(int) $link['points_reversed'] + $took ) ) {
				throw new \RuntimeException( 'points_refund_progress_write_failed' );
			}
		} elseif ( (int) $link['points_reversed'] > 0 ) {
			// Never erase unexplained prior native debits and report success.
			throw new \RuntimeException( 'points_refund_historic_credit_missing' );
		}
		// A full refund of an order that spent points gives those points back once.
		if ( (int) $o['paid'] > 0 && (int) $o['refunded'] >= (int) $o['paid'] ) {
			self::return_spent_points( $b, 'Returned: order refunded' );
		}
		\HVACB\Automation\WorkflowEvents::log( $b, 'order_refunded', 'Refund recorded',
			'Refunded total ' . (int) $o['refunded'] . ' minor units for order #' . (int) $link['order_id'] . '.',
			(string) $link['order_id'] . ':' . (string) $o['refunded'] );
		do_action( 'hvacb_order_refunded', (int) $b['id'], $o['refunded'], $o['paid'] > 0 && $o['refunded'] >= $o['paid'] );
	}

	/**
	 * Give back the points a booking actually spent (bookings.redeemed_points is what was really debited).
	 * The reference is shared with cancellation and pay-now expiry, so however many of those happen,
	 * the points go back once. A failed credit throws, so the reconciliation sweep retries it.
	 */
	private static function return_spent_points( array $b, string $note ): void {
		$pts = (int) ( $b['redeemed_points'] ?? 0 );
		if ( $pts < 1 ) { return;
		}
		$user = (int) ( new CustomerDirectory() )->user_id_for_email( $b['customer_email'] );
		if ( ! $user ) { return;
		}
		$led = Loyalty::ledger();
		if ( $led->has_entry( $user, 'hvacb_redeem_cancel', (int) $b['id'] ) ) { return;
		}
		if ( ! $led->add( $user, $pts, 'hvacb_redeem_cancel', (int) $b['id'], $note ) ) {
			throw new \RuntimeException( 'points_return_failed' );
		}
	}

	private static function cancelled( array $b, BookingRepository $repo ) {
		// A pay-now placeholder was never announced as a booking, so its order being
		// cancelled just releases it quietly; no "booking cancelled" email or CRM entry.
		if ( \HVACB\Payments\OnlineHold::STATUS === (string) $b['status'] ) {
			\HVACB\Payments\OnlineActivation::expire( $b, \HVACB\Payments\OnlineHold::ORDER_CANCELLED );
			return;
		}
		Loyalty::issuer()->release_booking( (int) $b['id'] );
		// Points spent on this booking go back once.
		$user = (int) ( new CustomerDirectory() )->user_id_for_email( $b['customer_email'] );
		$pts  = (int) $b['redeemed_points'];
		$led  = Loyalty::ledger();
		if ( $user && $pts > 0 && ! $led->has_entry( $user, 'hvacb_redeem_cancel', (int) $b['id'] ) ) {
			$led->add( $user, $pts, 'hvacb_redeem_cancel', (int) $b['id'], 'Returned: booking cancelled' );
		}
		// A booking that already failed (for example a released pay-now hold) stays failed.
		if ( ! in_array( (string) $b['status'], array( 'cancelled', 'failed' ), true ) ) {
			$repo->update( (int) $b['id'], array( 'status' => 'cancelled', 'cancelled_at' => current_time( 'mysql', true ) ) );
			do_action( 'hvacb_booking_cancelled', $repo->find( (int) $b['id'] ) );
		}
	}

	private static function used_reward( int $booking_id ): bool {
		return (bool) ( new \HVACB\Growth\RedemptionStore() )->for_booking( $booking_id );
	}

	private static function settled_visits( string $email ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_order_links l JOIN {$wpdb->prefix}hvacb_bookings b ON b.id = l.booking_id
			 WHERE l.paid_event_fired = 1 AND b.customer_email = %s AND b.is_test = 0", $email ) );
	}
}
