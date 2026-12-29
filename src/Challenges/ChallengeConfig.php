<?php
/**
 * Challenges: check and normalise what the owner typed into a challenge definition. Pure, no WordPress.
 *
 * Prizes reuse the Give a Reward validators, so a challenge prize can never be something a gift could not be.
 * The result carries the selection settings ChallengeSelection understands and the per-tier prize inputs; the
 * real prize is frozen again, with the winner's own customer id, when the round is finalized.
 *
 * Not offered yet, and therefore not accepted: service filters, scratch delivery, per-order
 * weighting, and winning more than once per round.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

use HVACB\Commerce\Money;
use HVACB\Loyalty\RewardGrantPolicy;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class ChallengeConfig {
	const MAX_TIERS = 5;

	/**
	 * @param callable $catalogue fn(string $reward_id): array a saved reward row, or an empty array.
	 * @return array{ok:bool,errors:string[],config:array,selection:array}
	 */
	public static function normalize( array $in, int $decimals, string $currency, int $default_valid_days, string $default_tz, callable $catalogue ): array {
		$errors = array();
		$text   = static function ( $v, int $max ): string {
			return RewardGrantPolicy::clean_text( (string) $v, $max );
		};
		$c = array(
			'name'         => $text( $in['name'] ?? '', 160 ),
			'description'  => $text( $in['description'] ?? '', 500 ),
			'terms'        => $text( $in['terms'] ?? '', 1000 ),
			'recurrence'   => (string) ( $in['recurrence'] ?? 'once' ),
			'anchor'       => trim( (string) ( $in['anchor'] ?? '' ) ),
			'once_end'     => trim( (string) ( $in['once_end'] ?? '' ) ),
			'timezone'     => trim( (string) ( $in['timezone'] ?? '' ) ) ?: $default_tz,
			'grace_days'   => ChallengeSchedule::clamp_grace( (int) ( $in['grace_days'] ?? 7 ) ),
			'min_spend_minor' => 0,
			'count_on'     => 'paid' === (string) ( $in['count_on'] ?? '' ) ? 'paid' : 'completed',
			'mode'         => (string) ( $in['mode'] ?? '' ),
			'rank_by'      => (string) ( $in['rank_by'] ?? '' ),
			'threshold_count' => max( 0, (int) ( $in['threshold_count'] ?? 0 ) ),
			'threshold_spend_minor' => 0,
			'max_winners'  => max( 0, (int) ( $in['max_winners'] ?? 0 ) ),
			'budget_minor' => 0,
			'budget_points' => max( 0, (int) ( $in['budget_points'] ?? 0 ) ),
			'tiers'        => array(),
			'show_names'   => ! empty( $in['show_names'] ),
			'results_email' => 'qualified' === (string) ( $in['results_email'] ?? '' ) ? 'qualified' : 'off',
			'winner_email' => ! empty( $in['winner_email'] ),
		);
		if ( '' === $c['name'] ) {
			$errors[] = 'name_required';
		}
		if ( ! in_array( $c['recurrence'], ChallengeSchedule::RECURRENCES, true ) ) {
			$errors[] = 'recurrence_invalid';
		}
		if ( ! ChallengeSchedule::timezone( $c['timezone'] ) ) {
			$errors[] = 'timezone_invalid';
		}
		$r = ChallengeSchedule::round( $c['recurrence'], $c['timezone'], $c['anchor'], 0, $c['once_end'], $c['grace_days'] );
		if ( ! $r ) {
			$errors[] = 'once' === $c['recurrence'] ? 'dates_invalid' : 'anchor_invalid';
		}
		foreach ( array( 'min_spend_minor' => 'min_spend', 'threshold_spend_minor' => 'threshold_spend', 'budget_minor' => 'budget' ) as $field => $key ) {
			$raw = trim( (string) ( $in[ $key ] ?? '' ) );
			if ( '' === $raw ) {
				continue;
			}
			try {
				$c[ $field ] = Money::to_minor( $raw, $decimals );
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = $key . '_invalid';
			}
		}

		// Prize tiers. Guaranteed modes have exactly one; limited modes may have several.
		$raw_tiers = isset( $in['tiers'] ) && is_array( $in['tiers'] ) ? array_values( $in['tiers'] ) : array();
		if ( count( $raw_tiers ) > self::MAX_TIERS ) {
			$errors[] = 'too_many_tiers';
			$raw_tiers = array_slice( $raw_tiers, 0, self::MAX_TIERS );
		}
		$sel_tiers = array();
		foreach ( $raw_tiers as $t ) {
			$p     = isset( $t['prize'] ) && is_array( $t['prize'] ) ? $t['prize'] : array();
			$qty   = (int) ( $t['qty'] ?? 1 );
			$check = self::prize( $p, $decimals, $currency, $default_valid_days, $catalogue );
			if ( ! $check['ok'] ) {
				$errors = array_merge( $errors, $check['errors'] );
				continue;
			}
			$c['tiers'][] = array( 'qty' => $qty, 'prize' => $check['input'] );
			$d            = $check['draft'];
			$sel_tiers[]  = array(
				'qty'        => $qty,
				'face_minor' => RewardGrantPolicy::KIND_FIXED === $d['kind'] ? (int) $d['value_minor'] : ( RewardGrantPolicy::KIND_PERCENT === $d['kind'] ? (int) $d['max_discount_minor'] : 0 ),
				'points'     => (int) $d['points'],
				'service'    => RewardGrantPolicy::KIND_ADDON === $d['kind'],
			);
		}
		$sel = array(
			'mode' => $c['mode'], 'tiers' => $sel_tiers, 'rank_by' => $c['rank_by'], 'threshold_count' => $c['threshold_count'],
			'threshold_spend_minor' => $c['threshold_spend_minor'], 'max_winners' => $c['max_winners'],
			'budget_minor' => $c['budget_minor'], 'budget_points' => $c['budget_points'],
		);
		$errors = array_merge( $errors, ChallengeSelection::validate( $sel ) );
		$errors = array_values( array_unique( $errors ) );
		return array( 'ok' => array() === $errors, 'errors' => $errors, 'config' => $c, 'selection' => $sel );
	}

	/**
	 * One prize, checked by the gift validators. Scratch delivery is not accepted for challenges yet.
	 *
	 * @return array{ok:bool,errors:string[],input:array,draft:array}
	 */
	private static function prize( array $p, int $decimals, string $currency, int $days, callable $catalogue ): array {
		$kind = (string) ( $p['kind'] ?? '' );
		$in   = array(
			'kind' => $kind, 'points' => (string) ( $p['points'] ?? '' ), 'amount' => (string) ( $p['amount'] ?? '' ),
			'percent' => (string) ( $p['percent'] ?? '' ), 'max_discount' => (string) ( $p['max_discount'] ?? '' ),
			'valid_days' => (string) ( $p['valid_days'] ?? '' ), 'reason_code' => 'occasion', 'delivery' => 'immediate',
		);
		if ( ! in_array( $kind, array( 'points', 'fixed', 'percent', 'catalogue' ), true ) ) {
			return array( 'ok' => false, 'errors' => array( 'prize_kind_invalid' ), 'input' => array(), 'draft' => array() );
		}
		if ( 'catalogue' === $kind ) {
			$in['reward_id'] = (string) ( $p['reward_id'] ?? '' );
			$in['reward']    = $catalogue( $in['reward_id'] );
		}
		$n = RewardGrantPolicy::normalize( $in, 1, $decimals, $currency, $days );
		if ( ! $n['ok'] ) {
			return array( 'ok' => false, 'errors' => array_map( static function ( $e ) { return 'prize_' . $e; }, $n['errors'] ), 'input' => array(), 'draft' => array() );
		}
		unset( $in['reward'] );
		return array( 'ok' => true, 'errors' => array(), 'input' => $in, 'draft' => $n['draft'] );
	}
}
