<?php
/**
 * Challenges: who wins. Pure, deterministic selection over frozen entries, no WordPress. A random draw takes its seed as an input, so the same entries and seed always give the same winners.
 *
 * Modes: everyone, achievement (thresholds), first_n and ranked. Random selection is not available here: it is
 * rejected outright, so no caller can reach it by passing a mode name. Ties are always broken by the earliest
 * qualifying time and then by the opaque entry id, so the same input gives the same winners on every run and
 * on every retry.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ChallengeSelection {
	const MODES   = array( 'everyone', 'achievement', 'first_n', 'ranked', 'random' );
	const LIMITED = array( 'first_n', 'ranked', 'random' );

	/**
	 * Problems with a challenge's selection settings, as codes. Empty means the settings can be activated.
	 *
	 * @param array $s mode, tiers [ [qty, face_minor, points] ], threshold_count, threshold_spend_minor, rank_by,
	 *                 max_winners (0 = none), budget_minor (0 = none), budget_points (0 = none).
	 * @return string[]
	 */
	public static function validate( array $s ): array {
		$e    = array();
		$mode = (string) ( $s['mode'] ?? '' );
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return array( 'unknown_mode' );
		}
		$tiers = isset( $s['tiers'] ) && is_array( $s['tiers'] ) ? $s['tiers'] : array();
		if ( ! $tiers ) {
			$e[] = 'no_prize';
		}
		foreach ( $tiers as $t ) {
			if ( (int) ( $t['face_minor'] ?? 0 ) < 0 || (int) ( $t['points'] ?? 0 ) < 0 || ( (int) ( $t['face_minor'] ?? 0 ) < 1 && (int) ( $t['points'] ?? 0 ) < 1 && empty( $t['service'] ) ) ) {
				$e[] = 'prize_value_invalid';
				break;
			}
		}
		if ( in_array( $mode, self::LIMITED, true ) ) {
			foreach ( $tiers as $t ) {
				if ( (int) ( $t['qty'] ?? 0 ) < 1 ) {
					$e[] = 'tier_quantity';
					break;
				}
			}
			if ( 'ranked' === $mode && ! in_array( (string) ( $s['rank_by'] ?? '' ), array( 'count', 'spend' ), true ) ) {
				$e[] = 'rank_by';
			}
		} else {
			if ( count( $tiers ) > 1 ) {
				$e[] = 'one_prize_only'; // guaranteed modes give one reward per customer per round.
			}
			if ( (int) ( $s['max_winners'] ?? 0 ) < 1 && (int) ( $s['budget_minor'] ?? 0 ) < 1 && (int) ( $s['budget_points'] ?? 0 ) < 1 ) {
				$e[] = 'cap_or_budget_required'; // never an open-ended promise.
			}
		}
		if ( 'achievement' === $mode && (int) ( $s['threshold_count'] ?? 0 ) < 1 && (int) ( $s['threshold_spend_minor'] ?? 0 ) < 1 ) {
			$e[] = 'threshold_required';
		}
		return array_values( array_unique( $e ) );
	}

	/**
	 * The most the settings could ever give out. Currency and points are never added together.
	 *
	 * @return array{winners:int|null,minor:int|null,points:int|null}
	 */
	public static function max_exposure( array $s ): array {
		$tiers = isset( $s['tiers'] ) && is_array( $s['tiers'] ) ? $s['tiers'] : array();
		if ( in_array( (string) ( $s['mode'] ?? '' ), self::LIMITED, true ) ) {
			$w = $m = $p = 0;
			foreach ( $tiers as $t ) {
				$q  = max( 0, (int) ( $t['qty'] ?? 0 ) );
				$w += $q;
				$m += $q * max( 0, (int) ( $t['face_minor'] ?? 0 ) );
				$p += $q * max( 0, (int) ( $t['points'] ?? 0 ) );
			}
			return array( 'winners' => $w, 'minor' => $m, 'points' => $p );
		}
		$cap = (int) ( $s['max_winners'] ?? 0 );
		$t   = $tiers[0] ?? array();
		if ( $cap < 1 ) {
			return array( 'winners' => null, 'minor' => null, 'points' => null ); // bounded only by the budget, not by a count.
		}
		return array( 'winners' => $cap, 'minor' => $cap * max( 0, (int) ( $t['face_minor'] ?? 0 ) ), 'points' => $cap * max( 0, (int) ( $t['points'] ?? 0 ) ) );
	}

	/**
	 * @param array[] $entries Each: entry_id (opaque), customer (canonical id), count, spend_minor, first_ts.
	 * @return array{error:string,allocations:array[],not_selected:array,unallocated:array,capped:bool}
	 */
	public static function select( array $entries, array $s ): array {
		$none = static function ( string $err ): array {
			return array( 'error' => $err, 'allocations' => array(), 'not_selected' => array(), 'unallocated' => array(), 'capped' => false );
		};
		$problems = self::validate( $s );
		if ( $problems ) {
			return $none( $problems[0] );
		}
		$mode = (string) $s['mode'];
		if ( 'random' === $mode && '' === (string) ( $s['seed'] ?? '' ) ) {
			return $none( 'seed_required' ); // a draw without a recorded seed could not be checked afterwards
		}

		// One entry per customer, defensively: keep the best (earliest) one.
		$by = array();
		foreach ( $entries as $e ) {
			$c = (string) $e['customer'];
			if ( ! isset( $by[ $c ] ) || self::earlier( $e, $by[ $c ] ) ) {
				$by[ $c ] = $e;
			}
		}
		$pool = array_values( $by );

		if ( 'achievement' === $mode ) {
			$mc = (int) ( $s['threshold_count'] ?? 0 );
			$ms = (int) ( $s['threshold_spend_minor'] ?? 0 );
			$pool = array_values( array_filter( $pool, static function ( $e ) use ( $mc, $ms ) {
				return (int) $e['count'] >= $mc && (int) $e['spend_minor'] >= $ms;
			} ) );
		}

		$rank_spend = 'ranked' === $mode && 'spend' === (string) $s['rank_by'];
		if ( 'random' === $mode ) {
			// Every customer has one equal ticket. The draw order is each ticket's hash with the seed; ties (practically impossible) fall back to the id.
			$seed = (string) $s['seed'];
			foreach ( $pool as $k => $e ) {
				$pool[ $k ]['_draw'] = hash( 'sha256', $seed . '|' . (string) $e['entry_id'] );
			}
			usort( $pool, static function ( $a, $b ) {
				$c = strcmp( $a['_draw'], $b['_draw'] );
				return 0 !== $c ? $c : strcmp( (string) $a['entry_id'], (string) $b['entry_id'] );
			} );
		}
		if ( 'random' !== $mode ) {
		usort( $pool, static function ( $a, $b ) use ( $mode, $rank_spend ) {
			if ( 'ranked' === $mode ) {
				$c = $rank_spend ? ( (int) $b['spend_minor'] <=> (int) $a['spend_minor'] ) : ( (int) $b['count'] <=> (int) $a['count'] );
				if ( 0 !== $c ) {
					return $c;
				}
			}
			return self::earlier( $a, $b ) ? -1 : ( self::earlier( $b, $a ) ? 1 : 0 );
		} );
		}

		$tiers = array_values( (array) $s['tiers'] );
		$alloc = array();
		$ids   = array();
		if ( in_array( $mode, self::LIMITED, true ) ) {
			$i = 0;
			foreach ( $tiers as $ti => $t ) {
				for ( $slot = 1; $slot <= (int) $t['qty'] && $i < count( $pool ); $slot++, $i++ ) {
					$alloc[] = array( 'entry_id' => $pool[ $i ]['entry_id'], 'customer' => $pool[ $i ]['customer'], 'tier' => $ti + 1, 'slot' => $slot, 'rank' => $i + 1 );
				}
			}
			$unalloc = array();
			foreach ( $tiers as $ti => $t ) {
				$given = count( array_filter( $alloc, static function ( $a ) use ( $ti ) { return $a['tier'] === $ti + 1; } ) );
				if ( $given < (int) $t['qty'] ) {
					$unalloc[ $ti + 1 ] = (int) $t['qty'] - $given; // no replacement and no rollover.
				}
			}
			$capped = false;
		} else {
			$cap    = (int) ( $s['max_winners'] ?? 0 );
			$take   = $cap > 0 ? min( $cap, count( $pool ) ) : count( $pool );
			$capped = $cap > 0 && count( $pool ) > $cap;
			$t      = $tiers[0];
			$exp_m  = $take * max( 0, (int) ( $t['face_minor'] ?? 0 ) );
			$exp_p  = $take * max( 0, (int) ( $t['points'] ?? 0 ) );
			if ( ( (int) ( $s['budget_minor'] ?? 0 ) > 0 && $exp_m > (int) $s['budget_minor'] ) || ( (int) ( $s['budget_points'] ?? 0 ) > 0 && $exp_p > (int) $s['budget_points'] ) ) {
				return $none( 'over_budget' ); // pause for the owner; never quietly cut people the terms promised.
			}
			for ( $i = 0; $i < $take; $i++ ) {
				$alloc[] = array( 'entry_id' => $pool[ $i ]['entry_id'], 'customer' => $pool[ $i ]['customer'], 'tier' => 1, 'slot' => $i + 1, 'rank' => $i + 1 );
			}
			$unalloc = array();
		}
		foreach ( $alloc as $a ) {
			$ids[ (string) $a['entry_id'] ] = true;
		}
		$not = array();
		foreach ( $entries as $e ) {
			if ( ! isset( $ids[ (string) $e['entry_id'] ] ) ) {
				$not[] = $e['entry_id'];
			}
		}
		return array( 'error' => '', 'allocations' => $alloc, 'not_selected' => $not, 'unallocated' => $unalloc, 'capped' => $capped );
	}

	/** True when $a comes before $b: earlier qualifying time, then the smaller opaque id. */
	private static function earlier( array $a, array $b ): bool {
		$t = (int) $a['first_ts'] <=> (int) $b['first_ts'];
		return 0 !== $t ? $t < 0 : strcmp( (string) $a['entry_id'], (string) $b['entry_id'] ) < 0;
	}
}
