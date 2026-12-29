<?php
namespace HVACB\Admin;

use HVACB\Core\BusinessConfiguration;

defined( 'ABSPATH' ) || exit;

/**
 * The numbers behind the owner's Dashboard. Read-only. A booking counts when it succeeded, is not cancelled, declined,
 * a test or an enquiry. Refunded bookings are left out of money. "What brought the booking" is worked out from what is
 * already stored (an earlier booking by the same email, a plan, a referral), so nothing new is saved per booking.
 */
final class DashboardData {
	const CACHE = 'hvacb_dash_growth_v1';

	private static function p(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_';
	}

	/** SQL for a booking that counts, for table alias $a. */
	public static function live( string $a = 'b' ): string {
		return " {$a}.status = 'success' AND {$a}.cancelled_at IS NULL AND {$a}.is_test = 0 AND {$a}.is_enquiry = 0 AND {$a}.confirmation_status <> 'declined' ";
	}

	public static function money_ok( string $a = 'b' ): string {
		return self::live( $a ) . " AND {$a}.payment_state <> 'refunded' ";
	}

	public static function currency(): string {
		global $wpdb;
		$c = (string) $wpdb->get_var( 'SELECT currency FROM ' . self::p() . "bookings WHERE currency <> '' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return '' !== $c ? $c : 'INR';
	}

	/** True once the business has at least one real booking. */
	public static function has_bookings(): bool {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::p() . 'bookings b WHERE ' . self::live() ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** This month against last month: booked value, money collected, booking count. */
	public static function months(): array {
		global $wpdb;
		$p     = self::p();
		$this_ = current_time( 'Y-m-01' );
		$prev  = gmdate( 'Y-m-01', strtotime( $this_ . ' -1 month' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(b.created_at,'%%Y-%%m-01') m, COUNT(*) n, COALESCE(SUM(b.total_minor),0) booked, COALESCE(SUM(LEAST(b.paid_minor,b.total_minor)),0) paid FROM {$p}bookings b WHERE " . self::money_ok() . ' AND b.created_at >= %s GROUP BY m', $prev ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array( 'this' => array( 'n' => 0, 'booked' => 0, 'paid' => 0 ), 'prev' => array( 'n' => 0, 'booked' => 0, 'paid' => 0 ), 'this_label' => wp_date( 'F', strtotime( $this_ ) ), 'prev_label' => wp_date( 'F', strtotime( $prev ) ) );
		foreach ( (array) $rows as $r ) {
			$key         = $r['m'] === $this_ ? 'this' : ( $r['m'] === $prev ? 'prev' : '' );
			if ( $key ) { $out[ $key ] = array( 'n' => (int) $r['n'], 'booked' => (int) $r['booked'], 'paid' => (int) $r['paid'] ); }
		}
		return $out;
	}

	/** Booked value for each of the last 30 days, oldest first. */
	public static function daily( int $days = 30 ): array {
		global $wpdb;
		$p     = self::p();
		$today = current_time( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d', strtotime( $today . ' -' . ( $days - 1 ) . ' days' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(b.created_at) d, COUNT(*) n, COALESCE(SUM(b.total_minor),0) v FROM {$p}bookings b WHERE " . self::money_ok() . ' AND DATE(b.created_at) >= %s GROUP BY d', $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$by    = array();
		foreach ( (array) $rows as $r ) { $by[ $r['d'] ] = array( (int) $r['n'], (int) $r['v'] ); }
		$out = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$d     = gmdate( 'Y-m-d', strtotime( $from . ' +' . $i . ' days' ) );
			$out[] = array( 'date' => $d, 'n' => $by[ $d ][0] ?? 0, 'v' => $by[ $d ][1] ?? 0 );
		}
		return $out;
	}

	/** Where bookings are, from first request to paid job. */
	public static function pipeline(): array {
		global $wpdb;
		$p = self::p();
		$r = (array) $wpdb->get_row( "SELECT
			SUM(b.confirmation_status = 'requested') requested,
			SUM(b.confirmation_status = 'confirmed' AND b.fulfilment_status = 'not_started') confirmed,
			SUM(b.fulfilment_status = 'in_progress') in_progress,
			SUM(b.fulfilment_status = 'completed') completed,
			SUM(b.fulfilment_status = 'completed' AND b.payment_state = 'paid') paid
			FROM {$p}bookings b WHERE " . self::money_ok(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( 'intval', array_merge( array( 'requested' => 0, 'confirmed' => 0, 'in_progress' => 0, 'completed' => 0, 'paid' => 0 ), $r ) );
	}

	/** What needs the owner today: requests waiting (and how long), money to collect, orders needing a person. */
	public static function attention(): array {
		global $wpdb;
		$p   = self::p();
		$req = (array) $wpdb->get_row( "SELECT COUNT(*) n, MIN(b.created_at) oldest FROM {$p}bookings b WHERE " . self::money_ok() . " AND b.confirmation_status = 'requested'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$due = (array) $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(b.total_minor - b.paid_minor),0) owed FROM {$p}bookings b WHERE " . self::live() . " AND b.confirmation_status = 'confirmed' AND b.payment_state IN ('unpaid','partial') AND b.total_minor > b.paid_minor", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$age = 0;
		if ( ! empty( $req['oldest'] ) ) { $age = max( 0, (int) floor( ( current_time( 'timestamp' ) - strtotime( $req['oldest'] ) ) / DAY_IN_SECONDS ) ); }
		return array(
			'requests'     => (int) ( $req['n'] ?? 0 ),
			'oldest_days'  => $age,
			'to_collect_n' => (int) ( $due['n'] ?? 0 ),
			'owed_minor'   => (int) ( $due['owed'] ?? 0 ),
			'orders_stuck' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}order_links WHERE state = 'needs_attention'" ), // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/** The next visits, soonest first. $staff_id limits it to one team member's own. */
	public static function upcoming( int $staff_id = 0, int $limit = 5 ): array {
		global $wpdb;
		$p     = self::p();
		$today = current_time( 'Y-m-d' );
		$in7   = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		$mine  = $staff_id ? $wpdb->prepare( ' AND b.staff_id = %d', $staff_id ) : '';
		$sql   = $wpdb->prepare( "SELECT b.id, b.appointment_date d, b.appointment_start_time t, b.customer_name customer, b.total_minor total, b.entitlement_id, b.confirmation_status st, s.name staff,
			(SELECT i.product_name FROM {$p}booking_items i WHERE i.booking_id = b.id ORDER BY i.id LIMIT 1) service,
			(SELECT COUNT(*) FROM {$p}booking_items i WHERE i.booking_id = b.id) items
			FROM {$p}bookings b LEFT JOIN {$p}staff s ON s.id = b.staff_id
			WHERE " . self::live() . " AND b.appointment_date >= %s AND b.appointment_date <= %s{$mine}
			ORDER BY b.appointment_date, b.appointment_start_time LIMIT %d", $today, $in7, $limit ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (array) $wpdb->get_results( $sql, ARRAY_A );
	}

	/** Everything below is slower to work out, so it is kept for a few minutes. */
	public static function growth(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) { return $cached; }
		$data = self::build_growth();
		set_transient( self::CACHE, $data, 5 * MINUTE_IN_SECONDS );
		return $data;
	}

	private static function build_growth(): array {
		global $wpdb;
		$p        = self::p();
		$plans_on = BusinessConfiguration::enabled( 'plans' );
		$moneyok  = self::money_ok();

		// Customers, by email, and how many come back.
		$cust = (array) $wpdb->get_row( "SELECT COUNT(*) total, COALESCE(SUM(n > 1),0) repeaters FROM (SELECT LOWER(b.customer_email) e, COUNT(*) n FROM {$p}bookings b WHERE {$moneyok} AND b.customer_email <> '' GROUP BY e) x", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		// Bookings from customers who had booked before. The first order is never counted.
		$rep = (array) $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(b.total_minor),0) v, COUNT(DISTINCT LOWER(b.customer_email)) c FROM {$p}bookings b WHERE {$moneyok} AND b.customer_email <> '' AND b.confirmation_status = 'confirmed' AND EXISTS (SELECT 1 FROM {$p}bookings o WHERE LOWER(o.customer_email) = LOWER(b.customer_email) AND o.id < b.id AND " . self::money_ok( 'o' ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$plans = array( 'n' => 0, 'v' => 0, 'visits' => 0 );
		if ( $plans_on ) {
			$pl    = (array) $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(amount_paid_minor),0) v FROM {$p}entitlements WHERE amount_paid_minor > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			$plans = array( 'n' => (int) ( $pl['n'] ?? 0 ), 'v' => (int) ( $pl['v'] ?? 0 ), 'visits' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}bookings b WHERE " . self::live() . ' AND b.entitlement_id > 0' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$referred = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}referral_attributions WHERE status <> 'reversed'" ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Order size: paid before tax, for bookings that were paid for (not plan visits).
		$values = array_map( 'intval', (array) $wpdb->get_col( "SELECT (b.total_minor - b.tax_minor) FROM {$p}bookings b WHERE {$moneyok} AND (b.entitlement_id IS NULL OR b.entitlement_id = 0) AND b.total_minor > 0 LIMIT 5000" ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Services: how often booked and what each brought in.
		$services = array();
		foreach ( (array) $wpdb->get_results( "SELECT SUBSTRING_INDEX(i.product_name, ' — ', 1) name, COUNT(DISTINCT i.booking_id) cnt, COALESCE(SUM(i.line_minor),0) rev FROM {$p}booking_items i JOIN {$p}bookings b ON b.id = i.booking_id WHERE {$moneyok} AND i.product_name <> '' GROUP BY name ORDER BY cnt DESC, rev DESC LIMIT 12", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$services[] = array( 'name' => (string) $r['name'], 'count' => (int) $r['cnt'], 'revenue_minor' => (int) $r['rev'] );
		}
		$pairs = array();
		foreach ( (array) $wpdb->get_results( "SELECT SUBSTRING_INDEX(a.product_name, ' — ', 1) a, SUBSTRING_INDEX(c.product_name, ' — ', 1) b, COUNT(DISTINCT a.booking_id) n FROM {$p}booking_items a JOIN {$p}booking_items c ON c.booking_id = a.booking_id AND a.product_name < c.product_name JOIN {$p}bookings b ON b.id = a.booking_id WHERE {$moneyok} AND a.product_name <> '' AND c.product_name <> '' GROUP BY a.product_name, c.product_name ORDER BY n DESC LIMIT 1", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$pairs[] = array( 'a' => (string) $r['a'], 'b' => (string) $r['b'], 'n' => (int) $r['n'] );
		}
		$mix = array( 'single_n' => 0, 'single_avg' => 0, 'multi_n' => 0, 'multi_avg' => 0 );
		foreach ( (array) $wpdb->get_results( "SELECT (x.items > 1) multi, COUNT(*) n, AVG(x.total) avg FROM (SELECT b.total_minor total, (SELECT COUNT(*) FROM {$p}booking_items i WHERE i.booking_id = b.id) items FROM {$p}bookings b WHERE {$moneyok} AND (b.entitlement_id IS NULL OR b.entitlement_id = 0) AND b.total_minor > 0) x GROUP BY multi", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$k = $r['multi'] ? 'multi' : 'single';
			$mix[ $k . '_n' ] = (int) $r['n']; $mix[ $k . '_avg' ] = (float) $r['avg'];
		}
		$weekdays = array();
		foreach ( (array) $wpdb->get_results( "SELECT DAYOFWEEK(b.appointment_date) d, COUNT(*) n FROM {$p}bookings b WHERE " . self::live() . ' AND b.appointment_date IS NOT NULL GROUP BY d', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$weekdays[ (int) $r['d'] ] = (int) $r['n'];
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}bookings b WHERE " . self::live() . ' AND b.appointment_date IS NOT NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Team: visits in the next 7 days and jobs so far.
		$today = current_time( 'Y-m-d' );
		$in7   = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		$team  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.name, COUNT(b.id) jobs, COALESCE(SUM(b.appointment_date >= %s AND b.appointment_date <= %s),0) next7 FROM {$p}staff s LEFT JOIN {$p}bookings b ON b.staff_id = s.id AND " . self::live() . " WHERE s.status = 'active' GROUP BY s.id, s.name ORDER BY next7 DESC, jobs DESC LIMIT 8", $today, $in7 ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$completed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}bookings b WHERE {$moneyok} AND b.fulfilment_status = 'completed'" ); // phpcs:ignore WordPress.DB.PreparedSQL

		return array(
			'customers'   => (int) ( $cust['total'] ?? 0 ),
			'repeaters'   => (int) ( $cust['repeaters'] ?? 0 ),
			'repeat_n'    => (int) ( $rep['n'] ?? 0 ),
			'repeat_v'    => (int) ( $rep['v'] ?? 0 ),
			'repeat_c'    => (int) ( $rep['c'] ?? 0 ),
			'plans_on'    => $plans_on,
			'plans'       => $plans,
			'referred'    => $referred,
			'values'      => $values,
			'services'    => $services,
			'pairs'       => $pairs,
			'mix'         => $mix,
			'weekdays'    => $weekdays,
			'weekday_n'   => $total,
			'team'        => $team,
			'completed'   => $completed,
		);
	}

	/** Order Booster spend levels (minor units, smallest first) from the saved reward rules. */
	public static function booster_levels(): array {
		$rules = get_option( 'hvacb_unified_reward_rules_v1', array() );
		$out   = array();
		foreach ( is_array( $rules ) ? $rules : array() as $r ) {
			if ( ! is_array( $r ) || empty( $r['active'] ) || ! empty( $r['archived'] ) ) { continue; }
			if ( 'spend' === ( $r['trigger'] ?? '' ) && ! empty( $r['tier_group'] ) && (int) ( $r['min_paid_minor'] ?? 0 ) > 0 ) { $out[] = (int) $r['min_paid_minor']; }
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/** Which growth programs are on, read from the saved settings. */
	public static function programs(): array {
		$grow = get_option( 'hvacb_growth_addons_v1', array() );
		$grow = is_array( $grow ) ? $grow : array();
		$rep  = get_option( 'hvacb_reputation_settings', array() );
		$rep  = is_array( $rep ) ? $rep : array();
		return array(
			'referrals' => ! empty( $grow['referral_enabled'] ),
			'winback'   => ! empty( $grow['winback_enabled'] ),
			'reviews'   => ! empty( $rep['enabled'] ),
		);
	}
}
