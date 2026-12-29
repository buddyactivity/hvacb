<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Owner-configured visit milestones. Each rule says "at visit N, give X":
 *   points : a number of points;
 *   reward : a reward from the reward list (for example a free service).
 * Owners choose any visit numbers: 3, 5, 10, 15 or every visit 1 to 5.
 * `every` repeats a rule (every 5 visits) when greater than zero.
 */
final class MilestoneRules {
	const POINTS = 'points';
	const REWARD = 'reward';

	/** @return array<int,array{visit:int,every:int,type:string,points:int,reward:string,label:string}> */
	public static function sanitize( array $rules ) {
		$clean = array();
		foreach ( $rules as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$visit = (int) ( $r['visit'] ?? $r['bookings'] ?? 0 );
			$type  = ( $r['type'] ?? self::POINTS ) === self::REWARD ? self::REWARD : self::POINTS;
			$pts   = (int) ( $r['points'] ?? 0 );
			$rew   = preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $r['reward'] ?? '' ) ) );
			if ( $visit < 1 || $visit > 1000 ) {
				continue;
			}
			if ( self::POINTS === $type && $pts < 1 ) {
				continue;
			}
			if ( self::REWARD === $type && '' === $rew ) {
				continue;
			}
			$clean[] = array(
				'visit'  => $visit,
				'every'  => max( 0, min( 1000, (int) ( $r['every'] ?? 0 ) ) ),
				'type'   => $type,
				'points' => self::POINTS === $type ? $pts : 0,
				'reward' => self::REWARD === $type ? $rew : '',
				'label'  => trim( (string) ( $r['label'] ?? '' ) ),
			);
		}
		usort( $clean, function ( $a, $b ) {
			return $a['visit'] <=> $b['visit'];
		} );
		return $clean;
	}

	/**
	 * Rules whose visit has been reached and not yet awarded.
	 *
	 * @param array    $rules   Sanitized rules.
	 * @param int      $visits  Customer's qualifying visit count now.
	 * @param string[] $awarded Keys already given, as returned in each result's 'key'.
	 * @return array<int,array> rules plus a unique 'key' per rule and occurrence
	 */
	public static function due( array $rules, $visits, array $awarded ) {
		$out = array();
		foreach ( $rules as $r ) {
			$hits = array();
			if ( $visits >= $r['visit'] ) {
				$hits[] = $r['visit'];
				if ( $r['every'] > 0 ) {
					for ( $v = $r['visit'] + $r['every']; $v <= $visits; $v += $r['every'] ) {
						$hits[] = $v;
					}
				}
			}
			foreach ( $hits as $v ) {
				$key = $r['type'] . ':' . $r['visit'] . ':' . $r['every'] . ':' . $v;
				if ( ! in_array( $key, $awarded, true ) ) {
					$out[] = $r + array( 'key' => $key, 'at_visit' => $v );
				}
			}
		}
		return $out;
	}
}
