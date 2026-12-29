<?php
namespace HVACB\Analytics;

use HVACB\Admin\DashboardData;
use HVACB\Core\BusinessConfiguration;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only numbers for the Owner Dashboard, for any date range.
 *
 * Counting rules (one place):
 *  - A booking counts when it succeeded, is not cancelled, declined, a test or an enquiry (DashboardData::live). Refunded bookings are left out of counts and value.
 *  - Bookings, value, customers, returning customers and the funnel follow the date the booking was MADE.
 *  - Money received and refunded follow the date of the payment or refund in FluentCart (successful charges; refund rows). Test bookings are left out.
 *  - Customers are counted once each (COUNT DISTINCT on email), never added up across days.
 *  - Days are the site's own days: the stored UTC times are shifted before they are cut into days.
 * Figures that are not available come back as null, never as zero.
 */
final class Metrics {
	private static function p(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_';
	}

	/** UTC start of a local day, as a database datetime. */
	public static function lo( string $d ): string {
		return ( new \DateTimeImmutable( $d . ' 00:00:00', wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** UTC start of the local day AFTER $d (exclusive end). */
	public static function hi( string $d ): string {
		return self::lo( Period::add_days( $d, 1 ) );
	}

	private static function offset(): int {
		return (int) wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) );
	}

	private static function day_of( string $col ): string {
		return 'DATE(DATE_ADD(' . $col . ', INTERVAL ' . self::offset() . ' SECOND))';
	}

	/** Booking that counts, for alias b (cancelled, declined, test and enquiry are left out). */
	private static function counted( string $a = 'b' ): string {
		return DashboardData::money_ok( $a );
	}

	private static function tx_table(): string {
		global $wpdb;
		static $ok = null;
		$t = $wpdb->prefix . 'fct_order_transactions';
		if ( null === $ok ) { $ok = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); }
		return $ok ? $t : '';
	}

	/** First local day with a real booking, or '' when there is none. */
	public static function first_date(): string {
		global $wpdb;
		$min = $wpdb->get_var( 'SELECT MIN(b.created_at) FROM ' . self::p() . 'bookings b WHERE b.is_test = 0 AND b.is_enquiry = 0' ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $min ) { return ''; }
		return ( new \DateTimeImmutable( (string) $min, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/** One range, all headline figures. */
	public static function snapshot( string $s, string $e ): array {
		global $wpdb;
		$p  = self::p();
		$lo = self::lo( $s );
		$hi = self::hi( $e );
		$ok = self::counted( 'b' );

		$real = "b.is_test = 0 AND b.is_enquiry = 0 AND b.confirmation_status <> 'declined' AND b.status IN ('success','cancelled')";
		$row  = (array) $wpdb->get_row( $wpdb->prepare(
			"SELECT
				COUNT(*) all_n,
				SUM(b.status = 'cancelled' OR b.cancelled_at IS NOT NULL) canc,
				SUM({$ok}) n,
				COALESCE(SUM(CASE WHEN {$ok} THEN b.total_minor END),0) billed,
				SUM({$ok} AND b.confirmation_status = 'confirmed') confirmed,
				SUM({$ok} AND b.fulfilment_status = 'completed') completed,
				SUM({$ok} AND b.fulfilment_status = 'completed' AND b.payment_state = 'paid') paid_done,
				SUM({$ok} AND b.no_show_at IS NOT NULL) no_show,
				SUM({$ok} AND b.rescheduled_at IS NOT NULL) resched,
				SUM({$ok} AND b.payment_state = 'paid') st_paid,
				SUM({$ok} AND b.payment_state = 'partial') st_part,
				SUM({$ok} AND b.payment_state = 'unpaid') st_unpaid,
				SUM({$ok} AND b.entitlement_id > 0) st_plan
			FROM {$p}bookings b WHERE {$real} AND b.created_at >= %s AND b.created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
			$lo, $hi
		), ARRAY_A );

		$exists = "EXISTS (SELECT 1 FROM {$p}bookings o WHERE LOWER(o.customer_email) = LOWER(b.customer_email) AND o.id < b.id AND o.confirmation_status = 'confirmed' AND " . self::counted( 'o' ) . ')';
		$cust   = (array) $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT LOWER(b.customer_email)) uniq, COUNT(*) with_email, COALESCE(SUM({$exists}),0) ret_n FROM {$p}bookings b WHERE {$ok} AND b.customer_email <> '' AND b.created_at >= %s AND b.created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
			$lo, $hi
		), ARRAY_A );

		$pay = self::payments( $s, $e );

		$n = (int) ( $row['n'] ?? 0 );
		return array(
			'bookings'      => $n,
			'billed'        => (int) ( $row['billed'] ?? 0 ),
			'avg_booking'   => $n > 0 ? (int) round( (int) $row['billed'] / $n ) : null,
			'confirmed'     => (int) ( $row['confirmed'] ?? 0 ),
			'completed'     => (int) ( $row['completed'] ?? 0 ),
			'paid_done'     => (int) ( $row['paid_done'] ?? 0 ),
			'cancelled'     => (int) ( $row['canc'] ?? 0 ),
			'all_requests'  => (int) ( $row['all_n'] ?? 0 ),
			'no_show'       => (int) ( $row['no_show'] ?? 0 ),
			'rescheduled'   => (int) ( $row['resched'] ?? 0 ),
			'states'        => array( 'paid' => (int) ( $row['st_paid'] ?? 0 ), 'partial' => (int) ( $row['st_part'] ?? 0 ), 'unpaid' => (int) ( $row['st_unpaid'] ?? 0 ), 'plan' => (int) ( $row['st_plan'] ?? 0 ) ),
			'customers'     => (int) ( $cust['uniq'] ?? 0 ),
			'with_email'    => (int) ( $cust['with_email'] ?? 0 ),
			'returning'     => (int) ( $cust['ret_n'] ?? 0 ),
			'collected'     => $pay['collected'],
			'refunded'      => $pay['refunded'],
			'failed'        => $pay['failed'],
			'methods'       => $pay['methods'],
		);
	}

	/** Money received and refunded in a range, by the date of the payment or refund. null when FluentCart's table is not there. */
	public static function payments( string $s, string $e ): array {
		global $wpdb;
		$none = array( 'collected' => null, 'refunded' => null, 'failed' => null, 'methods' => array(), 'days' => array() );
		$tx   = self::tx_table();
		if ( '' === $tx ) { return $none; }
		$p    = self::p();
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::day_of( 't.created_at' ) . " d, t.transaction_type tt, t.status st, t.payment_method pm, COUNT(*) n, COALESCE(SUM(t.total),0) amt
			FROM {$tx} t
			JOIN {$p}order_links ol ON ol.order_id = t.order_id AND ol.role = 'primary'
			JOIN {$p}bookings b ON b.id = ol.booking_id AND b.is_test = 0 AND b.is_enquiry = 0
			WHERE t.created_at >= %s AND t.created_at < %s
				AND ( (t.transaction_type = 'charge' AND t.status IN ('succeeded','failed')) OR (t.transaction_type = 'refund' AND t.status = 'refunded') )
			GROUP BY d, tt, st, pm", // phpcs:ignore WordPress.DB.PreparedSQL
			self::lo( $s ), self::hi( $e )
		), ARRAY_A );
		$out = array( 'collected' => 0, 'refunded' => 0, 'failed' => 0, 'methods' => array(), 'days' => array() );
		foreach ( $rows as $r ) {
			$amt = (int) $r['amt'];
			$d   = (string) $r['d'];
			if ( 'charge' === $r['tt'] && 'succeeded' === $r['st'] ) {
				$out['collected'] += $amt;
				$m = (string) $r['pm'];
				$out['methods'][ $m ] = ( $out['methods'][ $m ] ?? 0 ) + $amt;
				$out['days'][ $d ]['c'] = ( $out['days'][ $d ]['c'] ?? 0 ) + $amt;
			} elseif ( 'charge' === $r['tt'] ) {
				$out['failed'] += (int) $r['n'];
			} else {
				$out['refunded'] += $amt;
				$out['days'][ $d ]['r'] = ( $out['days'][ $d ]['r'] ?? 0 ) + $amt;
			}
		}
		arsort( $out['methods'] );
		return $out;
	}

	/** Per-bar series for a range: bookings, billed value, money received, refunded. */
	public static function series( string $s, string $e, string $gran ): array {
		global $wpdb;
		$p   = self::p();
		$ok  = self::counted( 'b' );
		$day = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::day_of( 'b.created_at' ) . " d, COUNT(*) n, COALESCE(SUM(b.total_minor),0) v FROM {$p}bookings b WHERE {$ok} AND b.created_at >= %s AND b.created_at < %s GROUP BY d", // phpcs:ignore WordPress.DB.PreparedSQL
			self::lo( $s ), self::hi( $e )
		), ARRAY_A ) as $r ) {
			$day[ $r['d'] ] = array( (int) $r['n'], (int) $r['v'] );
		}
		$pay = self::payments( $s, $e );
		$out = array( 'labels' => array(), 'ranges' => array(), 'bookings' => array(), 'billed' => array(), 'collected' => array(), 'refunded' => array() );
		foreach ( Period::buckets( $s, $e, $gran ) as $b ) {
			$n = 0; $v = 0; $c = 0; $r = 0;
			for ( $d = $b[0]; $d <= $b[1]; $d = Period::add_days( $d, 1 ) ) {
				$n += $day[ $d ][0] ?? 0;
				$v += $day[ $d ][1] ?? 0;
				$c += $pay['days'][ $d ]['c'] ?? 0;
				$r += $pay['days'][ $d ]['r'] ?? 0;
			}
			$out['labels'][]    = $b[0];
			$out['ranges'][]    = $b[0] === $b[1] ? $b[0] : $b[0] . '|' . $b[1];
			$out['bookings'][]  = $n;
			$out['billed'][]    = $v;
			$out['collected'][] = null === $pay['collected'] ? null : $c;
			$out['refunded'][]  = null === $pay['refunded'] ? null : $r;
		}
		return $out;
	}

	/** Top services by value for bookings made in the range. */
	public static function services( string $s, string $e, int $limit = 6 ): array {
		global $wpdb;
		$p  = self::p();
		$ok = self::counted( 'b' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT SUBSTRING_INDEX(i.product_name, ' \xE2\x80\x94 ', 1) name, COUNT(DISTINCT i.booking_id) n, COALESCE(SUM(i.line_minor),0) v
			FROM {$p}booking_items i JOIN {$p}bookings b ON b.id = i.booking_id
			WHERE {$ok} AND i.product_name <> '' AND b.created_at >= %s AND b.created_at < %s
			GROUP BY name ORDER BY v DESC, n DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
			self::lo( $s ), self::hi( $e ), $limit
		), ARRAY_A );
		return array_map( static function ( $r ) { return array( 'name' => (string) $r['name'], 'count' => (int) $r['n'], 'value' => (int) $r['v'] ); }, $rows );
	}

	/** Jobs and value per active team member for bookings made in the range. */
	public static function team( string $s, string $e ): array {
		global $wpdb;
		$p  = self::p();
		$ok = self::counted( 'b' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT st.name, COUNT(b.id) jobs, COALESCE(SUM(b.total_minor),0) v, COALESCE(SUM(b.fulfilment_status = 'completed'),0) done
			FROM {$p}staff st LEFT JOIN {$p}bookings b ON b.staff_id = st.id AND {$ok} AND b.created_at >= %s AND b.created_at < %s
			WHERE st.status = 'active' GROUP BY st.id, st.name ORDER BY jobs DESC, v DESC LIMIT 8", // phpcs:ignore WordPress.DB.PreparedSQL
			self::lo( $s ), self::hi( $e )
		), ARRAY_A );
		return array_map( static function ( $r ) { return array( 'name' => (string) $r['name'], 'jobs' => (int) $r['jobs'], 'value' => (int) $r['v'], 'done' => (int) $r['done'] ); }, $rows );
	}

	/** Busy times: bookings for appointments in the range, by weekday (Mon..Sun) and time block. */
	public static function busy( string $s, string $e ): array {
		global $wpdb;
		$p  = self::p();
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT DAYOFWEEK(b.appointment_date) d, HOUR(b.appointment_start_time) h, COUNT(*) n FROM ' . $p . 'bookings b WHERE ' . DashboardData::live( 'b' ) . ' AND b.appointment_date >= %s AND b.appointment_date <= %s AND b.appointment_start_time IS NOT NULL GROUP BY d, h', // phpcs:ignore WordPress.DB.PreparedSQL
			$s, $e
		), ARRAY_A );
		$grid = array_fill( 0, 5, array_fill( 0, 7, 0 ) );
		$tot  = 0;
		foreach ( $rows as $r ) {
			$h   = (int) $r['h'];
			$blk = $h < 11 ? 0 : ( $h < 13 ? 1 : ( $h < 15 ? 2 : ( $h < 17 ? 3 : 4 ) ) );
			$dow = ( (int) $r['d'] + 5 ) % 7; // MySQL 1=Sunday -> 0=Monday
			$grid[ $blk ][ $dow ] += (int) $r['n'];
			$tot += (int) $r['n'];
		}
		return array( 'grid' => $grid, 'total' => $tot );
	}

	/**
	 * Rewards for a range: what each programme gave and what was used, counted exactly. The "with a reward" against "without"
	 * averages are an ESTIMATE (a link, not proof of cause): bookings made in the range that earned or used the reward,
	 * against the other bookings made in the same range. Test bookings are left out. Missing tables give null, never zero.
	 */
	public static function rewards( string $s, string $e ): array {
		global $wpdb;
		$p   = self::p();
		$lo  = self::lo( $s );
		$hi  = self::hi( $e );
		$t0  = (int) strtotime( $lo . ' UTC' );
		$t1  = (int) strtotime( $hi . ' UTC' );
		$ok  = self::counted( 'b' );
		$tbl = static function ( string $t ) use ( $wpdb ) { return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); };
		$out = array( 'programs' => DashboardData::programs(), 'points' => null, 'booster' => null, 'referrals' => null, 'winback' => null, 'reviews' => null );

		// Bookings made in the range that are in $ids, against those that are not (count and average order).
		$cmp = static function ( array $ids ) use ( $wpdb, $p, $ok, $lo, $hi ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
			$in  = $ids ? implode( ',', $ids ) : '0';
			$r   = (array) $wpdb->get_row( $wpdb->prepare(
				"SELECT COALESCE(SUM(b.id IN ({$in})),0) wn, COALESCE(SUM(CASE WHEN b.id IN ({$in}) THEN b.total_minor END),0) wv, COALESCE(SUM(b.id NOT IN ({$in})),0) xn, COALESCE(SUM(CASE WHEN b.id NOT IN ({$in}) THEN b.total_minor END),0) xv FROM {$p}bookings b WHERE {$ok} AND b.created_at >= %s AND b.created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$lo, $hi
			), ARRAY_A );
			$wn = (int) ( $r['wn'] ?? 0 ); $xn = (int) ( $r['xn'] ?? 0 );
			return array( 'with_n' => $wn, 'with_avg' => $wn > 0 ? (int) round( (int) $r['wv'] / $wn ) : null, 'without_n' => $xn, 'without_avg' => $xn > 0 ? (int) round( (int) $r['xv'] / $xn ) : null );
		};

		$log = $wpdb->prefix . 'myCRED_log';
		if ( $tbl( $log ) ) {
			$earn = static function ( string $ref ) use ( $wpdb, $p, $log, $t0, $t1 ) {
				return (array) $wpdb->get_row( $wpdb->prepare(
					"SELECT COALESCE(SUM(l.creds),0) pts, COUNT(DISTINCT l.ref_id) n FROM {$log} l JOIN {$p}bookings b ON b.id = l.ref_id AND b.is_test = 0 AND b.is_enquiry = 0 WHERE l.ref = %s AND l.time >= %d AND l.time < %d", // phpcs:ignore WordPress.DB.PreparedSQL
					$ref, $t0, $t1
				), ARRAY_A );
			};
			$done = $earn( 'hvacb_booking_completed' );
			$mile = $earn( 'hvacb_booking_milestone' );
			$used = (array) $wpdb->get_row( $wpdb->prepare(
				"SELECT COALESCE(-SUM(l.creds),0) pts, COALESCE(SUM(l.ref = 'hvacb_redeem'),0) spent, COALESCE(SUM(l.ref = 'hvacb_redeem_cancel'),0) undone FROM {$log} l WHERE l.ref IN ('hvacb_redeem','hvacb_redeem_cancel') AND l.time >= %d AND l.time < %d", // phpcs:ignore WordPress.DB.PreparedSQL
				$t0, $t1
			), ARRAY_A );
			$unused = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CAST(meta_value AS SIGNED)),0) FROM {$wpdb->usermeta} WHERE meta_key = %s AND CAST(meta_value AS SIGNED) > 0", 'mycred_default' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$use_ids = $wpdb->get_col( "SELECT DISTINCT ol.booking_id FROM {$log} l JOIN {$p}order_links ol ON ol.order_id = l.ref_id AND ol.role = 'primary' WHERE l.ref = 'hvacb_redeem'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$mile_ids = $wpdb->get_col( "SELECT DISTINCT l.ref_id FROM {$log} l WHERE l.ref = 'hvacb_booking_milestone'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$uses = max( 0, (int) ( $used['spent'] ?? 0 ) - (int) ( $used['undone'] ?? 0 ) );
			$out['points']  = array( 'given' => (int) ( $done['pts'] ?? 0 ), 'jobs' => (int) ( $done['n'] ?? 0 ), 'used' => max( 0, (int) ( $used['pts'] ?? 0 ) ), 'uses' => $uses, 'unused_now' => $unused, 'est' => $cmp( (array) $use_ids ) );
			$out['booster'] = array( 'given' => (int) ( $mile['pts'] ?? 0 ), 'bookings' => (int) ( $mile['n'] ?? 0 ), 'est' => $cmp( (array) $mile_ids ) );
		}

		$ra = $p . 'referral_attributions';
		if ( $tbl( $ra ) ) {
			$r = (array) $wpdb->get_row( $wpdb->prepare(
				"SELECT COUNT(*) total, COALESCE(SUM(a.status <> 'reversed'),0) active, COALESCE(SUM(a.status = 'reversed'),0) reversed_n, COALESCE(SUM(CASE WHEN a.status <> 'reversed' AND {$ok} THEN b.total_minor END),0) v FROM {$ra} a JOIN {$p}bookings b ON b.id = a.booking_id AND b.is_test = 0 WHERE a.created_at >= %s AND a.created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$lo, $hi
			), ARRAY_A );
			$out['referrals'] = array( 'total' => (int) ( $r['total'] ?? 0 ), 'active' => (int) ( $r['active'] ?? 0 ), 'reversed' => (int) ( $r['reversed_n'] ?? 0 ), 'value' => (int) ( $r['v'] ?? 0 ) );
		}

		$gr = $p . 'growth_redemptions';
		if ( $tbl( $gr ) ) {
			$r = (array) $wpdb->get_row( $wpdb->prepare(
				"SELECT COUNT(*) issued, COALESCE(SUM(r.status IN ('used','applied')),0) used, COALESCE(SUM(CASE WHEN r.status IN ('used','applied') AND {$ok} THEN b.total_minor END),0) v FROM {$gr} r LEFT JOIN {$p}bookings b ON b.id = r.booking_id WHERE (r.redemption_key LIKE %s OR r.redemption_key LIKE %s OR r.reward_label LIKE %s) AND r.created_at >= %s AND r.created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
				'%winback%', '%win_back%', 'We miss%', $lo, $hi
			), ARRAY_A );
			$out['winback'] = array( 'issued' => (int) ( $r['issued'] ?? 0 ), 'used' => (int) ( $r['used'] ?? 0 ), 'value' => (int) ( $r['v'] ?? 0 ) );
		}

		$fb = $p . 'feedback';
		if ( $tbl( $fb ) ) {
			$r = (array) $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, AVG(rating) avg FROM {$fb} WHERE created_at >= %s AND created_at < %s", $lo, $hi ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			$out['reviews'] = array( 'received' => (int) ( $r['n'] ?? 0 ), 'avg' => isset( $r['avg'] ) && null !== $r['avg'] ? round( (float) $r['avg'], 1 ) : null, 'completed' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}bookings b WHERE {$ok} AND b.fulfilment_status = 'completed' AND b.created_at >= %s AND b.created_at < %s", $lo, $hi ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$out['sources'] = self::sources( $s, $e );
		return $out;
	}

	/**
	 * Where the booked value came from. Each booking made in the range is counted once, under the FIRST reason that applies:
	 * plan visit, friend referral, We miss you offer, other reward voucher, points spent, repeat customer, first order.
	 * Worked out from what is already stored (no new field), so it covers past bookings too. The cost of rewards is shown only
	 * where it is recorded: points spent and fixed-amount vouchers. Percentage and free-service rewards have no recorded cost.
	 */
	public static function sources( string $s, string $e ): ?array {
		global $wpdb;
		$p   = self::p();
		$lo  = self::lo( $s );
		$hi  = self::hi( $e );
		$ok  = self::counted( 'b' );
		$tbl = static function ( string $t ) use ( $wpdb ) { return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ); };
		$ra  = $p . 'referral_attributions';
		$gr  = $p . 'growth_redemptions';
		$log = $wpdb->prefix . 'myCRED_log';
		if ( ! $tbl( $ra ) || ! $tbl( $gr ) ) { return null; }
		$pts = $tbl( $log )
			? "WHEN EXISTS (SELECT 1 FROM {$log} l JOIN {$p}order_links ol ON ol.order_id = l.ref_id AND ol.role = 'primary' WHERE ol.booking_id = b.id AND l.ref IN ('hvacb_redeem','hvacb_redeem_cancel') GROUP BY l.ref_id HAVING SUM(l.creds) < 0) THEN 'points'"
			: '';
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT k, COUNT(*) n, COALESCE(SUM(v),0) v FROM (SELECT b.total_minor v, CASE
				WHEN b.entitlement_id > 0 THEN 'plan'
				WHEN EXISTS (SELECT 1 FROM {$ra} a WHERE a.booking_id = b.id AND a.status <> 'reversed') THEN 'referral'
				WHEN EXISTS (SELECT 1 FROM {$gr} r WHERE r.booking_id = b.id AND r.status IN ('used','applied') AND (r.redemption_key LIKE '%%winback%%' OR r.redemption_key LIKE '%%win\_back%%' OR r.reward_label LIKE 'We miss%%')) THEN 'winback'
				WHEN EXISTS (SELECT 1 FROM {$gr} r WHERE r.booking_id = b.id AND r.status IN ('used','applied')) THEN 'reward'
				{$pts}
				WHEN b.customer_email <> '' AND EXISTS (SELECT 1 FROM {$p}bookings o WHERE LOWER(o.customer_email) = LOWER(b.customer_email) AND o.id < b.id AND o.confirmation_status = 'confirmed' AND " . self::counted( 'o' ) . ") THEN 'repeat'
				ELSE 'first' END k
				FROM {$p}bookings b WHERE {$ok} AND b.created_at >= %s AND b.created_at < %s) x GROUP BY k", // phpcs:ignore WordPress.DB.PreparedSQL
			$lo, $hi
		), ARRAY_A );
		$by = array();
		foreach ( $rows as $r ) { $by[ (string) $r['k'] ] = array( 'n' => (int) $r['n'], 'v' => (int) $r['v'] ); }
		$all = array();
		foreach ( array( 'first', 'repeat', 'plan', 'referral', 'winback', 'reward', 'points' ) as $k ) { $all[ $k ] = $by[ $k ] ?? array( 'n' => 0, 'v' => 0 ); }

		// Recorded cost: fixed-amount vouchers applied in the range; points spent in the range at the saved point value.
		$v = (array) $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN r.reward_type = 'fixed_discount' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(r.data, '$.value_minor')) AS UNSIGNED) END),0) fixed_minor, COALESCE(SUM(r.reward_type <> 'fixed_discount'),0) other_n FROM {$gr} r WHERE r.status IN ('used','applied') AND r.updated_at >= %s AND r.updated_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL
			$lo, $hi
		), ARRAY_A );
		$spent = 0;
		if ( $tbl( $log ) ) {
			$spent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(-SUM(creds),0) FROM {$log} WHERE ref IN ('hvacb_redeem','hvacb_redeem_cancel') AND time >= %d AND time < %d", (int) strtotime( $lo . ' UTC' ), (int) strtotime( $hi . ' UTC' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$set   = get_option( 'hvacb_rewards_settings', array() );
		$value = is_array( $set ) && isset( $set['redeem_point_value'] ) ? (float) $set['redeem_point_value'] : 1.0;
		return array(
			'by'   => $all,
			'cost' => array( 'points_minor' => (int) round( max( 0, $spent ) * $value * 100 ), 'vouchers_minor' => (int) ( $v['fixed_minor'] ?? 0 ), 'unrecorded_n' => (int) ( $v['other_n'] ?? 0 ) ),
		);
	}

	/** Right-now figures. They never follow the date range. */
	public static function live(): array {
		global $wpdb;
		$p     = self::p();
		$today = current_time( 'Y-m-d' );
		$live  = DashboardData::live( 'b' );
		$due   = "b.confirmation_status = 'confirmed' AND b.payment_state IN ('unpaid','partial') AND b.total_minor > b.paid_minor";
		$row   = (array) $wpdb->get_row(
			"SELECT
				SUM(b.confirmation_status = 'requested') requests,
				SUM(b.confirmation_status = 'confirmed' AND b.payment_evidence_status = 'reported' AND b.payment_state IN ('unpaid','partial')) to_check,
				SUM({$due}) unpaid_n,
				COALESCE(SUM(CASE WHEN {$due} THEN b.total_minor - b.paid_minor END),0) owed,
				SUM({$due} AND b.created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 DAY)) over60_n
			FROM {$p}bookings b WHERE {$live} AND b.payment_state <> 'refunded'", // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$aging = (array) $wpdb->get_results(
			"SELECT CASE WHEN b.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) THEN 0 WHEN b.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) THEN 1 WHEN b.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 DAY) THEN 2 ELSE 3 END k, COUNT(*) n, COALESCE(SUM(b.total_minor - b.paid_minor),0) v
			FROM {$p}bookings b WHERE {$live} AND {$due} GROUP BY k", // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$ages = array( array( 'n' => 0, 'v' => 0 ), array( 'n' => 0, 'v' => 0 ), array( 'n' => 0, 'v' => 0 ), array( 'n' => 0, 'v' => 0 ) );
		foreach ( $aging as $a ) { $ages[ (int) $a['k'] ] = array( 'n' => (int) $a['n'], 'v' => (int) $a['v'] ); }
		// Customers who still hold points but have not booked for 90 days (matched by email).
		$quiet = (array) $wpdb->get_row(
			"SELECT COUNT(*) n, COALESCE(SUM(x.pts),0) pts FROM (SELECT u.ID, CAST(um.meta_value AS SIGNED) pts, MAX(b.created_at) last_at FROM {$wpdb->users} u JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = 'mycred_default' JOIN {$p}bookings b ON LOWER(b.customer_email) = LOWER(u.user_email) AND " . self::counted( 'b' ) . ' GROUP BY u.ID, um.meta_value HAVING pts > 0 AND last_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY)) x', // phpcs:ignore WordPress.DB.PreparedSQL
			ARRAY_A
		);
		$plans_on = BusinessConfiguration::enabled( 'plans' );
		return array(
			'quiet_n'      => (int) ( $quiet['n'] ?? 0 ),
			'quiet_pts'    => (int) ( $quiet['pts'] ?? 0 ),
			'requests'     => (int) ( $row['requests'] ?? 0 ),
			'to_check'     => (int) ( $row['to_check'] ?? 0 ),
			'unpaid_n'     => (int) ( $row['unpaid_n'] ?? 0 ),
			'owed'         => (int) ( $row['owed'] ?? 0 ),
			'over60_n'     => (int) ( $row['over60_n'] ?? 0 ),
			'aging'        => $ages,
			'today_n'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}bookings b WHERE {$live} AND b.appointment_date = %s", $today ) ), // phpcs:ignore WordPress.DB.PreparedSQL
			'plans_on'     => $plans_on,
			'plans_ending' => $plans_on ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}entitlements WHERE status = 'active' AND expires_on IS NOT NULL AND expires_on BETWEEN %s AND %s", $today, Period::add_days( $today, 30 ) ) ) : 0, // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}
}
