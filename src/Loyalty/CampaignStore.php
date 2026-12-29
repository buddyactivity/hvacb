<?php
namespace HVACB\Loyalty;

use HVACB\Growth\RewardsService;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's reward campaigns. A campaign is a trigger (what starts it), a prize (or a short ladder of prizes: the
 * customer's 1st award gets the 1st prize, the 2nd the 2nd, and the last repeats), a delivery (given at once, or as a
 * scratch card) and limits. Prizes are always decided in advance: no chance and no empty card.
 */
final class CampaignStore {
	const OPTION     = 'hvacb_campaigns';
	const MAX        = 20;
	const MAX_PRIZES = 5;

	const TRIGGERS = array(
		'visit'    => 'A completed, paid visit',
		'feedback' => 'Customer shares feedback',
		'welcome'  => 'Customer creates an account',
	);

	/** A reward id as the catalogue stores it. Ids made from a title can contain a percent sign, so sanitize_key() would change them. */
	public static function reward_id( $v ): string {
		return (string) preg_replace( '/[^a-z0-9_%-]/', '', strtolower( (string) $v ) );
	}

	/** @return array[] every saved campaign, cleaned */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $c ) {
			$c = is_array( $c ) ? self::clean( $c ) : null;
			if ( $c ) { $out[] = $c;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}

	public static function find( string $id ): ?array {
		foreach ( self::all() as $c ) {
			if ( $c['id'] === $id ) { return $c;
			}
		}
		return null;
	}

	/** Campaigns that may give something now for this trigger: on, inside their dates, and with a prize that can really be given. */
	public static function running( string $trigger ): array {
		$today = gmdate( 'Y-m-d' );
		$out   = array();
		foreach ( self::all() as $c ) {
			if ( ! $c['active'] || $c['trigger'] !== $trigger || '' !== self::problem( $c ) ) { continue;
			}
			if ( '' !== $c['starts'] && $today < $c['starts'] ) { continue;
			}
			if ( '' !== $c['ends'] && $today > $c['ends'] ) { continue;
			}
			$out[] = $c;
		}
		return $out;
	}

	public static function save( array $list ): array {
		$clean = array();
		$seen  = array();
		foreach ( $list as $c ) {
			$c = is_array( $c ) ? self::clean( $c ) : null;
			if ( ! $c ) { continue;
			}
			while ( isset( $seen[ $c['id'] ] ) ) { $c['id'] = substr( $c['id'], 0, 20 ) . 'x' . substr( bin2hex( random_bytes( 1 ) ), 0, 2 );
			}
			$seen[ $c['id'] ] = true;
			$clean[] = $c;
		}
		update_option( self::OPTION, array_slice( $clean, 0, self::MAX ), false );
		return self::all();
	}

	private static function date( $v ): string {
		$v = trim( (string) $v );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	}

	/** One campaign as it is stored, or null when it is not a campaign at all. */
	public static function clean( array $in ): ?array {
		$name = sanitize_text_field( (string) ( $in['name'] ?? '' ) );
		if ( '' === $name ) { return null;
		}
		$id = substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $in['id'] ?? '' ) ) ), 0, 24 );
		if ( '' === $id ) { $id = 'c' . bin2hex( random_bytes( 4 ) );
		}
		$trigger = isset( self::TRIGGERS[ $in['trigger'] ?? '' ] ) ? (string) $in['trigger'] : 'visit';
		$prizes  = array();
		foreach ( (array) ( $in['prizes'] ?? array() ) as $p ) {
			if ( ! is_array( $p ) ) { continue;
			}
			$type = 'reward' === ( $p['type'] ?? '' ) ? 'reward' : 'points';
			$pts  = absint( $p['points'] ?? 0 );
			$rw   = self::reward_id( $p['reward'] ?? '' );
			if ( ( 'points' === $type && $pts < 1 ) || ( 'reward' === $type && '' === $rw ) ) { continue;
			}
			$prizes[] = array( 'type' => $type, 'points' => 'points' === $type ? min( 1000000, $pts ) : 0, 'reward' => 'reward' === $type ? $rw : '' );
			if ( count( $prizes ) >= self::MAX_PRIZES ) { break;
			}
		}
		return array(
			'id'               => $id,
			'name'             => $name,
			'active'           => ! empty( $in['active'] ) && $prizes,
			'trigger'          => $trigger,
			'from_visit'       => max( 1, min( 1000, absint( $in['from_visit'] ?? 1 ) ) ),
			'every'            => min( 1000, absint( $in['every'] ?? 0 ) ),
			'delivery'         => 'instant' === ( $in['delivery'] ?? '' ) ? 'instant' : 'card',
			'prizes'           => $prizes,
			'min_amount'       => max( 0, round( (float) ( $in['min_amount'] ?? 0 ), 2 ) ),
			'card_days'        => max( 1, min( 365, absint( $in['card_days'] ?? 30 ) ) ),
			'min_gap_days'     => min( 365, absint( $in['min_gap_days'] ?? 0 ) ),
			'max_per_customer' => absint( $in['max_per_customer'] ?? 0 ),
			'total_cap'        => absint( $in['total_cap'] ?? 0 ),
			'starts'           => self::date( $in['starts'] ?? '' ),
			'ends'             => self::date( $in['ends'] ?? '' ),
		);
	}

	/** The reward (from the owner's catalogue) a reward prize points at, or null when it is missing or switched off. */
	public static function reward( string $id ): ?array {
		foreach ( RewardsService::rewards() as $r ) {
			if ( (string) $r['id'] === $id ) { return $r;
			}
		}
		return null;
	}

	public static function prize_ok( array $p ): bool {
		return 'reward' === $p['type'] ? null !== self::reward( (string) $p['reward'] ) : (int) $p['points'] > 0;
	}

	/** Why a campaign cannot give anything yet, or '' when it can. */
	public static function problem( array $c ): string {
		if ( ! $c['prizes'] ) { return 'Add a prize.';
		}
		foreach ( $c['prizes'] as $i => $p ) {
			if ( ! self::prize_ok( $p ) ) { return sprintf( 'Prize %d is a reward that is missing or switched off.', $i + 1 );
			}
		}
		return '';
	}

	/** What a prize is called on screen and in email. */
	public static function prize_label( array $p ): string {
		if ( 'reward' === $p['type'] ) {
			$r = self::reward( (string) $p['reward'] );
			return $r ? (string) $r['label'] : '';
		}
		$n = (int) $p['points'];
		return $n . ' ' . strtolower( RewardsService::point_label( $n ) );
	}

	/** The prize this customer gets for their n-th award from a campaign (1-based). The last prize repeats. */
	public static function prize_for( array $c, int $nth ): array {
		$i = max( 1, min( $nth, count( $c['prizes'] ) ) ) - 1;
		return $c['prizes'][ $i ];
	}

	/** Ready-made starting points. Added switched off, so nothing is given until the owner has looked and turned it on. */
	public static function examples(): array {
		return array(
			'welcome_card' => array(
				'label' => 'Welcome gift: a scratch card when a customer creates an account',
				'c'     => array( 'name' => 'Welcome card', 'trigger' => 'welcome', 'delivery' => 'card', 'card_days' => 30, 'max_per_customer' => 1, 'prizes' => array( array( 'type' => 'points', 'points' => 50 ) ) ),
			),
			'every_visit_card' => array(
				'label' => 'Thank-you card after every paid visit',
				'c'     => array( 'name' => 'Thank-you card', 'trigger' => 'visit', 'from_visit' => 1, 'every' => 1, 'delivery' => 'card', 'card_days' => 30, 'prizes' => array( array( 'type' => 'points', 'points' => 20 ) ) ),
			),
			'third_visit' => array(
				'label' => 'Surprise on the 3rd visit',
				'c'     => array( 'name' => '3rd visit surprise', 'trigger' => 'visit', 'from_visit' => 3, 'every' => 0, 'delivery' => 'card', 'card_days' => 45, 'prizes' => array( array( 'type' => 'points', 'points' => 100 ) ) ),
			),
			'every_fifth' => array(
				'label' => 'Bigger and bigger: a card on every 5th visit (prize grows)',
				'c'     => array( 'name' => 'Loyalty ladder', 'trigger' => 'visit', 'from_visit' => 5, 'every' => 5, 'delivery' => 'card', 'card_days' => 45, 'prizes' => array( array( 'type' => 'points', 'points' => 50 ), array( 'type' => 'points', 'points' => 100 ), array( 'type' => 'points', 'points' => 200 ) ) ),
			),
			'feedback_thanks' => array(
				'label' => 'Thank customers for sharing feedback (whatever they say)',
				'c'     => array( 'name' => 'Thanks for your feedback', 'trigger' => 'feedback', 'delivery' => 'instant', 'max_per_customer' => 1, 'prizes' => array( array( 'type' => 'points', 'points' => 25 ) ) ),
			),
		);
	}
}
