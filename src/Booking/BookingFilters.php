<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the one definition of every All Bookings filter. The list, the tab counts, the filter chips, the
 * URLs, the CSV export and the totals line all read the same validated array, so a filter can never mean
 * one thing on screen and another in the export. Nothing here touches the database or WordPress; the
 * caller passes today's date, the week start and the site time zone.
 *
 * Request keys (all optional): view, s, staff, as, pay, dt, dp, dm, df, dto, st, src, mode, pr, q, ev,
 * svc, od, bal, per_page, orderby, order.
 */
final class BookingFilters {

	const PER_PAGE         = 20;
	const PER_PAGE_CHOICES = array( 10, 20, 50, 100 );

	/** What the date range applies to. */
	const DATE_TYPES = array( 'appt', 'created', 'done' );

	/** Date presets each type offers (a future-looking preset makes no sense for a completed date). */
	const PRESETS = array(
		'appt'    => array( 'today', 'tomorrow', 'yesterday', 'this_week', 'next7', 'last7', 'this_month', 'next_month', 'last_month', 'month', 'custom' ),
		'created' => array( 'today', 'yesterday', 'this_week', 'last_week', 'last7', 'last30', 'this_month', 'last_month', 'this_year', 'last_year', 'month', 'custom' ),
		'done'    => array( 'today', 'yesterday', 'this_week', 'last_week', 'last7', 'last30', 'this_month', 'last_month', 'month', 'custom' ),
	);

	/** More-filters choices: key => allowed values. */
	const CHOICES = array(
		'st'   => array( 'needs_approval', 'confirmed', 'in_progress', 'completed', 'cancelled', 'declined', 'no_show' ),
		'as'   => array( 'assigned', 'unassigned', 'suggested' ),
		'src'  => array( 'online', 'walk_in', 'phone', 'team' ),
		'mode' => array( 'scheduled', 'immediate' ),
		'pr'   => array( 'fixed', 'enquiry' ),
		'q'    => array( 'draft', 'sent', 'approved', 'expired', 'ordered' ),
		'ev'   => array( 'reported', 'accepted', 'declined' ),
		'pay'  => array( 'unpaid', 'partial', 'paid', 'part_refunded', 'refunded' ),
	);

	const SORTS = array( 'created', 'when', 'total', 'customer', 'balance' );

	/**
	 * Validate a raw request (already unslashed) into the filter array every other class uses.
	 *
	 * @param array  $raw        e.g. $_GET
	 * @param string $today      local date, Y-m-d
	 * @param int    $week_start 0 = Sunday ... 6 = Saturday (the site setting)
	 */
	public static function sanitize( array $raw, string $today, int $week_start = 1 ): array {
		$f = array(
			'view'        => BookingViews::normalize( self::key( $raw, 'view' ) ),
			'search'      => self::text( $raw, 's', 100 ),
			'staff_id'    => isset( $raw['staff'] ) ? max( 0, (int) $raw['staff'] ) : 0,
			'svc'         => isset( $raw['svc'] ) ? max( 0, (int) $raw['svc'] ) : 0,
			'overdue'     => ! empty( $raw['od'] ),
			'balance'     => ! empty( $raw['bal'] ),
			'per_page'    => in_array( isset( $raw['per_page'] ) ? (int) $raw['per_page'] : 0, self::PER_PAGE_CHOICES, true ) ? (int) $raw['per_page'] : self::PER_PAGE,
			'orderby'     => in_array( self::key( $raw, 'orderby' ), self::SORTS, true ) ? self::key( $raw, 'orderby' ) : 'created',
			'order'       => 'asc' === self::key( $raw, 'order' ) ? 'asc' : 'desc',
			'date_type'   => in_array( self::key( $raw, 'dt' ), self::DATE_TYPES, true ) ? self::key( $raw, 'dt' ) : 'appt',
			'date_preset' => '',
			'date_month'  => '',
			'date_from'   => '',
			'date_to'     => '',
		);
		foreach ( array( 'st', 'as', 'src', 'mode', 'pr', 'q', 'ev', 'pay' ) as $k ) {
			$v = self::key( $raw, $k );
			$f[ 'pay' === $k ? 'payment_state' : $k ] = in_array( $v, self::CHOICES[ $k ], true ) ? $v : '';
		}

		$preset = self::key( $raw, 'dp' );
		if ( in_array( $preset, self::PRESETS[ $f['date_type'] ], true ) ) {
			$range = self::range( $preset, $today, $week_start, self::month( $raw ), self::date( $raw, 'df' ), self::date( $raw, 'dto' ) );
			if ( $range ) {
				$f['date_preset'] = $preset;
				$f['date_month']  = 'month' === $preset ? self::month( $raw ) : '';
				list( $f['date_from'], $f['date_to'] ) = $range;
			}
		}
		return $f;
	}

	/**
	 * Request arguments that rebuild this filter set (defaults left out), for list, tab and export URLs.
	 *
	 * @return array<string,string|int>
	 */
	public static function to_query( array $f ): array {
		$q = array();
		if ( isset( $f['view'] ) && BookingViews::DEFAULT !== $f['view'] ) { $q['view'] = $f['view'];
		}
		if ( ! empty( $f['search'] ) ) { $q['s'] = $f['search'];
		}
		if ( ! empty( $f['staff_id'] ) ) { $q['staff'] = (int) $f['staff_id'];
		}
		if ( ! empty( $f['svc'] ) ) { $q['svc'] = (int) $f['svc'];
		}
		if ( ! empty( $f['overdue'] ) ) { $q['od'] = 1;
		}
		if ( ! empty( $f['balance'] ) ) { $q['bal'] = 1;
		}
		foreach ( array( 'st', 'as', 'src', 'mode', 'pr', 'q', 'ev' ) as $k ) {
			if ( ! empty( $f[ $k ] ) ) { $q[ $k ] = $f[ $k ];
			}
		}
		if ( ! empty( $f['payment_state'] ) ) { $q['pay'] = $f['payment_state'];
		}
		if ( ! empty( $f['date_preset'] ) ) {
			$q['dp'] = $f['date_preset'];
			if ( 'appt' !== $f['date_type'] ) { $q['dt'] = $f['date_type'];
			}
			if ( 'month' === $f['date_preset'] ) { $q['dm'] = $f['date_month'];
			}
			if ( 'custom' === $f['date_preset'] ) { $q['df'] = $f['date_from']; $q['dto'] = $f['date_to'];
			}
		}
		if ( isset( $f['per_page'] ) && self::PER_PAGE !== (int) $f['per_page'] ) { $q['per_page'] = (int) $f['per_page'];
		}
		if ( isset( $f['orderby'], $f['order'] ) && ( 'created' !== $f['orderby'] || 'desc' !== $f['order'] ) ) {
			$q['orderby'] = $f['orderby'];
			$q['order']   = $f['order'];
		}
		return $q;
	}

	/** How many filters beyond view, search, team, payment and date are on (the More filters badge). */
	public static function more_count( array $f ): int {
		$n = 0;
		foreach ( array( 'st', 'as', 'src', 'mode', 'pr', 'q', 'ev' ) as $k ) {
			if ( ! empty( $f[ $k ] ) ) { $n++;
			}
		}
		return $n + ( ! empty( $f['svc'] ) ? 1 : 0 ) + ( ! empty( $f['overdue'] ) ? 1 : 0 ) + ( ! empty( $f['balance'] ) ? 1 : 0 );
	}

	/**
	 * First and last local day (inclusive) of a preset, or null when the preset needs input that is missing
	 * or invalid. The end day is always included.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function range( string $preset, string $today, int $week_start, string $month = '', string $from = '', string $to = '' ): ?array {
		$t = \DateTimeImmutable::createFromFormat( '!Y-m-d', $today );
		if ( ! $t ) { return null;
		}
		$day  = static function ( \DateTimeImmutable $d ): string { return $d->format( 'Y-m-d' );
		};
		$week = static function ( \DateTimeImmutable $d ) use ( $week_start ): \DateTimeImmutable {
			$back = ( (int) $d->format( 'w' ) - $week_start + 7 ) % 7;
			return $d->modify( "-$back days" );
		};
		switch ( $preset ) {
			case 'today':      return array( $day( $t ), $day( $t ) );
			case 'tomorrow':   $d = $t->modify( '+1 day' ); return array( $day( $d ), $day( $d ) );
			case 'yesterday':  $d = $t->modify( '-1 day' ); return array( $day( $d ), $day( $d ) );
			case 'this_week':  $s = $week( $t ); return array( $day( $s ), $day( $s->modify( '+6 days' ) ) );
			case 'last_week':  $s = $week( $t )->modify( '-7 days' ); return array( $day( $s ), $day( $s->modify( '+6 days' ) ) );
			case 'next7':      return array( $day( $t ), $day( $t->modify( '+6 days' ) ) );
			case 'last7':      return array( $day( $t->modify( '-6 days' ) ), $day( $t ) );
			case 'last30':     return array( $day( $t->modify( '-29 days' ) ), $day( $t ) );
			case 'this_month': $s = $t->modify( 'first day of this month' ); return array( $day( $s ), $day( $s->modify( 'last day of this month' ) ) );
			case 'last_month': $s = $t->modify( 'first day of last month' ); return array( $day( $s ), $day( $s->modify( 'last day of this month' ) ) );
			case 'next_month': $s = $t->modify( 'first day of next month' ); return array( $day( $s ), $day( $s->modify( 'last day of this month' ) ) );
			case 'this_year':  return array( $t->format( 'Y' ) . '-01-01', $t->format( 'Y' ) . '-12-31' );
			case 'last_year':  $y = (string) ( (int) $t->format( 'Y' ) - 1 ); return array( $y . '-01-01', $y . '-12-31' );
			case 'month':
				$m = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01' );
				return $m && $m->format( 'Y-m' ) === $month ? array( $day( $m ), $day( $m->modify( 'last day of this month' ) ) ) : null;
			case 'custom':
				if ( '' === $from || '' === $to ) { return null;
				}
				return $from <= $to ? array( $from, $to ) : array( $to, $from );
		}
		return null;
	}

	/**
	 * The UTC moments a local day range covers, for columns stored in UTC (created, completed). The end is the
	 * last second of the end day, so the end date is included.
	 *
	 * @return array{0:string,1:string} 'Y-m-d H:i:s' in UTC
	 */
	public static function utc_bounds( string $from, string $to, \DateTimeZone $tz ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = new \DateTimeImmutable( $from . ' 00:00:00', $tz );
		$end   = new \DateTimeImmutable( $to . ' 23:59:59', $tz );
		return array( $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	/** Digits only, so "+91 98201-44012" and "9820144012" compare equal when searching phones. */
	public static function digits( string $s ): string {
		return (string) preg_replace( '/\D+/', '', $s );
	}

	private static function key( array $raw, string $k ): string {
		return isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $raw[ $k ] ) ) : '';
	}

	private static function text( array $raw, string $k, int $max ): string {
		if ( ! isset( $raw[ $k ] ) || ! is_scalar( $raw[ $k ] ) ) { return '';
		}
		$v = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $raw[ $k ] ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	private static function date( array $raw, string $k ): string {
		$v = isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? (string) $raw[ $k ] : '';
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $v );
		return $d && $d->format( 'Y-m-d' ) === $v ? $v : '';
	}

	private static function month( array $raw ): string {
		$v = isset( $raw['dm'] ) && is_scalar( $raw['dm'] ) ? (string) $raw['dm'] : '';
		return preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $v ) ? $v : '';
	}
}
