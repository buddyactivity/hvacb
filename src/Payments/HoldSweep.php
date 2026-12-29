<?php
namespace HVACB\Payments;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\LifecycleRules;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Frees the time of bookings that were neither paid nor reported before their hold ended.
 * Runs every five minutes, as before. Two kinds of hold:
 *
 *  - UPI and bank-transfer bookings. The decision is PaymentRules::should_release; the cancel is the
 *    normal lifecycle cancel, so the order, CRM and emails follow the usual `hvacb_booking_cancelled` event.
 *  - Pay-now (online) placeholders. They were never announced as bookings, so they are released silently
 *    (OnlineActivation::expire): no cancellation email, no CRM entry, nothing in staff lists. A customer who
 *    is mid-payment is never cut off, and one whose money has landed is confirmed instead.
 *
 * Shared hosting: one bounded query per kind, no query at all for the online kind when nothing has expired,
 * and the gateway ledger is read only for an order whose hold has actually run out.
 */
final class HoldSweep {
	const HOOK     = 'hvacb_payment_hold_sweep';
	const INTERVAL = 'hvacb_five_minutes';
	const BATCH    = 25;

	/** @var callable|null Test seam: fn(array $b): string 'paid'|'in_flight'|'idle'. */
	public static $verdict = null;

	/** @var callable|null Test seam: fn(array $b): void asks for the order to be re-read. */
	public static $reconciler = null;

	public static function register(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	public static function schedules( $s ) {
		$s[ self::INTERVAL ] = array( 'interval' => 300, 'display' => __( 'Every five minutes', 'hvacb' ) );
		return $s;
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 120, self::INTERVAL, self::HOOK );
		}
	}

	/** @return int how many bookings were released */
	public static function run(): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}hvacb_bookings WHERE payment_method IN ('upi','bank') AND payment_hold_expires_at IS NOT NULL AND payment_hold_expires_at <= %s AND status = 'success' AND paid_minor = 0 AND payment_evidence_status NOT IN ('reported','accepted') ORDER BY payment_hold_expires_at LIMIT 50",
			$now
		), ARRAY_A ) ?: array();
		$repo  = new BookingRepository();
		$count = 0;
		foreach ( $rows as $b ) {
			if ( ! PaymentRules::should_release( $b, $now ) ) {
				continue;
			}
			$res = LifecycleRules::apply( $b, 'cancel', array( 'now' => $now ) );
			if ( ! $res['ok'] || ! $repo->transition( $b, $res['changes'] + array( 'lifecycle_updated_by' => 0 ) ) ) {
				continue;
			}
			do_action( 'hvacb_booking_cancelled', $repo->find( (int) $b['id'] ), 'payment_hold_expired' );
			++$count;
		}
		return $count + self::run_online( $now );
	}

	/** Pay-now placeholders whose hold has run out. @return int how many were released */
	public static function run_online( string $now ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}hvacb_bookings WHERE status = %s AND payment_method = 'online' AND payment_hold_expires_at IS NOT NULL AND payment_hold_expires_at <= %s ORDER BY payment_hold_expires_at LIMIT " . (int) self::BATCH,
			OnlineHold::STATUS, $now
		), ARRAY_A ) ?: array();
		return self::process_online( $rows, $now );
	}

	/** The decision loop, apart from the query so it can be exercised without a database. */
	public static function process_online( array $rows, string $now ): int {
		$count = 0;
		foreach ( $rows as $b ) {
			if ( ! OnlineHold::expiry_due( $b, $now ) ) {
				continue;
			}
			$verdict = self::verdict( $b );
			if ( 'paid' === $verdict ) {
				self::reconcile( $b ); // activates the booking; a lost webhook is healed here
				continue;
			}
			if ( 'in_flight' === $verdict ) {
				continue; // revisited on the next run; a payment under way is never cut off
			}
			if ( OnlineActivation::expire( $b ) ) {
				++$count;
			}
		}
		return $count;
	}

	private static function verdict( array $b ): string {
		if ( is_callable( self::$verdict ) ) {
			return (string) call_user_func( self::$verdict, $b );
		}
		try {
			$link = ( new \HVACB\Commerce\OrderLinkStore() )->primary_by_booking_id( (int) $b['id'] );
			$cls  = '\\FluentCart\\App\\Models\\OrderTransaction';
			if ( ! $link || ! class_exists( $cls ) ) {
				return 'idle';
			}
			$txs = $cls::query()->where( 'order_id', (int) $link['order_id'] )->get( array( 'status', 'payment_method', 'updated_at' ) );
			$rows = array();
			foreach ( $txs as $t ) {
				$rows[] = array( 'status' => (string) $t->status, 'payment_method' => (string) $t->payment_method, 'updated_at' => (string) $t->updated_at );
			}
			return OnlineHold::verdict( $rows, time() );
		} catch ( \Throwable $e ) {
			return 'in_flight'; // cannot read the ledger: hold on rather than release a possible payer
		}
	}

	private static function reconcile( array $b ): void {
		if ( is_callable( self::$reconciler ) ) {
			call_user_func( self::$reconciler, $b );
			return;
		}
		$link = ( new \HVACB\Commerce\OrderLinkStore() )->primary_by_booking_id( (int) $b['id'] );
		if ( $link ) {
			\HVACB\Commerce\OrderReactions::reconcile( (int) $link['order_id'] );
		}
	}
}
