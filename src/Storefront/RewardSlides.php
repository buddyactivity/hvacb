<?php
namespace HVACB\Storefront;

use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The rewards slider's slides, built only from what the business has really switched on:
 * the earning rule, visit (milestone) rules, Order Booster (spend) rules, points spending
 * and the free first-booking service. A slide with no matching rule is left out, so the slider
 * can never promise something the loyalty settings do not give. Wording is kept short on purpose.
 */
final class RewardSlides {

	private static function pct( $v ): string {
		return rtrim( rtrim( number_format( (float) $v, 2 ), '0' ), '.' );
	}

	/** "₹180", "10% off", "+100", "Free": what one rule gives, in a few characters. */
	private static function gain( array $rule, array $rewards, array $ctx ): string {
		if ( 'points' === $rule['kind'] ) {
			return '+' . (int) $rule['points'];
		}
		$r = $rewards[ $rule['reward'] ] ?? null;
		if ( ! $r || empty( $r['active'] ) ) {
			return '';
		}
		$type = (string) ( $r['type'] ?? '' );
		if ( 'fixed_discount' === $type && (float) ( $r['value'] ?? 0 ) > 0 ) {
			return (string) call_user_func( $ctx['money'], (float) $r['value'] );
		}
		if ( 'percentage_discount' === $type && (float) ( $r['percent'] ?? 0 ) > 0 ) {
			return sprintf( /* translators: %s: a percentage, e.g. 10 */ __( '%s%% off', 'hvacb' ), self::pct( $r['percent'] ) );
		}
		if ( 'free_addon' === $type ) {
			return __( 'Free', 'hvacb' );
		}
		return (string) ( $r['label'] ?? '' );
	}

	/** One or two words naming what a free add-on gives ("thermostat check"), shown under "Free" on the visit track. */
	private static function what( array $rule, array $rewards ): string {
		$r = 'points' === $rule['kind'] ? null : ( $rewards[ $rule['reward'] ] ?? null );
		if ( ! $r || 'free_addon' !== ( $r['type'] ?? '' ) ) {
			return '';
		}
		$name  = trim( (string) preg_replace( '/\([^)]*\)/u', '', (string) ( $r['label'] ?? '' ) ) );
		$name  = trim( (string) preg_replace( '/^free\b[\s:\-]*/iu', '', $name ) );
		$words = (array) preg_split( '/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		return implode( ' ', array_slice( $words, -2 ) );
	}

	/** Name of the service behind a FluentCart variation, from the storefront catalogue. */
	private static function service_name( int $variation_id, array $catalog ): string {
		foreach ( $catalog as $p ) {
			foreach ( (array) ( $p['variants'] ?? array() ) as $v ) {
				if ( (int) ( $v['id'] ?? 0 ) !== $variation_id ) {
					continue;
				}
				$title = (string) ( $v['title'] ?? '' );
				return ( count( $p['variants'] ) > 1 && '' !== $title && $title !== $p['name'] ) ? $p['name'] . ' · ' . $title : (string) $p['name'];
			}
		}
		return '';
	}

	public static function build( array $c, array $ctx, array $catalog ): array {
		$slides  = array();
		$rewards = array();
		foreach ( (array) $c['rewards'] as $r ) {
			$rewards[ (string) ( $r['id'] ?? '' ) ] = $r;
		}
		$rules = array_values( array_filter( UnifiedRuleStore::all(), static function ( $r ) {
			return ! empty( $r['active'] ) && empty( $r['archived'] );
		} ) );
		$pt    = static function ( $n ) use ( $ctx ) { return (string) call_user_func( $ctx['point'], (int) $n ); };
		$pct   = RewardsCopy::earn_pct( $c );
		$value = RewardsCopy::point_value( $c, $ctx );

		// 1. How points are earned.
		if ( null !== $pct ) {
			$slides[] = array( 'type' => 'earn', 'big' => self::pct( $pct ) . '%', 'lead' => sprintf( /* translators: %s: the word for a booking */ __( 'back on every %s', 'hvacb' ), $ctx['booking'] ), 'chip' => $value );
		} elseif ( 'fixed' === $c['earning_mode'] && (int) $c['booking_points'] > 0 ) {
			$slides[] = array( 'type' => 'earn', 'big' => '+' . (int) $c['booking_points'], 'lead' => sprintf( /* translators: 1: the word for points, 2: the word for a booking */ __( '%1$s on every %2$s', 'hvacb' ), $pt( (int) $c['booking_points'] ), $ctx['booking'] ), 'chip' => $value );
		}

		// 2. Visit milestones.
		$nodes = array();
		foreach ( $rules as $r ) {
			if ( 'visit' !== $r['trigger'] ) {
				continue;
			}
			$g = self::gain( $r, $rewards, $ctx );
			if ( '' === $g ) {
				continue;
			}
			$n = (int) $r['visit'];
			if ( isset( $nodes[ $n ] ) ) {
				continue;   // one node per visit number
			}
			$nodes[ $n ] = array( 'n' => $n, 'label' => $ctx['unit'] . ' ' . $n, 'gain' => $g, 'what' => self::what( $r, $rewards ) );
		}
		if ( $nodes ) {
			ksort( $nodes );
			$nodes = array_values( $nodes );
			if ( count( $nodes ) > 4 ) {
				$nodes = array_merge( array_slice( $nodes, 0, 3 ), array( end( $nodes ) ) );
			}
			$slides[] = array( 'type' => 'visits', 'title' => __( 'Visit more.', 'hvacb' ), 'title2' => __( 'Win more.', 'hvacb' ), 'nodes' => $nodes );
		}

		// 3. Order Booster: bigger bookings, bigger rewards.
		$tiers = array();
		foreach ( $rules as $r ) {
			if ( 'spend' !== $r['trigger'] || (int) $r['min_paid_minor'] < 1 ) {
				continue;
			}
			$g = self::gain( $r, $rewards, $ctx );
			if ( '' !== $g ) {
				$tiers[ (int) $r['min_paid_minor'] ] = array( 'top' => $g, 'sub' => sprintf( /* translators: %s: a minimum spend, e.g. ₹2,250 */ __( 'on %s+', 'hvacb' ), Currency::show( (int) $r['min_paid_minor'] ) ) );
			}
		}
		if ( $tiers ) {
			ksort( $tiers );
			$slides[] = array( 'type' => 'boost', 'title' => __( 'Spend more.', 'hvacb' ), 'title2' => __( 'Get more.', 'hvacb' ), 'tiers' => array_slice( array_values( $tiers ), 0, 3 ) );
		}

		// 4. Spending points on the next booking.
		if ( ! empty( $ctx['redeem_on'] ) && (int) $c['redeem_percentage'] > 0 ) {
			$chips = array();
			if ( null !== $pct ) {
				$chips[] = sprintf( /* translators: %s: a percentage */ __( 'Earn %s%% back', 'hvacb' ), self::pct( $pct ) );
			} elseif ( (int) $c['booking_points'] > 0 ) {
				$chips[] = sprintf( /* translators: 1: number, 2: the word for points */ __( 'Earn %1$d %2$s', 'hvacb' ), (int) $c['booking_points'], $pt( (int) $c['booking_points'] ) );
			}
			$chips[]  = sprintf( /* translators: %d: a percentage */ __( 'Spend up to %d%%', 'hvacb' ), (int) $c['redeem_percentage'] );
			$slides[] = array( 'type' => 'spend', 'title' => __( 'Book today. Save on your next visit.', 'hvacb' ), 'text' => RewardsCopy::redeem_rule( $c, $ctx, false ), 'chips' => $chips );
		}

		// 5. The free first-booking service.
		foreach ( $rules as $r ) {
			if ( 'first_booking' !== $r['trigger'] || 'reward' !== $r['kind'] ) {
				continue;
			}
			$rw = $rewards[ $r['reward'] ] ?? null;
			if ( ! $rw || empty( $rw['active'] ) || 'free_addon' !== ( $rw['type'] ?? '' ) || (int) ( $rw['variation_id'] ?? 0 ) < 1 ) {
				continue;
			}
			$name = self::service_name( (int) $rw['variation_id'], $catalog );
			if ( '' === $name ) {
				continue;
			}
			$slides[] = array(
				'type'  => 'free',
				'title' => sprintf( /* translators: %s: a service name */ __( '%s, on us.', 'hvacb' ), $name ),
				'text'  => (int) $r['min_paid_minor'] > 0
					? sprintf( /* translators: %s: a minimum spend */ __( 'Free with your first booking over %s.', 'hvacb' ), Currency::show( (int) $r['min_paid_minor'] ) )
					: __( 'Complimentary with your first booking.', 'hvacb' ),
			);
			break;
		}
		return $slides;
	}
}
