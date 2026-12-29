<?php
namespace HVACB\Loyalty;

use HVACB\Growth\RewardsService;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's PUBLIC reward rules, handed to the booking sheet so it can tell the customer what a
 * booking earns or unlocks. Display only: awards are still decided by the server when the service is
 * completed and paid (UnifiedRuleEngine) and the free first-booking service is still added by
 * FirstBookingOffer.
 *
 *  - tiers    : Order Booster (spend levels). A level limited to some services carries its service ids
 *               (include / exclude), so the sheet counts only those services, as the server does.
 *  - visits   : Loyalty Milestone (Nth completed visit)
 *  - growth   : Service Growth (Nth completed visit of specific services; each carries its service ids)
 *  - seasonal : Seasonal Care (running reward campaigns that have a start or end date)
 *  - first    : the free first-booking service
 * Other rules that depend on specific services (include / exclude) are left out, because the sheet
 * cannot promise them from the cart alone.
 */
final class RewardPlan {

	public static function client_config(): array {
		if ( ! RewardsService::enabled() ) {
			return array( 'enabled' => false );
		}
		$conf    = RewardsService::configuration();
		$rewards = array();
		foreach ( (array) ( $conf['rewards'] ?? array() ) as $r ) {
			if ( ! empty( $r['active'] ) && ! empty( $r['id'] ) ) {
				$rewards[ (string) $r['id'] ] = $r;
			}
		}
		$tiers    = array();
		$visits   = array();
		$growth   = array();
		$first    = null;
		foreach ( UnifiedRuleStore::all() as $rule ) {
			if ( empty( $rule['active'] ) || ! empty( $rule['archived'] ) ) {
				continue;
			}
			$trigger  = (string) ( $rule['trigger'] ?? '' );
			$delivery = (string) ( $rule['delivery'] ?? '' );
			if ( 'service_visits' === $trigger ) {
				if ( 'automatic' === $delivery && ! empty( $rule['include'] ) && empty( $rule['exclude'] ) ) {
					$desc = self::describe( $rule, $rewards );
					if ( $desc ) {
						$growth[] = array(
							'id'      => (string) $rule['id'],
							'name'    => (string) $rule['name'],
							'visit'   => max( 1, (int) $rule['visit'] ),
							'every'   => max( 0, (int) $rule['every'] ),
							'include' => array_values( array_map( 'intval', (array) $rule['include'] ) ),
							'reward'  => $desc,
						);
					}
				}
				continue;
			}
			// Spend levels may be limited to some services; every other kind of rule that is, is left out.
			if ( 'spend' !== $trigger && ( ! empty( $rule['include'] ) || ! empty( $rule['exclude'] ) ) ) {
				continue;
			}
			if ( 'first_booking' === $trigger ) {
				$reward = $rewards[ (string) ( $rule['reward'] ?? '' ) ] ?? null;
				if ( 'in_order' === $delivery && 'reward' === ( $rule['kind'] ?? '' ) && $reward && 'free_addon' === ( $reward['type'] ?? '' ) && (int) ( $reward['variation_id'] ?? 0 ) > 0 ) {
					$first = array( 'min_minor' => (int) $rule['min_paid_minor'], 'variant_id' => (int) $reward['variation_id'] );
				}
				continue;
			}
			if ( 'automatic' !== $delivery ) {
				continue;
			}
			$desc = self::describe( $rule, $rewards );
			if ( ! $desc ) {
				continue;
			}
			if ( 'spend' === $trigger ) {
				$tiers[] = array(
					'min_minor' => (int) $rule['min_paid_minor'],
					'reward'    => $desc,
					'include'   => array_values( array_filter( array_map( 'intval', (array) ( $rule['include'] ?? array() ) ) ) ),
					'exclude'   => array_values( array_filter( array_map( 'intval', (array) ( $rule['exclude'] ?? array() ) ) ) ),
				);
			} elseif ( 'visit' === $trigger ) {
				$visits[] = array( 'visit' => max( 1, (int) $rule['visit'] ), 'every' => max( 0, (int) $rule['every'] ), 'reward' => $desc );
			}
		}
		usort( $tiers, static function ( $a, $b ) { return $a['min_minor'] <=> $b['min_minor']; } );
		usort( $visits, static function ( $a, $b ) { return $a['visit'] <=> $b['visit']; } );
		return array( 'enabled' => true, 'tiers' => $tiers, 'visits' => $visits, 'growth' => $growth, 'seasonal' => self::seasonal( $rewards ), 'first' => $first );
	}

	/** Running reward campaigns that have a start or end date: the owner's seasonal offers. */
	private static function seasonal( array $rewards ): array {
		$out = array();
		$dec = 10 ** Currency::decimals();
		foreach ( CampaignStore::running( 'visit' ) as $c ) {
			if ( '' === $c['starts'] && '' === $c['ends'] ) {
				continue;
			}
			$prizes = array();
			foreach ( (array) $c['prizes'] as $p ) {
				$d = 'reward' === ( $p['type'] ?? '' )
					? self::describe( array( 'kind' => 'reward', 'reward' => (string) $p['reward'] ), $rewards )
					: array( 'type' => 'points', 'points' => (int) $p['points'] );
				if ( $d ) {
					$prizes[] = $d;
				}
			}
			if ( ! $prizes ) {
				continue;
			}
			$out[] = array(
				'id'         => (string) $c['id'],
				'name'       => (string) $c['name'],
				'starts'     => (string) $c['starts'],
				'ends'       => (string) $c['ends'],
				'from_visit' => (int) $c['from_visit'],
				'every'      => (int) $c['every'],
				'min_minor'  => (int) round( (float) $c['min_amount'] * $dec ),
				'card'       => 'card' === $c['delivery'],
				'prizes'     => $prizes,
			);
		}
		return $out;
	}

	/** What a rule gives, in plain numbers the sheet can word. Null when it gives nothing the sheet can state. */
	private static function describe( array $rule, array $rewards ): ?array {
		if ( 'points' === ( $rule['kind'] ?? '' ) ) {
			$points = (int) ( $rule['points'] ?? 0 );
			return $points > 0 ? array( 'type' => 'points', 'points' => $points ) : null;
		}
		$r = $rewards[ (string) ( $rule['reward'] ?? '' ) ] ?? null;
		if ( ! $r ) {
			return null;
		}
		$dec  = 10 ** Currency::decimals();
		$type = (string) ( $r['type'] ?? '' );
		$days = max( 0, (int) ( $r['valid_days'] ?? 0 ) );
		if ( 'fixed_discount' === $type ) {
			return array( 'type' => 'credit', 'minor' => (int) round( (float) ( $r['value'] ?? 0 ) * $dec ), 'days' => $days );
		}
		if ( 'percentage_discount' === $type ) {
			return array( 'type' => 'percent', 'percent' => (float) ( $r['percent'] ?? 0 ), 'max_minor' => (int) round( (float) ( $r['max_discount'] ?? 0 ) * $dec ), 'days' => $days );
		}
		return array( 'type' => 'other', 'label' => (string) ( $r['label'] ?? '' ), 'days' => $days );
	}

	/**
	 * A verified customer's history, counted the way the engines count it:
	 *  - prior_bookings: what FirstBookingOffer treats as "not a first booking";
	 *  - visits_done: completed and paid services, as UnifiedRuleEngine counts visits;
	 *  - service_visits: for each Service Growth rule, completed and paid visits that included its services.
	 */
	public static function history( string $email ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( ! is_email( $email ) ) {
			return array( 'prior_bookings' => 0, 'visits_done' => 0, 'service_visits' => array() );
		}
		$b = $wpdb->prefix . 'hvacb_bookings';
		$l = $wpdb->prefix . 'hvacb_order_links';
		$prior = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT b.id) FROM {$b} b
			   LEFT JOIN {$l} l ON l.booking_id=b.id AND l.role='primary'
			  WHERE b.customer_email=%s AND b.is_test=0
			    AND ( b.status NOT IN ('failed','cancelled')
			      OR l.order_id>0 OR b.paid_minor>0 OR b.fulfilment_status='completed' )",
			$email
		) );
		$done = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT b.id) FROM {$b} b
			   INNER JOIN {$l} l ON l.booking_id=b.id AND l.role='primary'
			  WHERE b.customer_email=%s AND b.is_test=0 AND b.status='success'
			    AND b.fulfilment_status='completed' AND b.completed_at IS NOT NULL
			    AND b.paid_minor>0 AND l.paid_event_fired=1",
			$email
		) );
		$service = array();
		$items   = $wpdb->prefix . 'hvacb_booking_items';
		foreach ( UnifiedRuleStore::all() as $rule ) {
			if ( empty( $rule['active'] ) || ! empty( $rule['archived'] ) || 'service_visits' !== $rule['trigger'] || empty( $rule['include'] ) ) {
				continue;
			}
			$ids = array_values( array_filter( array_map( 'intval', (array) $rule['include'] ) ) );
			if ( ! $ids ) {
				continue;
			}
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$service[ (string) $rule['id'] ] = max( 0, (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(DISTINCT b.id) FROM {$b} b
				   INNER JOIN {$l} l ON l.booking_id=b.id AND l.role='primary'
				   INNER JOIN {$items} i ON i.booking_id=b.id AND i.variant_id IN ({$in})
				  WHERE b.customer_email=%s AND b.is_test=0 AND b.status='success'
				    AND b.fulfilment_status='completed' AND b.completed_at IS NOT NULL
				    AND b.paid_minor>0 AND l.paid_event_fired=1",
				array_merge( $ids, array( $email ) )
			) ) );
		}
		return array( 'prior_bookings' => max( 0, $prior ), 'visits_done' => max( 0, $done ), 'service_visits' => $service );
	}
}
