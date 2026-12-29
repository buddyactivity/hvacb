<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the rewards wording and figures the storefront shows. Every sentence is built from the
 * saved loyalty rules, never from fixed text, so the banner can only say what the business really
 * offers. Money in the rules (point value, minimum balance, maximum discount) is in major units.
 *
 * $ctx: point(int $n): string   the word for points ("point" / "points")
 *       booking: string         lower-case word for a booking
 *       unit: string            word for one visit in a milestone ("Visit")
 *       money(float $major): string
 *       redeem_on: bool        balance redemption is usable
 *       example_spend: float   spend used in the worked example
 */
final class RewardsCopy {

	private static function pct( $v ) {
		return rtrim( rtrim( number_format( (float) $v, 2 ), '0' ), '.' );
	}

	private static function pt( array $ctx, $n ) {
		return call_user_func( $ctx['point'], (int) $n );
	}

	/** "1 point = ₹1", or '' when points cannot be spent as money. */
	public static function point_value( array $c, array $ctx ) {
		if ( empty( $ctx['redeem_on'] ) || (float) $c['redeem_point_value'] <= 0 ) {
			return '';
		}
		return sprintf( '1 %1$s = %2$s', self::pt( $ctx, 1 ), call_user_func( $ctx['money'], (float) $c['redeem_point_value'] ) );
	}

	/** Points a purchase of this size earns, or null when earning is a flat number per booking. */
	public static function earn_for( array $c, $major_amount ) {
		if ( 'percentage' !== $c['earning_mode'] || $c['earning_percentage'] <= 0 ) {
			return null;
		}
		$pts = (int) floor( (float) $major_amount * ( (float) $c['earning_percentage'] / 100 ) );
		return $pts > 0 ? $pts : null;
	}

	public static function earn_pct( array $c ) {
		return 'percentage' === $c['earning_mode'] && $c['earning_percentage'] > 0 ? (float) $c['earning_percentage'] : null;
	}

	/** Most money (major units) a points balance can take off the next order. The share-of-order limit applies to the order, not to the balance. */
	public static function redeem_off( array $c, array $ctx, $points ) {
		if ( empty( $ctx['redeem_on'] ) || (int) $c['redeem_percentage'] <= 0 ) {
			return 0;
		}
		$value = floor( (int) $points * (float) $c['redeem_point_value'] );
		if ( $value < (float) $c['redeem_min_balance'] ) {
			return 0;
		}
		if ( (float) $c['redeem_max_discount'] > 0 ) {
			$value = min( $value, (float) $c['redeem_max_discount'] );
		}
		return (int) max( 0, $value );
	}

	/** The redemption limits in plain words, built from the saved rules; '' when points cannot be spent. */
	public static function redeem_rule( array $c, array $ctx, $with_balance = true ) {
		$pct = (int) $c['redeem_percentage'];
		if ( empty( $ctx['redeem_on'] ) || $pct <= 0 ) {
			return '';
		}
		$max   = (float) $c['redeem_max_discount'];
		$min   = (float) $c['redeem_min_booking_amount'];
		$money = $ctx['money'];
		$word  = $ctx['booking'];
		if ( $max > 0 && $min > 0 ) {
			$text = sprintf( __( 'Points can pay up to %1$d%% of a %2$s, up to %3$s, when it is %4$s or more.', 'hvacb' ), $pct, $word, call_user_func( $money, $max ), call_user_func( $money, $min ) );
		} elseif ( $max > 0 ) {
			$text = sprintf( __( 'Points can pay up to %1$d%% of a %2$s, up to %3$s.', 'hvacb' ), $pct, $word, call_user_func( $money, $max ) );
		} elseif ( $min > 0 ) {
			$text = sprintf( __( 'Points can pay up to %1$d%% of a %2$s when it is %3$s or more.', 'hvacb' ), $pct, $word, call_user_func( $money, $min ) );
		} else {
			$text = sprintf( __( 'Points can pay up to %1$d%% of a %2$s.', 'hvacb' ), $pct, $word );
		}
		$value = (float) $c['redeem_point_value'];
		$need  = $value > 0 ? (int) ceil( round( (float) $c['redeem_min_balance'] / $value, 6 ) ) : 0;
		if ( $with_balance && $need > 1 ) {
			$text .= ' ' . sprintf( __( 'You need at least %1$d %2$s to use them.', 'hvacb' ), $need, self::pt( $ctx, $need ) );
		}
		return $text;
	}

	/** The visit rewards switched on in the offer rules, in visit order: {n,title,gain}. */
	public static function visit_ladder( array $rules, array $c, array $ctx ) {
		$labels = array();
		foreach ( (array) $c['rewards'] as $reward ) {
			if ( ! empty( $reward['active'] ) ) {
				$labels[ (string) ( $reward['id'] ?? '' ) ] = (string) ( $reward['label'] ?? '' );
			}
		}
		$gains = array();
		foreach ( $rules as $r ) {
			if ( 'visit' !== ( $r['trigger'] ?? '' ) || empty( $r['active'] ) || ! empty( $r['archived'] ) ) {
				continue;
			}
			$gain = 'points' === $r['kind']
				? '+' . (int) $r['points'] . ' ' . self::pt( $ctx, (int) $r['points'] )
				: ( $labels[ (string) $r['reward'] ] ?? '' );
			if ( '' !== $gain ) {
				$gains[ (int) $r['visit'] ][] = $gain;
			}
		}
		ksort( $gains );
		$steps = array();
		foreach ( $gains as $n => $list ) {
			$steps[] = array( 'n' => $n, 'title' => $ctx['unit'] . ' ' . $n, 'gain' => implode( ' + ', $list ) );
		}
		return $steps;
	}

	public static function sorted_rewards( array $c ) {
		// The points shop must not list earned-only milestones or same-order gifts.
		$rw = array_values( array_filter( (array) $c['rewards'], static function ( $reward ) {
			return ! empty( $reward['active'] ) && ! empty( $reward['claimable'] );
		} ) );
		usort( $rw, static function ( $a, $b ) { return $a['cost'] <=> $b['cost']; } );
		return $rw;
	}

	public static function join_points( array $c ) {
		foreach ( (array) $c['earning_events'] as $e ) {
			if ( 'account_created' === ( $e['key'] ?? '' ) ) {
				return (int) $e['points'];
			}
		}
		return 0;
	}

	/** The first few ways to earn: {pts,label}. */
	public static function quick( array $c ) {
		$out = array();
		foreach ( array_slice( (array) $c['earning_events'], 0, 3 ) as $e ) {
			$label = (string) ( $e['label'] ?? '' );
			$out[] = array( 'pts' => (int) $e['points'], 'label' => '' !== $label ? $label : (string) $e['key'] );
		}
		return $out;
	}

	private static function head( array $c, array $ctx ) {
		if ( 'percentage' === $c['earning_mode'] && $c['earning_percentage'] > 0 ) {
			return sprintf( __( 'Earn %1$s%% back on every %2$s', 'hvacb' ), self::pct( $c['earning_percentage'] ), $ctx['booking'] );
		}
		return sprintf( __( 'Earn %1$d %2$s on every %3$s', 'hvacb' ), (int) $c['booking_points'], self::pt( $ctx, (int) $c['booking_points'] ), $ctx['booking'] );
	}

	/** Sidebar card for visitors who are not signed in. */
	public static function guest_card( array $c, array $ctx ) {
		$join = self::join_points( $c );
		$head = $join > 0 ? sprintf( __( 'Join today and get %1$d %2$s', 'hvacb' ), $join, self::pt( $ctx, $join ) ) : self::head( $c, $ctx );
		$rw   = self::sorted_rewards( $c );
		$next = '';
		$pct  = 0;
		if ( $rw ) {
			$next = sprintf( __( '%1$d %2$s to %3$s', 'hvacb' ), (int) $rw[0]['cost'], self::pt( $ctx, (int) $rw[0]['cost'] ), $rw[0]['label'] );
			$pct  = $join > 0 ? max( 4, min( 100, (int) round( $join / max( 1, (int) $rw[0]['cost'] ) * 100 ) ) ) : 4;
		}
		return array( 'head' => $head, 'next' => $next, 'percent' => $pct, 'value' => self::point_value( $c, $ctx ) );
	}

	/** A worked example (spend, earn, discount), only when earning is per amount and redemption is on. */
	public static function calc( array $c, array $ctx ) {
		if ( 'percentage' !== $c['earning_mode'] || $c['earning_percentage'] <= 0 || empty( $ctx['redeem_on'] ) ) {
			return null;
		}
		$spend = (float) $ctx['example_spend'];
		$earn  = (int) floor( $spend * ( (float) $c['earning_percentage'] / 100 ) );
		$off   = self::redeem_off( $c, $ctx, $earn );
		if ( $earn < 1 || $off <= 0 ) {
			return null;
		}
		return array( 'spend' => call_user_func( $ctx['money'], $spend ), 'earn' => '+' . $earn . ' ' . self::pt( $ctx, $earn ), 'off' => call_user_func( $ctx['money'], $off ), 'earned' => $earn );
	}

	/** The visit journey from the saved milestones, at most six nodes, the last one being the prize. */
	public static function journey( array $c, array $ctx ) {
		$unit = $ctx['unit'];
		$milestones = array_values( array_filter( (array) $c['milestones'], static function ( $m ) {
			return (int) ( $m['visit'] ?? $m['bookings'] ?? 0 ) > 0;
		} ) );
		if ( ! $milestones ) { return array();
		}
		usort( $milestones, static function ( $a, $b ) {
			return (int) ( $a['visit'] ?? $a['bookings'] ) <=> (int) ( $b['visit'] ?? $b['bookings'] );
		} );
		$catalogue = array();
		foreach ( (array) $c['rewards'] as $reward ) {
			$catalogue[ (string) ( $reward['id'] ?? '' ) ] = (string) ( $reward['label'] ?? '' );
		}
		$nodes = array();
		$first = (int) ( $milestones[0]['visit'] ?? $milestones[0]['bookings'] );
		if ( $first > 1 ) {
			if ( 'percentage' === $c['earning_mode'] && (float) $c['earning_percentage'] > 0 ) {
				$intro = sprintf( __( 'Earn %s%% back', 'hvacb' ), self::pct( $c['earning_percentage'] ) );
			} else {
				$intro = __( 'Start earning rewards', 'hvacb' );
			}
			$nodes[] = array( 'n' => 1, 'title' => $unit . ' 1', 'sub' => $intro, 'type' => 'first', 'points' => 0 );
		}
		if ( count( $milestones ) + count( $nodes ) > 6 ) {
			$milestones = array_merge( array_slice( $milestones, 0, max( 0, 5 - count( $nodes ) ) ), array( end( $milestones ) ) );
		}
		foreach ( $milestones as $m ) {
			$visit = (int) ( $m['visit'] ?? $m['bookings'] );
			$is_reward = 'reward' === ( $m['type'] ?? 'points' );
			$points = $is_reward ? 0 : (int) ( $m['points'] ?? 0 );
			$sub = $is_reward ? ( $catalogue[ (string) ( $m['reward'] ?? '' ) ] ?? __( 'Special reward', 'hvacb' ) ) :
				sprintf( __( '+%1$d %2$s', 'hvacb' ), $points, self::pt( $ctx, $points ) );
			$nodes[] = array( 'n' => $visit, 'title' => $unit . ' ' . $visit, 'sub' => $sub,
				'points' => $points, 'type' => 'mid', 'reward' => $is_reward );
		}
		$nodes[0]['type'] = 'first';
		$last = count( $nodes ) - 1;
		if ( $last > 0 ) {
			$nodes[ $last ]['type'] = 'last';
			if ( empty( $nodes[ $last ]['reward'] ) && (int) $nodes[ $last ]['points'] > 0 ) {
				$nodes[ $last ]['sub'] = sprintf( __( '%1$d %2$s', 'hvacb' ), (int) $nodes[ $last ]['points'],
					self::pt( $ctx, (int) $nodes[ $last ]['points'] ) );
			}
		}
		return $nodes;
	}

	/** Logged-out banner: milestones, your points, your next order. A slide whose rules are not saved is left out. */
	public static function banner( array $c, array $ctx ) {
		$unit   = $ctx['unit'];
		$slides = array();
		$join   = self::join_points( $c );
		$rw     = self::sorted_rewards( $c );
		$calc   = self::calc( $c, $ctx );

		$nodes = self::journey( $c, $ctx );
		if ( count( $nodes ) > 1 ) {
			$end   = end( $nodes );
			$title = $end['n'] > 1
				? sprintf( __( 'After %1$d qualifying %2$s, receive %3$s.', 'hvacb' ), (int) $end['n'], strtolower( $unit ), $end['sub'] )
				: __( 'Keep coming back, keep earning.', 'hvacb' );
			$slides[] = array( 'type' => 'milestones', 'tab' => sprintf( /* translators: %s: the word for one visit */ __( '%s milestones', 'hvacb' ), $unit ), 'title' => $title, 'nodes' => $nodes );
		}

		$parts = array();
		if ( $calc ) {
			$parts[] = sprintf( __( 'Spend %1$s and you earn %2$d %3$s.', 'hvacb' ), $calc['spend'], (int) $calc['earned'], self::pt( $ctx, (int) $calc['earned'] ) );
		}
		$redeem = self::redeem_rule( $c, $ctx );
		if ( '' !== $redeem ) {
			$parts[] = $redeem;
		}
		if ( $rw ) {
			$parts[] = sprintf( __( 'Just %1$d %2$s unlock %3$s.', 'hvacb' ), (int) $rw[0]['cost'], self::pt( $ctx, (int) $rw[0]['cost'] ), $rw[0]['label'] );
		}
		$ring = $join > 0 ? $join : ( $calc ? (int) $calc['earned'] : (int) $c['booking_points'] );
		$slides[] = array(
			'type'  => 'points',
			'tab'   => sprintf( /* translators: %s: the word for points */ __( 'Your %s', 'hvacb' ), self::pt( $ctx, 2 ) ),
			'title' => self::head( $c, $ctx ),
			'chip'  => $join > 0 ? sprintf( __( '+ %1$d %2$s when you join', 'hvacb' ), $join, self::pt( $ctx, $join ) ) : '',
			'text'  => implode( ' ', $parts ),
			'ring'  => array( 'value' => $ring, 'label' => self::pt( $ctx, $ring ), 'percent' => $rw ? max( 6, min( 100, (int) round( $ring / max( 1, (int) $rw[0]['cost'] ) * 100 ) ) ) : 100 ),
			'value' => self::point_value( $c, $ctx ),
		);
		if ( $calc ) {
			$slides[] = array( 'type' => 'next', 'tab' => sprintf( /* translators: %s: the word for a booking */ __( 'Your next %s', 'hvacb' ), $ctx['booking'] ), 'title' => __( 'Spend today, save next time', 'hvacb' ), 'calc' => $calc );
		}
		return array(
			'enabled'     => (bool) $slides,
			'slides'      => $slides,
			'point_value' => self::point_value( $c, $ctx ),
			'rules'       => array( 'rewards' => $rw, 'milestones' => (array) $c['milestones'], 'point_plural' => self::pt( $ctx, 2 ) ),
		);
	}

	/** The same rules as plain cards {kicker,title,text} for the Rewards page. */
	public static function rule_cards( array $banner ) {
		$cards = array();
		foreach ( (array) $banner['slides'] as $s ) {
			if ( 'milestones' === $s['type'] ) {
				$lines = array();
				foreach ( $s['nodes'] as $n ) {
					$lines[] = $n['title'] . ': ' . $n['sub'];
				}
				$cards[] = array( 'kicker' => $s['tab'], 'title' => $s['title'], 'text' => implode( ' · ', $lines ) );
			} elseif ( 'points' === $s['type'] ) {
				$cards[] = array( 'kicker' => $s['tab'], 'title' => $s['title'], 'text' => trim( ( $s['chip'] ? $s['chip'] . '. ' : '' ) . $s['text'] ) );
			} elseif ( 'next' === $s['type'] ) {
				$cl      = $s['calc'];
				$cards[] = array( 'kicker' => $s['tab'], 'title' => $s['title'], 'text' => sprintf( '%1$s → %2$s → %3$s', $cl['spend'], $cl['earn'], $cl['off'] ) );
			}
		}
		return $cards;
	}

	/** Figures for a signed-in customer holding $balance points. */
	public static function member( array $c, array $ctx, $balance ) {
		$balance = max( 0, (int) $balance );
		$rewards = self::sorted_rewards( $c );
		$next    = null;
		$prev    = 0;
		foreach ( $rewards as $r ) {
			if ( (int) $r['cost'] > $balance ) {
				$next = $r;
				break;
			}
			$prev = (int) $r['cost'];
		}
		$progress = null;
		if ( $next ) {
			$span     = max( 1, (int) $next['cost'] - $prev );
			$progress = array( 'label' => $next['label'], 'cost' => (int) $next['cost'], 'remaining' => (int) $next['cost'] - $balance, 'percent' => max( 0, min( 100, (int) round( ( ( $balance - $prev ) / $span ) * 100 ) ) ) );
		}
		$marks = array();
		$top   = $rewards ? max( 1, (int) end( $rewards )['cost'] ) : 0;
		foreach ( $rewards as $r ) {
			$marks[] = array( 'at' => (int) round( (int) $r['cost'] / $top * 100 ), 'label' => (string) $r['label'], 'reached' => $balance >= (int) $r['cost'] );
		}
		$off   = self::redeem_off( $c, $ctx, $balance );
		$start = null;
		if ( $balance <= 0 ) {
			$steps = array();
			$sum   = 0;
			$n     = 1;
			foreach ( self::quick( $c ) as $q ) {
				$steps[] = array( 'n' => $n++, 'label' => $q['label'], 'pts' => $q['pts'] );
				$sum    += $q['pts'];
			}
			if ( ! $steps && 'percentage' !== $c['earning_mode'] ) {
				$steps[] = array( 'n' => 1, 'label' => ucfirst( $ctx['booking'] ), 'pts' => (int) $c['booking_points'] );
				$sum     = (int) $c['booking_points'];
			}
			$first  = $rewards ? $rewards[0] : null;
			$ladder = array();
			foreach ( array_slice( $rewards, 0, 3 ) as $r ) {
				$ladder[] = sprintf( __( '%1$s at %2$d', 'hvacb' ), $r['label'], (int) $r['cost'] );
			}
			$start = array(
				'head'   => $first ? sprintf( /* translators: %s: reward name */ __( 'Your first reward: %s', 'hvacb' ), $first['label'] ) : sprintf( /* translators: %s: the word for points */ __( 'Start earning %s', 'hvacb' ), self::pt( $ctx, 2 ) ),
				'sub'    => $first ? sprintf( __( '%1$d %2$s unlocks %3$s.', 'hvacb' ), (int) $first['cost'], self::pt( $ctx, (int) $first['cost'] ), $first['label'] ) : '',
				'steps'  => $steps,
				'total'  => ( $first && $sum >= (int) $first['cost'] ) ? $first['label'] : '',
				'ladder' => implode( ' · ', $ladder ),
			);
		}
		return array(
			'points'       => $balance,
			'available'    => $balance,
			'point_label'  => self::pt( $ctx, $balance ),
			'next'         => $progress,
			'marks'        => $marks,
			'redeem_worth' => $off > 0 ? call_user_func( $ctx['money'], $off ) : null,
			'point_value'  => self::point_value( $c, $ctx ),
			'quick'        => self::quick( $c ),
			'start'        => $start,
		);
	}
}
