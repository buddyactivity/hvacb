<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduled visits for plans in Reminders mode: make the slots when a plan starts, fill one when a unit
 * is spent, free it when the booking is cancelled, mark it done when the visit is completed, and every
 * morning move slots to due or missed, send the reminders and tell the team once.
 * The balance is never touched here.
 */
final class VisitService {

	public static function register(): void {
		add_action( 'hvacb_plan_used', array( __CLASS__, 'on_used' ), 10, 3 );
		add_action( 'hvacb_plan_reversed', array( __CLASS__, 'on_reversed' ), 10, 2 );
		add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_completed' ), 10, 1 );
		add_action( 'hvacb_plan_expired', array( __CLASS__, 'close' ), 10, 1 );
		add_action( 'hvacb_plan_withdrawn', array( __CLASS__, 'close' ), 10, 1 );
		add_action( 'hvacb_plan_extended', array( __CLASS__, 'regenerate' ), 10, 1 );
		add_action( 'hvacb_plan_granted', array( __CLASS__, 'generate' ), 10, 1 );
		add_action( 'hvacb_plan_started', array( __CLASS__, 'generate' ), 10, 1 );
		add_action( PlanGrants::DAILY, array( __CLASS__, 'run_daily' ), 30 );
		VisitOffers::register();
	}

	private static function visits( array $e ): array {
		return VisitRules::sanitize( $e['rules']['visits'] ?? array() );
	}

	/** Make the slots for an entitlement that has started. Safe to repeat: each seq exists once. */
	public static function generate( $entitlement_id ): void {
		$e = EntitlementStore::find( (int) $entitlement_id );
		if ( ! $e || empty( $e['starts_on'] ) ) {
			return;
		}
		$v     = self::visits( $e );
		$slots = VisitRules::schedule( $v, $e['starts_on'], $e['expires_on'] ?: null, (int) $e['granted_units'] );
		if ( $slots ) {
			VisitStore::create_many( $e['id'], $slots, $v, PlanService::today() );
		}
	}

	/** The end date moved: unbooked slots follow it. */
	public static function regenerate( $entitlement_id ): void {
		VisitStore::delete_open( (int) $entitlement_id );
		self::generate( $entitlement_id );
	}

	public static function close( $entitlement_id ): void {
		foreach ( VisitStore::open_for( (int) $entitlement_id ) as $slot ) {
			VisitOffers::release( (int) $slot['id'] );
		}
		VisitStore::skip_open( (int) $entitlement_id );
	}

	/** A unit was spent: the earliest open slot is now booked. Extra bookings with no open slot are fine. */
	public static function on_used( $entitlement_id, $booking_id, $units = 1 ): void {
		$e = EntitlementStore::find( (int) $entitlement_id );
		if ( $e && empty( $e['starts_on'] ) ) {
			return;
		}
		if ( $e && empty( VisitStore::for_entitlement( $e['id'] ) ) && 'on_first_use' === ( $e['rules']['start_mode'] ?? '' ) ) {
			self::generate( $e['id'] ); // first use has just set the dates
		}
		$open = VisitStore::open_for( (int) $entitlement_id );
		for ( $i = 0; $i < max( 1, (int) $units ) && isset( $open[ $i ] ); $i++ ) {
			VisitStore::update( (int) $open[ $i ]['id'], array( 'status' => 'booked', 'booking_id' => (int) $booking_id ) );
			VisitOffers::release( (int) $open[ $i ]['id'] );
		}
	}

	/** The booking was cancelled and its unit returned: the slot is open again. */
	public static function on_reversed( $entitlement_id, $booking_id ): void {
		$e = EntitlementStore::find( (int) $entitlement_id );
		if ( ! $e ) {
			return;
		}
		$v = self::visits( $e );
		foreach ( VisitStore::for_booking( (int) $booking_id ) as $slot ) {
			if ( (int) $slot['entitlement_id'] === (int) $e['id'] ) {
				VisitStore::update( (int) $slot['id'], array( 'booking_id' => null, 'status' => VisitRules::status_for( array( 'status' => 'upcoming' ) + $slot, $v, PlanService::today() ) ) );
			}
		}
	}

	public static function on_completed( $booking ): void {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return;
		}
		foreach ( VisitStore::for_booking( (int) $booking['id'] ) as $slot ) {
			VisitStore::update( (int) $slot['id'], array( 'status' => 'done' ) );
		}
	}

	/** Every morning. @return array{changed:int,reminders:int,team:int} */
	public static function run_daily(): array {
		$out = array( 'changed' => 0, 'reminders' => 0, 'team' => 0 );
		if ( ! PlanService::enabled() ) {
			return $out;
		}
		VisitOffers::expire();
		$today = PlanService::today();
		$cache = array();
		$team  = array();
		foreach ( VisitStore::open() as $slot ) {
			$eid = (int) $slot['entitlement_id'];
			if ( ! isset( $cache[ $eid ] ) ) {
				$e            = EntitlementStore::find( $eid );
				$cache[ $eid ] = $e ? PlanService::view( $e ) : null;
			}
			$e = $cache[ $eid ];
			if ( ! $e || in_array( $e['live'], array( 'cancelled', 'expired', 'exhausted' ), true ) ) {
				VisitStore::update( (int) $slot['id'], array( 'status' => 'skipped' ) );
				continue;
			}
			$v      = self::visits( $e );
			$status = VisitRules::status_for( $slot, $v, $today );
			if ( $status !== $slot['status'] ) {
				VisitStore::update( (int) $slot['id'], array( 'status' => $status ) );
				$slot['status'] = $status;
				++$out['changed'];
			}
			$total = (int) $e['granted_units'];
			$extra = array( 'due' => self::date( $slot['due_on'] ), 'window_end' => self::date( $slot['window_ends_on'] ) );
			$kind  = VisitRules::reminder( $slot, $v, $today );
			if ( '' !== $kind ) {
				if ( ! ( VisitRules::is_suggest( $v ) && VisitOffers::send_offer( $slot, $e, $v ) ) ) {
					PlanMail::send( 'visit_due', $eid, 0, $extra ); // reminders mode, or no time could be suggested
				}
				VisitStore::update( (int) $slot['id'], array( 'reminders_sent' => (int) $slot['reminders_sent'] + 1, 'last_reminded_at' => current_time( 'mysql', true ) ) );
				do_action( 'hvacb_visit_reminder_recorded', (int) $slot['id'], (int) $slot['reminders_sent'] + 1 );
				++$out['reminders'];
			}
			if ( VisitRules::overdue_notice_due( $slot ) ) {
				PlanMail::send( 'visit_overdue', $eid, 0, $extra );
				VisitStore::update( (int) $slot['id'], array( 'overdue_notified_at' => current_time( 'mysql', true ) ) );
			}
			if ( VisitRules::team_notice_due( $slot, $v, $today ) ) {
				$team[] = array( 'customer' => $e['customer_name'], 'phone' => $e['customer_phone'], 'email' => $e['customer_email'], 'plan' => (string) ( $e['rules']['name'] ?? '' ), 'visit' => $slot['seq'] . '/' . $total, 'due' => self::date( $slot['due_on'] ), 'status' => $slot['status'] );
				VisitStore::update( (int) $slot['id'], array( 'staff_notified_at' => current_time( 'mysql', true ) ) );
			}
		}
		if ( $team ) {
			PlanMail::send_team_digest( $team );
			$out['team'] = count( $team );
		}
		return $out;
	}

	public static function date( $ymd ): string {
		return $ymd ? wp_date( 'j M Y', strtotime( $ymd . ' 12:00:00' ) ) : '';
	}

	/** Next open slot for a customer's entitlement, for cards and notes: [due text, overdue bool] or null. */
	public static function next_for( int $entitlement_id ) {
		$open = VisitStore::open_for( $entitlement_id );
		if ( ! $open ) {
			return null;
		}
		return array( 'due' => self::date( $open[0]['due_on'] ), 'overdue' => 'missed' === $open[0]['status'], 'status' => $open[0]['status'] );
	}
}
