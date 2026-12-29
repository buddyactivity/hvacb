<?php
/**
 * Challenges: schedule boundaries, order eligibility, winner selection, name masking and round states.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Challenges\ChallengeEligibility as E;
use HVACB\Challenges\ChallengeSchedule as S;
use HVACB\Challenges\ChallengeSelection as Sel;
use HVACB\Challenges\NameMask;
use HVACB\Challenges\RoundState;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Challenges\ChallengeSchedule' );

function ch_utc( int $ts ): string {
	return gmdate( 'Y-m-d H:i', $ts );
}

test( 'a daily window starts and ends at LOCAL midnight, stored as UTC', function () {
	$r = S::round( 'daily', 'Asia/Kolkata', '2026-12-07', 0 );
	assert_same( '2026-12-06 18:30', ch_utc( $r['start_ts'] ) );
	assert_same( '2026-12-07 18:30', ch_utc( $r['end_ts'] ) );
	assert_same( 'daily:2026-12-07', $r['key'] );
} );

test( 'a daily window is 23 or 25 hours across a clock change, not a fixed 24', function () {
	$spring = S::round( 'daily', 'America/New_York', '2026-03-08', 0 );
	assert_same( 23 * 3600, $spring['end_ts'] - $spring['start_ts'] );
	$autumn = S::round( 'daily', 'America/New_York', '2026-11-01', 0 );
	assert_same( 25 * 3600, $autumn['end_ts'] - $autumn['start_ts'] );
} );

test( 'calendar boundaries: the next Monday, the 1st, the next quarter and 1 January', function () {
	assert_same( '2026-12-14', S::first_start( 'weekly', '2026-12-09' ) );
	assert_same( '2026-12-07', S::first_start( 'weekly', '2026-12-07' ), 'a Monday stays' );
	assert_same( '2026-12-14', S::first_start( 'weekly', '2026-12-13' ), 'a Sunday moves to Monday' );
	assert_same( '2027-01-01', S::first_start( 'monthly', '2026-12-07' ) );
	assert_same( '2026-12-01', S::first_start( 'monthly', '2026-12-01' ) );
	assert_same( '2026-04-01', S::first_start( 'quarterly', '2026-02-15' ) );
	assert_same( '2026-04-01', S::first_start( 'quarterly', '2026-04-01' ) );
	assert_same( '2026-07-01', S::first_start( 'quarterly', '2026-05-01' ) );
	assert_same( '2027-01-01', S::first_start( 'quarterly', '2026-12-07' ) );
	assert_same( '2027-01-01', S::first_start( 'yearly', '2026-12-07' ) );
	assert_same( '2027-01-01', S::first_start( 'yearly', '2027-01-01' ) );
	assert_same( '', S::first_start( 'monthly', '2026-02-31' ), 'no date rollover' );
	assert_same( '', S::first_start( 'fortnightly', '2026-12-07' ) );
} );

test( 'a month is as long as the calendar says, including a leap February', function () {
	$day  = 86400;
	$leap = S::round( 'monthly', 'Asia/Kolkata', '2028-02-01', 0 );
	assert_same( 29 * $day, $leap['end_ts'] - $leap['start_ts'] );
	$next = S::round( 'monthly', 'Asia/Kolkata', '2028-02-01', 1 );
	assert_same( 31 * $day, $next['end_ts'] - $next['start_ts'] );
	$plain = S::round( 'monthly', 'Asia/Kolkata', '2027-02-01', 0 );
	assert_same( 28 * $day, $plain['end_ts'] - $plain['start_ts'] );
	assert_same( '2026-03-01', S::round( 'monthly', 'Asia/Kolkata', '2026-01-01', 2 )['start_local'] );
} );

test( 'rounds of one challenge never overlap and never repeat a key', function () {
	foreach ( array( 'daily', 'weekly', 'monthly', 'quarterly', 'yearly' ) as $rec ) {
		$p = S::preview( $rec, 'Europe/London', '2026-12-07', 6 );
		assert_same( 6, count( $p ), $rec );
		$keys = array();
		foreach ( $p as $i => $r ) {
			assert_true( $r['start_ts'] < $r['end_ts'], $rec );
			if ( $i > 0 ) {
				assert_same( $p[ $i - 1 ]['end_ts'], $r['start_ts'], $rec . ' touches but does not overlap' );
			}
			$keys[ $r['key'] ] = true;
		}
		assert_same( 6, count( $keys ), $rec );
	}
} );

test( 'a one-time challenge includes its last day, and refuses a bad date or zone', function () {
	$r = S::round( 'once', 'Asia/Kolkata', '2026-12-10', 0, '2026-12-12' );
	assert_same( '2026-12-13', $r['end_local'] );
	assert_same( '2026-12-09 18:30', ch_utc( $r['start_ts'] ) );
	assert_same( '2026-12-12 18:30', ch_utc( $r['end_ts'] ) );
	assert_same( null, S::round( 'once', 'Asia/Kolkata', '2026-12-10', 1, '2026-12-12' ) );
	assert_same( null, S::round( 'once', 'Asia/Kolkata', '2026-12-10', 0, '2026-12-09' ), 'ends before it starts' );
	assert_same( null, S::round( 'once', 'Asia/Kolkata', '2026-12-10', 0, '2026-02-31' ) );
	assert_same( null, S::round( 'daily', 'Not/AZone', '2026-12-07', 0 ) );
	assert_same( null, S::round( 'daily', 'Asia/Kolkata', '2026-12-07', -1 ) );
} );

test( 'grace is calendar days after the end, bounded, and zero means no wait', function () {
	$r = S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', 7 );
	assert_same( 7 * 86400, $r['cutoff_ts'] - $r['end_ts'] );
	assert_same( S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', 0 )['end_ts'], S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', 0 )['cutoff_ts'] );
	assert_same( 30, S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', 99 )['grace_days'] );
	assert_same( 0, S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', -5 )['grace_days'] );
	$ny = S::round( 'daily', 'America/New_York', '2026-10-31', 0, '', 7 ); // grace crosses the autumn clock change.
	assert_same( 7 * 86400 + 3600, $ny['cutoff_ts'] - $ny['end_ts'], 'seven local days, not 168 hours' );
} );

test( 'the phase follows the clock and the boundaries are exact', function () {
	$r = S::round( 'daily', 'Asia/Kolkata', '2026-12-07', 0, '', 2 );
	assert_same( 'scheduled', S::phase( $r, $r['start_ts'] - 1 ) );
	assert_same( 'open', S::phase( $r, $r['start_ts'] ) );
	assert_same( 'open', S::phase( $r, $r['end_ts'] - 1 ) );
	assert_same( 'grace', S::phase( $r, $r['end_ts'] ) );
	assert_same( 'grace', S::phase( $r, $r['cutoff_ts'] - 1 ) );
	assert_same( 'finalizing', S::phase( $r, $r['cutoff_ts'] ) );
	assert_true( S::in_intake( $r['start_ts'], $r ), 'start is inclusive' );
	assert_false( S::in_intake( $r['end_ts'], $r ), 'end is exclusive' );
	assert_false( S::in_intake( $r['start_ts'] - 1, $r ) );
	assert_true( S::before_cutoff( $r['cutoff_ts'] - 1, $r ) );
	assert_false( S::before_cutoff( $r['cutoff_ts'], $r ), 'the cutoff itself is too late' );
	$z = S::round( 'daily', 'Asia/Kolkata', '2026-12-07', 0, '', 0 );
	assert_same( 'finalizing', S::phase( $z, $z['end_ts'] ), 'zero grace goes straight to finalizing' );
} );

test( 'the latest started round is found within bounds', function () {
	$r1 = S::round( 'daily', 'Asia/Kolkata', '2026-12-07', 2 );
	assert_same( 2, S::latest_started( 'daily', 'Asia/Kolkata', '2026-12-07', $r1['start_ts'] + 5 ) );
	assert_same( 1, S::latest_started( 'daily', 'Asia/Kolkata', '2026-12-07', $r1['start_ts'] - 1 ) );
	assert_same( -1, S::latest_started( 'daily', 'Asia/Kolkata', '2026-12-07', S::round( 'daily', 'Asia/Kolkata', '2026-12-07', 0 )['start_ts'] - 1 ), 'nothing before activation' );
	assert_same( 0, S::latest_started( 'once', 'Asia/Kolkata', '2026-12-07', time() + 9e8, '2026-12-09' ) );
} );

describe( 'Challenges\ChallengeEligibility' );

function ch_round(): array {
	return S::round( 'monthly', 'Asia/Kolkata', '2026-12-01', 0, '', 7 );
}

function ch_order( array $over = array() ): array {
	$r = ch_round();
	return array_merge( array(
		'created_ts' => $r['start_ts'] + 3600, 'status' => 'confirmed', 'fulfilment' => 'completed', 'payment_state' => 'paid',
		'completed_ts' => $r['start_ts'] + 7200, 'settled_ts' => $r['start_ts'] + 7300,
		'total_minor' => 118000, 'paid_minor' => 118000, 'tax_minor' => 18000, 'refunded_minor' => 0,
	), $over );
}

function ch_eval( array $over = array(), array $rule = array() ): array {
	return E::evaluate( ch_order( $over ), array_merge( array( 'round' => ch_round(), 'min_spend_minor' => 0 ), $rule ) );
}

test( 'a real completed and fully paid order qualifies, staff-created or not, on the amount before tax', function () {
	$v = ch_eval();
	assert_same( 'qualified', $v['verdict'] );
	assert_same( 100000, $v['net_minor'] );
	assert_same( ch_order()['settled_ts'], $v['qualified_ts'], 'qualified when the last condition was met' );
	assert_same( 'qualified', ch_eval( array( 'source' => 'staff' ) )['verdict'] );
} );

test( 'orders that are not genuine paid completed services are excluded, each with its reason', function () {
	$cases = array(
		array( array( 'is_test' => 1 ), 'test_order' ), array( array( 'is_enquiry' => 1 ), 'enquiry' ),
		array( array( 'status' => 'cancelled' ), 'cancelled' ), array( array( 'status' => 'no_show' ), 'no_show' ),
		array( array( 'status' => 'failed' ), 'failed' ), array( array( 'fulfilment' => 'not_started' ), 'not_completed' ),
		array( array( 'payment_state' => 'unpaid', 'paid_minor' => 1 ), 'unpaid' ), array( array( 'payment_state' => 'part_paid', 'paid_minor' => 1 ), 'part_paid' ),
		array( array( 'paid_minor' => 0, 'payment_state' => 'paid' ), 'zero_pay' ), array( array( 'is_plan' => 1 ), 'plan' ),
		array( array( 'is_renewal' => 1 ), 'renewal' ), array( array( 'is_standalone' => 1 ), 'standalone_order' ),
		array( array( 'refunded_minor' => 118000 ), 'fully_refunded' ), array( array( 'paid_minor' => 100000 ), 'unpaid' ),
	);
	foreach ( $cases as $c ) {
		$v = ch_eval( $c[0] );
		assert_same( 'excluded', $v['verdict'], $c[1] );
		assert_same( $c[1], $v['reason'] );
	}
} );

test( 'creation, completion and payment boundaries are exact and strict', function () {
	$r = ch_round();
	assert_same( 'qualified', ch_eval( array( 'created_ts' => $r['start_ts'] ) )['verdict'], 'start inclusive' );
	assert_same( 'outside_period', ch_eval( array( 'created_ts' => $r['start_ts'] - 1 ) )['reason'] );
	assert_same( 'outside_period', ch_eval( array( 'created_ts' => $r['end_ts'] ) )['reason'], 'end exclusive' );
	assert_same( 'qualified', ch_eval( array( 'settled_ts' => $r['cutoff_ts'] - 1 ) )['verdict'], 'paid inside grace' );
	assert_same( 'settled_after_cutoff', ch_eval( array( 'settled_ts' => $r['cutoff_ts'] ) )['reason'], 'cutoff itself is too late' );
	assert_same( 'completed_after_cutoff', ch_eval( array( 'completed_ts' => $r['cutoff_ts'] ) )['reason'] );
	assert_same( 'qualified', ch_eval( array( 'created_ts' => $r['end_ts'] - 1, 'completed_ts' => $r['end_ts'] + 10, 'settled_ts' => $r['end_ts'] + 20 ) )['verdict'], 'ordered in the period, finished in grace' );
} );

test( 'a missing settlement or completion time is review, never guessed from today status', function () {
	assert_same( 'review', ch_eval( array( 'settled_ts' => null ) )['verdict'] );
	assert_same( 'timestamp_unknown', ch_eval( array( 'settled_ts' => null ) )['reason'] );
	assert_same( 'review', ch_eval( array( 'completed_ts' => 0 ) )['verdict'] );
} );

test( 'net value uses minor units after tax and refunds, and the minimum is enforced', function () {
	assert_same( 80000, ch_eval( array( 'refunded_minor' => 20000 ) )['net_minor'], 'partial refund lowers the value' );
	assert_same( 'below_minimum', ch_eval( array( 'refunded_minor' => 20000 ), array( 'min_spend_minor' => 90000 ) )['reason'] );
	assert_same( 'qualified', ch_eval( array(), array( 'min_spend_minor' => 100000 ) )['verdict'], 'minimum is inclusive' );
	assert_same( 'no_eligible_value', ch_eval( array( 'paid_minor' => 118000, 'tax_minor' => 118000 ) )['reason'] );
} );

test( 'with a service filter the eligible lines decide, and an unallocatable refund is review', function () {
	$f = array( 'filtered' => true );
	assert_same( 50000, ch_eval( array( 'lines_minor' => 50000 ), $f )['net_minor'] );
	assert_same( 'review', ch_eval( array(), $f )['verdict'], 'lines not known' );
	assert_same( 'allocation_unknown', ch_eval( array( 'lines_minor' => 50000, 'refunded_minor' => 5000 ), $f )['reason'] );
	assert_same( 40000, ch_eval( array( 'lines_minor' => 50000, 'refunded_minor' => 10000, 'refund_on_eligible_minor' => 10000 ), $f )['net_minor'] );
} );

test( 'an entry counts each order once and carries the review flag and first time', function () {
	$o = array(
		array( 'order_id' => 'a', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 300 ),
		array( 'order_id' => 'a', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 300 ),
		array( 'order_id' => 'b', 'verdict' => 'qualified', 'net_minor' => 500, 'qualified_ts' => 100 ),
		array( 'order_id' => 'c', 'verdict' => 'review', 'net_minor' => 0, 'qualified_ts' => 0 ),
		array( 'order_id' => 'd', 'verdict' => 'excluded', 'net_minor' => 0, 'qualified_ts' => 0 ),
	);
	assert_same( array( 'count' => 2, 'spend_minor' => 1500, 'first_ts' => 100, 'review' => true ), E::entry( $o ) );
} );

test( 'the time a customer first met the thresholds does not depend on the order they are listed in', function () {
	$q = array(
		array( 'order_id' => 'c', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 300 ),
		array( 'order_id' => 'a', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 100 ),
		array( 'order_id' => 'b', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 200 ),
		array( 'order_id' => 'b', 'verdict' => 'qualified', 'net_minor' => 1000, 'qualified_ts' => 200 ),
	);
	assert_same( 200, E::reached_ts( $q, 2, 0 ) );
	assert_same( 300, E::reached_ts( $q, 0, 2500 ) );
	assert_same( 300, E::reached_ts( $q, 2, 2500 ) );
	assert_same( 0, E::reached_ts( $q, 4, 0 ), 'a duplicate order is not a fourth order' );
	assert_same( 200, E::reached_ts( array_reverse( $q ), 2, 0 ) );
} );

describe( 'Challenges\ChallengeSelection' );

function ch_entries( array $rows ): array {
	$out = array();
	foreach ( $rows as $id => $r ) {
		$out[] = array( 'entry_id' => (string) $id, 'customer' => $r[3] ?? 'cust-' . $id, 'count' => $r[0], 'spend_minor' => $r[1], 'first_ts' => $r[2] );
	}
	return $out;
}

function ch_spec( array $over = array() ): array {
	return array_merge( array( 'mode' => 'first_n', 'tiers' => array( array( 'qty' => 1, 'face_minor' => 10000, 'points' => 0 ) ) ), $over );
}

function ch_ids( array $res ): array {
	return array_map( static function ( $a ) { return $a['entry_id']; }, $res['allocations'] );
}

test( 'unknown modes are rejected', function () {
	assert_same( array( 'unknown_mode' ), Sel::validate( ch_spec( array( 'mode' => 'lottery' ) ) ) );
} );

test( 'a random draw is repeatable: same entries and seed give the same winners', function () {
	$e = ch_entries( array( 'a' => array( 1, 1, 1 ), 'b' => array( 1, 1, 2 ), 'c' => array( 1, 1, 3 ), 'd' => array( 1, 1, 4 ), 'e' => array( 1, 1, 5 ) ) );
	$s = ch_spec( array( 'mode' => 'random', 'seed' => 'seed-1', 'tiers' => array( array( 'qty' => 2, 'face_minor' => 0, 'points' => 10, 'service' => false ) ) ) );
	$one = Sel::select( $e, $s );
	$two = Sel::select( array_reverse( $e ), $s );
	assert_same( '', $one['error'] );
	assert_same( 2, count( $one['allocations'] ) );
	assert_same( array_column( $one['allocations'], 'entry_id' ), array_column( $two['allocations'], 'entry_id' ) );
} );

test( 'a random draw needs a recorded seed and a different seed can change the winners', function () {
	$e = ch_entries( array( 'a' => array( 1, 1, 1 ), 'b' => array( 1, 1, 2 ), 'c' => array( 1, 1, 3 ), 'd' => array( 1, 1, 4 ), 'e' => array( 1, 1, 5 ), 'f' => array( 1, 1, 6 ) ) );
	$base = array( 'mode' => 'random', 'tiers' => array( array( 'qty' => 1, 'face_minor' => 0, 'points' => 10, 'service' => false ) ) );
	assert_same( 'seed_required', Sel::select( $e, ch_spec( $base ) )['error'] );
	$seen = array();
	foreach ( range( 1, 20 ) as $n ) {
		$seen[ Sel::select( $e, ch_spec( array_merge( $base, array( 'seed' => 's' . $n ) ) ) )['allocations'][0]['entry_id'] ] = true;
	}
	assert_true( count( $seen ) > 1 );
} );

test( 'a random draw gives each customer at most one prize and leaves extra slots unallocated', function () {
	$e = ch_entries( array( 'a' => array( 1, 1, 1 ), 'b' => array( 1, 1, 2 ) ) );
	$r = Sel::select( $e, ch_spec( array( 'mode' => 'random', 'seed' => 'x', 'tiers' => array( array( 'qty' => 5, 'face_minor' => 0, 'points' => 10, 'service' => false ) ) ) ) );
	assert_same( 2, count( $r['allocations'] ) );
	assert_same( 3, $r['unallocated'][1] );
} );


test( 'settings that could promise too much or nothing cannot be activated', function () {
	assert_same( array( 'cap_or_budget_required' ), Sel::validate( ch_spec( array( 'mode' => 'everyone' ) ) ) );
	assert_same( array(), Sel::validate( ch_spec( array( 'mode' => 'everyone', 'max_winners' => 50 ) ) ) );
	assert_same( array(), Sel::validate( ch_spec( array( 'mode' => 'everyone', 'budget_minor' => 500000 ) ) ) );
	assert_true( in_array( 'threshold_required', Sel::validate( ch_spec( array( 'mode' => 'achievement', 'max_winners' => 5 ) ) ), true ) );
	assert_true( in_array( 'rank_by', Sel::validate( ch_spec( array( 'mode' => 'ranked' ) ) ), true ) );
	assert_true( in_array( 'no_prize', Sel::validate( array( 'mode' => 'first_n', 'tiers' => array() ) ), true ) );
	assert_true( in_array( 'tier_quantity', Sel::validate( ch_spec( array( 'tiers' => array( array( 'qty' => 0, 'face_minor' => 100 ) ) ) ) ), true ) );
	assert_true( in_array( 'prize_value_invalid', Sel::validate( ch_spec( array( 'tiers' => array( array( 'qty' => 1, 'face_minor' => 0, 'points' => 0 ) ) ) ) ), true ), 'no zero prize' );
	assert_true( in_array( 'one_prize_only', Sel::validate( ch_spec( array( 'mode' => 'everyone', 'max_winners' => 5, 'tiers' => array( array( 'qty' => 1, 'face_minor' => 1 ), array( 'qty' => 1, 'face_minor' => 2 ) ) ) ) ), true ) );
} );

test( 'everyone with a cap rewards the earliest, says it is capped, and never cuts silently over budget', function () {
	$e = ch_entries( array( 'a' => array( 1, 100, 30 ), 'b' => array( 1, 100, 10 ), 'c' => array( 1, 100, 20 ) ) );
	$r = Sel::select( $e, ch_spec( array( 'mode' => 'everyone', 'max_winners' => 2 ) ) );
	assert_same( array( 'b', 'c' ), ch_ids( $r ) );
	assert_true( $r['capped'] );
	assert_same( array( 'a' ), $r['not_selected'] );
	$all = Sel::select( $e, ch_spec( array( 'mode' => 'everyone', 'budget_minor' => 30000 ) ) );
	assert_same( 3, count( $all['allocations'] ), 'exactly on budget' );
	assert_false( $all['capped'] );
	$over = Sel::select( $e, ch_spec( array( 'mode' => 'everyone', 'budget_minor' => 29999 ) ) );
	assert_same( 'over_budget', $over['error'] );
	assert_same( array(), $over['allocations'], 'nothing is half-allocated' );
} );

test( 'achievement: reaching the threshold exactly qualifies, and both thresholds apply together', function () {
	$e = ch_entries( array( 'a' => array( 5, 50000, 10 ), 'b' => array( 4, 90000, 20 ), 'c' => array( 6, 49999, 30 ) ) );
	$s = ch_spec( array( 'mode' => 'achievement', 'threshold_count' => 5, 'max_winners' => 10 ) );
	assert_same( array( 'a', 'c' ), ch_ids( Sel::select( $e, $s ) ) );
	$both = ch_spec( array( 'mode' => 'achievement', 'threshold_count' => 5, 'threshold_spend_minor' => 50000, 'max_winners' => 10 ) );
	assert_same( array( 'a' ), ch_ids( Sel::select( $e, $both ) ) );
} );

test( 'first N goes by the time the condition was met, then the opaque id, whatever order the input arrives in', function () {
	$rows = array( 'e' => array( 1, 1, 50 ), 'a' => array( 1, 1, 50 ), 'b' => array( 1, 1, 10 ), 'd' => array( 1, 1, 70 ), 'c' => array( 1, 1, 10 ) );
	$s    = ch_spec( array( 'tiers' => array( array( 'qty' => 2, 'face_minor' => 100 ), array( 'qty' => 1, 'face_minor' => 50 ) ) ) );
	$r    = Sel::select( ch_entries( $rows ), $s );
	assert_same( array( 'b', 'c', 'a' ), ch_ids( $r ), 'tie on 10 -> b then c; tie on 50 -> a before e' );
	assert_same( array( 1, 1, 2 ), array_column( $r['allocations'], 'tier' ) );
	$shuffled = ch_entries( array_reverse( $rows, true ) );
	assert_same( ch_ids( $r ), ch_ids( Sel::select( array_reverse( $shuffled ), $s ) ) );
} );

test( 'ranked uses the published measure, then earliest time, then id', function () {
	$rows = array( 'a' => array( 5, 100, 30 ), 'b' => array( 5, 900, 20 ), 'c' => array( 7, 50, 40 ), 'd' => array( 5, 900, 20 ) );
	$by_c = Sel::select( ch_entries( $rows ), ch_spec( array( 'mode' => 'ranked', 'rank_by' => 'count', 'tiers' => array( array( 'qty' => 3, 'face_minor' => 100 ) ) ) ) );
	assert_same( array( 'c', 'b', 'd' ), ch_ids( $by_c ), 'most orders; then earliest (b and d tie, b has the smaller id)' );
	$by_s = Sel::select( ch_entries( $rows ), ch_spec( array( 'mode' => 'ranked', 'rank_by' => 'spend', 'tiers' => array( array( 'qty' => 2, 'face_minor' => 100 ) ) ) ) );
	assert_same( array( 'b', 'd' ), ch_ids( $by_s ) );
	assert_same( array( 1, 2 ), array_column( $by_s['allocations'], 'rank' ) );
} );

test( 'fewer entrants than prizes leaves slots unallocated, with no replacement, and zero entrants is a clean empty round', function () {
	$s = ch_spec( array( 'tiers' => array( array( 'qty' => 2, 'face_minor' => 100 ), array( 'qty' => 3, 'face_minor' => 50 ) ) ) );
	$r = Sel::select( ch_entries( array( 'a' => array( 1, 1, 1 ), 'b' => array( 1, 1, 2 ), 'c' => array( 1, 1, 3 ) ) ), $s );
	assert_same( 3, count( $r['allocations'] ) );
	assert_same( array( 2 => 2 ), $r['unallocated'] );
	$z = Sel::select( array(), $s );
	assert_same( '', $z['error'] );
	assert_same( array(), $z['allocations'] );
	assert_same( array( 1 => 2, 2 => 3 ), $z['unallocated'] );
} );

test( 'a customer never wins twice in one round', function () {
	$e = ch_entries( array( 'a' => array( 1, 1, 10, 'same' ), 'b' => array( 1, 1, 20, 'same' ), 'c' => array( 1, 1, 30, 'other' ) ) );
	$r = Sel::select( $e, ch_spec( array( 'tiers' => array( array( 'qty' => 3, 'face_minor' => 100 ) ) ) ) );
	assert_same( array( 'a', 'c' ), ch_ids( $r ) );
	assert_same( array( 'b' ), $r['not_selected'] );
} );

test( 'the most a challenge can give out is known up front, with currency and points kept apart', function () {
	$lim = Sel::max_exposure( ch_spec( array( 'tiers' => array( array( 'qty' => 2, 'face_minor' => 10000, 'points' => 0 ), array( 'qty' => 5, 'face_minor' => 0, 'points' => 200 ) ) ) ) );
	assert_same( array( 'winners' => 7, 'minor' => 20000, 'points' => 1000 ), $lim );
	assert_same( array( 'winners' => 20, 'minor' => 200000, 'points' => 0 ), Sel::max_exposure( ch_spec( array( 'mode' => 'everyone', 'max_winners' => 20 ) ) ) );
	assert_same( array( 'winners' => null, 'minor' => null, 'points' => null ), Sel::max_exposure( ch_spec( array( 'mode' => 'everyone', 'budget_minor' => 5 ) ) ) );
} );

describe( 'Challenges\NameMask' );

test( 'a name is masked to its first two letters and last letter, with the surname initial', function () {
	assert_same( 'Pr**a S**', NameMask::mask( 'Priya Sharma' ) );
	assert_same( 'Am**t', NameMask::mask( 'Amit' ) );
	assert_same( 'pr**a s**', NameMask::mask( 'priya  sharma' ), 'case is kept as typed' );
	assert_same( 'Pr**a S**', NameMask::mask( 'Priya Kumar Sharma' ), 'the last word is the surname' );
	assert_same( 'Ma**n L**', NameMask::mask( 'Mary-Ann Lee' ) );
} );

test( 'a short name shows only its first letter so it cannot be read whole', function () {
	assert_same( 'R** S**', NameMask::mask( 'Raj Singh' ) );
	assert_same( 'L**', NameMask::mask( 'Li' ) );
	assert_same( 'Z** M**', NameMask::mask( 'Zoë Müller' ), 'multibyte letters are counted as letters' );
} );

test( 'an empty or symbol-only name never leaks and never breaks', function () {
	assert_same( 'A customer', NameMask::mask( '' ) );
	assert_same( 'A customer', NameMask::mask( '   ' ) );
	assert_same( 'A customer', NameMask::mask( '123 !!!' ) );
	assert_same( 'sc**t', NameMask::mask( '<script>' ), 'markup is stripped, not echoed' );
	assert_false( false !== strpos( NameMask::mask( '<b>Priya</b> Sharma' ), '<' ), 'no markup survives' );
} );

test( 'two people with the same mask are told apart by a short reference', function () {
	$d = NameMask::display( array(
		'1' => array( 'name' => 'Priya Sharma', 'ref' => 'ab12cd34' ),
		'2' => array( 'name' => 'Pooja Shah', 'ref' => 'ef56gh78' ),
		'3' => array( 'name' => 'Amit Rao', 'ref' => 'zz99' ),
	) );
	assert_same( 'Pr**a S**', $d['1'], 'a mask nobody else shares needs no reference' );
	assert_same( 'Po**a S**', $d['2'] );
	assert_same( 'Am**t R**', $d['3'] );
	$same = NameMask::display( array( '1' => array( 'name' => 'Priya Sharma', 'ref' => 'ab12cd' ), '2' => array( 'name' => 'Priya Shah', 'ref' => 'ef56gh' ) ) );
	assert_same( 'Pr**a S** #ab12', $same['1'] );
	assert_same( 'Pr**a S** #ef56', $same['2'] );
} );

describe( 'Challenges\RoundState' );

test( 'a round moves forward only, and a finalized round can never be cancelled or reselected', function () {
	assert_true( RoundState::can( 'scheduled', 'open' ) );
	assert_true( RoundState::can( 'open', 'grace' ) );
	assert_true( RoundState::can( 'open', 'finalizing' ), 'zero grace' );
	assert_true( RoundState::can( 'grace', 'finalizing' ) );
	assert_true( RoundState::can( 'finalizing', 'finalized' ) );
	assert_true( RoundState::can( 'finalized', 'closed' ) );
	assert_true( RoundState::can( 'needs_review', 'finalizing' ), 'a reviewed round resumes the same selection' );
	assert_false( RoundState::can( 'finalized', 'finalizing' ), 'no reroll' );
	assert_false( RoundState::can( 'finalized', 'cancelled' ) );
	assert_false( RoundState::can( 'closed', 'open' ) );
	assert_false( RoundState::can( 'cancelled', 'open' ) );
	assert_false( RoundState::can( 'scheduled', 'finalized' ) );
	assert_false( RoundState::can( 'nonsense', 'open' ) );
	assert_true( RoundState::cancellable( 'open' ) );
	assert_false( RoundState::cancellable( 'finalizing' ) );
	assert_false( RoundState::cancellable( 'finalized' ) );
	assert_true( RoundState::accepting_changes( 'grace' ) );
	assert_false( RoundState::accepting_changes( 'finalized' ) );
} );
