<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: scheduled visits and reminders ("Reminders" redemption mode). A plan can say some of its units
 * fall due on a schedule; the customer is reminded, the team sees what is due. A visit slot is only a
 * schedule entry: it never changes the balance, which stays the sum of the ledger.
 */
final class VisitRules {
	const MODES = array( 'on_demand', 'reminders', 'suggest' );
	const TYPES = array( 'every', 'offsets', 'spread' );

	public static function defaults() {
		return array(
			'mode' => 'on_demand', 'type' => 'every', 'every_months' => 3, 'offsets' => array( 3, 6, 9 ), 'count' => 0,
			'lead_days' => 14, 'repeat_days' => 7, 'repeat_max' => 2, 'window_days' => 30, 'followup_days' => 7,
			'suggest_count' => 3, 'hold_hours' => 72,
		);
	}

	/** Visits fall due on a schedule: reminders, or suggested times the customer confirms. */
	public static function is_scheduled( $v ): bool {
		return is_array( $v ) && in_array( $v['mode'] ?? '', array( 'reminders', 'suggest' ), true );
	}

	public static function is_suggest( $v ): bool {
		return is_array( $v ) && 'suggest' === ( $v['mode'] ?? '' );
	}

	private static function clamp( $v, $min, $max ) {
		return max( $min, min( $max, (int) $v ) );
	}

	/** Clean the reminder settings of a plan form. Unknown values fall back to the defaults. */
	public static function sanitize( $in ) {
		$d  = self::defaults();
		$in = is_array( $in ) ? $in : array();
		$offsets = $in['offsets'] ?? $d['offsets'];
		if ( is_string( $offsets ) ) {
			$offsets = preg_split( '/[^0-9]+/', $offsets, -1, PREG_SPLIT_NO_EMPTY );
		}
		$clean = array();
		foreach ( (array) $offsets as $o ) {
			$o = (int) $o;
			if ( $o >= 1 && $o <= 120 ) {
				$clean[ $o ] = $o;
			}
		}
		sort( $clean );
		return array(
			'mode'          => in_array( $in['mode'] ?? '', self::MODES, true ) ? $in['mode'] : $d['mode'],
			'type'          => in_array( $in['type'] ?? '', self::TYPES, true ) ? $in['type'] : $d['type'],
			'every_months'  => self::clamp( $in['every_months'] ?? $d['every_months'], 1, 60 ),
			'offsets'       => $clean ? array_slice( $clean, 0, 24 ) : $d['offsets'],
			'count'         => self::clamp( $in['count'] ?? 0, 0, 999 ),
			'lead_days'     => self::clamp( $in['lead_days'] ?? $d['lead_days'], 0, 90 ),
			'repeat_days'   => self::clamp( $in['repeat_days'] ?? $d['repeat_days'], 1, 60 ),
			'repeat_max'    => self::clamp( $in['repeat_max'] ?? $d['repeat_max'], 0, 10 ),
			'window_days'   => self::clamp( $in['window_days'] ?? $d['window_days'], 1, 180 ),
			'followup_days' => self::clamp( $in['followup_days'] ?? $d['followup_days'], 0, 90 ),
			'suggest_count' => self::clamp( $in['suggest_count'] ?? $d['suggest_count'], 1, 5 ),
			'hold_hours'    => self::clamp( $in['hold_hours'] ?? $d['hold_hours'], 1, 168 ),
		);
	}

	private static function add_days( $ymd, $days ) {
		return ( new \DateTimeImmutable( $ymd ) )->modify( ( $days < 0 ? '' : '+' ) . (int) $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The visit slots for a grant: [{seq, due_on, window_ends_on}]. Dates past the plan's end are left out.
	 *
	 * @param string|null $expires last day of validity, or null
	 */
	public static function schedule( array $v, $start, $expires, $quantity ) {
		if ( ! self::is_scheduled( $v ) || (int) $quantity < 1 ) {
			return array();
		}
		$n    = (int) $v['count'] > 0 ? min( (int) $v['count'], (int) $quantity ) : (int) $quantity;
		$dues = array();
		$type = $v['type'];
		if ( 'spread' === $type && $expires ) {
			$total = (int) ( new \DateTimeImmutable( $start ) )->diff( new \DateTimeImmutable( $expires ) )->format( '%a' );
			for ( $i = 1; $i <= $n; $i++ ) {
				$dues[] = self::add_days( $start, (int) round( $i * $total / ( $n + 1 ) ) );
			}
		} elseif ( 'offsets' === $type ) {
			foreach ( array_slice( $v['offsets'], 0, $n ) as $m ) {
				$dues[] = PlanRules::expiry( $start, 'months', $m );
			}
		} else {
			$step = 'spread' === $type ? 3 : max( 1, (int) $v['every_months'] );
			for ( $i = 1; $i <= $n; $i++ ) {
				$dues[] = PlanRules::expiry( $start, 'months', $i * $step );
			}
		}
		$out = array();
		foreach ( $dues as $i => $due ) {
			if ( ! $due || ( $expires && $due > $expires ) ) {
				continue;
			}
			$end = self::add_days( $due, (int) $v['window_days'] );
			if ( $expires && $end > $expires ) {
				$end = $expires;
			}
			$out[] = array( 'seq' => $i + 1, 'due_on' => $due, 'window_ends_on' => $end );
		}
		return $out;
	}

	/** The status an open slot should have today. Booked, done and skipped are never changed here. */
	public static function status_for( array $slot, array $v, $today ) {
		if ( ! in_array( $slot['status'], array( 'upcoming', 'due', 'missed' ), true ) ) {
			return $slot['status'];
		}
		if ( $today > $slot['window_ends_on'] ) {
			return 'missed';
		}
		return $today >= self::add_days( $slot['due_on'], -(int) $v['lead_days'] ) ? 'due' : 'upcoming';
	}

	/** Which reminder (if any) to send now: 'due' first time, 'repeat' later, '' for none. */
	public static function reminder( array $slot, array $v, $today ) {
		if ( 'due' !== $slot['status'] ) {
			return '';
		}
		$sent = (int) $slot['reminders_sent'];
		if ( 0 === $sent ) {
			return 'due';
		}
		if ( $sent > (int) $v['repeat_max'] || empty( $slot['last_reminded_at'] ) ) {
			return '';
		}
		$last = substr( $slot['last_reminded_at'], 0, 10 );
		return $today >= self::add_days( $last, (int) $v['repeat_days'] ) ? 'repeat' : '';
	}

	/** Tell the team once, a set number of days after the visit fell due and is still unbooked. */
	public static function team_notice_due( array $slot, array $v, $today ) {
		return in_array( $slot['status'], array( 'due', 'missed' ), true ) && empty( $slot['staff_notified_at'] )
			&& $today >= self::add_days( $slot['due_on'], (int) $v['followup_days'] );
	}

	/** The overdue message goes out once, when the window has passed and nobody booked. */
	public static function overdue_notice_due( array $slot ) {
		return 'missed' === $slot['status'] && empty( $slot['overdue_notified_at'] );
	}
}
