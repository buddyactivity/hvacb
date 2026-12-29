<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Plain-language numbers and insights for the Dashboard, worked out from counts. Pure: no database, no WordPress calls. */
final class DashboardInsights {
	/** Money in minor units, written the way the owner reads it (Indian grouping for rupees). */
	public static function money( int $minor, string $currency = 'INR' ): string {
		$symbols = array( 'INR' => "\u{20B9}", 'USD' => '$', 'GBP' => "\u{A3}", 'EUR' => "\u{20AC}" );
		$sym     = $symbols[ strtoupper( $currency ) ] ?? ( strtoupper( $currency ) . ' ' );
		$whole   = (int) round( $minor / 100 );
		$digits  = (string) abs( $whole );
		if ( 'INR' === strtoupper( $currency ) && strlen( $digits ) > 3 ) {
			$digits = preg_replace( '/\B(?=(\d{2})+(?!\d))/', ',', substr( $digits, 0, -3 ) ) . ',' . substr( $digits, -3 );
		} elseif ( strlen( $digits ) > 3 ) {
			$digits = preg_replace( '/\B(?=(\d{3})+(?!\d))/', ',', $digits );
		}
		return ( $whole < 0 ? '-' : '' ) . $sym . $digits;
	}

	/** Change against the last period: text, tone (up, down, flat, none). A first period has nothing to compare with. */
	public static function change( float $now, float $before ): array {
		if ( $before <= 0 ) {
			return array( 'text' => $now > 0 ? 'New' : '', 'tone' => $now > 0 ? 'up' : 'none' );
		}
		$pct = (int) round( ( $now - $before ) / $before * 100 );
		if ( 0 === $pct ) {
			return array( 'text' => 'No change', 'tone' => 'flat' );
		}
		return array( 'text' => ( $pct > 0 ? "\u{25B2} " : "\u{25BC} " ) . abs( $pct ) . '%', 'tone' => $pct > 0 ? 'up' : 'down' );
	}

	public static function greeting( int $hour ): string {
		return $hour < 12 ? 'Good morning' : ( $hour < 17 ? 'Good afternoon' : 'Good evening' );
	}

	/**
	 * Where bookings land against the Order Booster spend levels.
	 *
	 * @param int[] $values paid before tax per booking, minor units (only bookings above zero)
	 * @param int[] $tiers  spend levels, minor units
	 * @return array{rows:array<int,array{label:string,count:int,tone:string,w:int}>,near_count:int,near_avg:int,first:int}
	 */
	public static function order_levels( array $values, array $tiers, string $currency = 'INR' ): array {
		$tiers = array_values( array_unique( array_filter( array_map( 'intval', $tiers ), static function ( $t ) { return $t > 0; } ) ) );
		sort( $tiers );
		$values = array_values( array_filter( array_map( 'intval', $values ), static function ( $v ) { return $v > 0; } ) );
		if ( ! $tiers || ! $values ) {
			return array( 'rows' => array(), 'near_count' => 0, 'near_avg' => 0, 'first' => $tiers ? $tiers[0] : 0 );
		}
		$first = $tiers[0];
		$near  = (int) floor( $first * 0.8 );
		$names = array( 'first', 'second', 'third', 'fourth', 'fifth' );
		$edges = array_merge( array( 0, $near ), $tiers );
		$rows  = array();
		$m     = static function ( $v ) use ( $currency ) { return self::money( (int) $v, $currency ); };
		for ( $i = 0, $n = count( $edges ); $i < $n; $i++ ) {
			$lo    = $edges[ $i ];
			$hi    = $edges[ $i + 1 ] ?? PHP_INT_MAX;
			$count = 0;
			foreach ( $values as $v ) {
				if ( $v >= $lo && $v < $hi ) { $count++; }
			}
			if ( 0 === $i ) {
				$label = 'Under ' . $m( $near ); $tone = 'low';
			} elseif ( 1 === $i ) {
				$label = $m( $near ) . ' to ' . $m( $first - 1 ) . ' (just under your first reward)'; $tone = 'near';
			} else {
				$k     = $i - 2;
				$level = $names[ $k ] ?? ( 'level ' . ( $k + 1 ) );
				$label = ( PHP_INT_MAX === $hi ? $m( $lo ) . ' and above' : $m( $lo ) . ' to ' . $m( $hi - 1 ) ) . ' (' . $level . ' reward)'; $tone = 'reward';
			}
			$rows[] = array( 'label' => $label, 'count' => $count, 'tone' => $tone, 'w' => 0 );
		}
		$max = max( 1, max( array_column( $rows, 'count' ) ) );
		foreach ( $rows as $k => $r ) { $rows[ $k ]['w'] = (int) round( $r['count'] / $max * 100 ); }
		$nearVals = array_filter( $values, static function ( $v ) use ( $near, $first ) { return $v >= $near && $v < $first; } );
		return array( 'rows' => $rows, 'near_count' => count( $nearVals ), 'near_avg' => $nearVals ? (int) round( array_sum( $nearVals ) / count( $nearVals ) ) : 0, 'first' => $first );
	}

	/**
	 * Facts the owner should not have to add up. Only what the data can honestly say; each needs enough bookings behind it.
	 *
	 * @param array $d services (name,count,revenue_minor), pairs (a,b,n), single_avg, single_n, multi_avg, multi_n, weekdays (1=Sun..7=Sat => count), total
	 * @return array<int,array{title:string,note:string}>
	 */
	public static function insights( array $d, string $currency = 'INR' ): array {
		$out      = array();
		$services = array_values( (array) ( $d['services'] ?? array() ) );
		if ( count( $services ) >= 2 ) {
			usort( $services, static function ( $a, $b ) { return $b['count'] <=> $a['count']; } );
			$most = $services[0];
			$best = null;
			foreach ( $services as $s ) {
				if ( $s['count'] >= 3 && ( null === $best || $s['revenue_minor'] / $s['count'] > $best['revenue_minor'] / $best['count'] ) ) { $best = $s; }
			}
			if ( $best && $best['name'] !== $most['name'] ) {
				$out[] = array( 'title' => $best['name'] . ' earns the most per booking', 'note' => self::money( (int) round( $best['revenue_minor'] / $best['count'] ), $currency ) . ' each, but only ' . $best['count'] . ' bookings. Worth promoting.' );
				$out[] = array( 'title' => $most['name'] . ' is booked most', 'note' => $most['count'] . ' bookings.' );
			} else {
				$out[] = array( 'title' => $most['name'] . ' is your best seller', 'note' => 'Booked most, and earns the most per booking.' );
			}
		}
		$pair = $d['pairs'][0] ?? null;
		if ( $pair && (int) $pair['n'] >= 2 ) {
			$out[] = array( 'title' => $pair['a'] . ' and ' . $pair['b'] . ' go together', 'note' => $pair['n'] . ' bookings included both. A good pair to offer as a bundle.' );
		}
		if ( (int) ( $d['single_n'] ?? 0 ) >= 2 && (int) ( $d['multi_n'] ?? 0 ) >= 2 && (float) $d['single_avg'] > 0 && (float) $d['multi_avg'] >= 1.3 * (float) $d['single_avg'] ) {
			$out[] = array( 'title' => 'Bookings with more services are worth far more', 'note' => '2 or more services average ' . self::money( (int) round( $d['multi_avg'] ), $currency ) . ', about ' . rtrim( rtrim( number_format( $d['multi_avg'] / $d['single_avg'], 1 ), '0' ), '.' ) . ' times a single service (' . self::money( (int) round( $d['single_avg'] ), $currency ) . ').' );
		}
		$days = (array) ( $d['weekdays'] ?? array() );
		if ( (int) ( $d['total'] ?? 0 ) >= 8 && $days ) {
			$names  = array( 1 => 'Sunday', 2 => 'Monday', 3 => 'Tuesday', 4 => 'Wednesday', 5 => 'Thursday', 6 => 'Friday', 7 => 'Saturday' );
			$full   = array();
			foreach ( $names as $k => $nm ) { $full[ $k ] = (int) ( $days[ $k ] ?? 0 ); }
			$workday = array_intersect_key( $full, array_flip( array( 2, 3, 4, 5, 6 ) ) );
			arsort( $workday ); $busy = array_key_first( $workday ); $busyN = $workday[ $busy ];
			asort( $workday ); $quiet = array_key_first( $workday ); $quietN = $workday[ $quiet ];
			if ( $busyN > $quietN ) {
				$note = $busyN . ' appointments against ' . $quietN . '.';
				if ( 0 === $full[1] && 0 === $full[7] ) { $note .= ' Nothing is booked at weekends.'; }
				$out[] = array( 'title' => $names[ $busy ] . ' is your busiest day, ' . $names[ $quiet ] . ' your quietest', 'note' => $note );
			}
		}
		return array_slice( $out, 0, 5 );
	}
}
