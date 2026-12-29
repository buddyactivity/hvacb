<?php
namespace HVACB\Loyalty;

use HVACB\Commerce\Money;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\GrowthEventRepository;
use HVACB\Growth\RewardsService;
use HVACB\Notifications\RewardCardEmail;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign awards. When a campaign's trigger happens, the customer gets one award whose prize was decided by the
 * campaign's rules at that moment (so: guaranteed, never chance). It is either given at once or held as a scratch
 * card; scratching only reveals it. Revealing twice never pays twice. An unopened card that passes its date, or whose
 * visit is refunded or cancelled, pays nothing.
 */
final class ScratchService {
	const REF_CARD    = 'hvacb_scratch';
	const REF_INSTANT = 'hvacb_campaign';

	/** Always protect previously earned cards, even when earning is switched off. */
	public static function register_refund_checks(): void {
		// Always on: a gift the business promised opens at its deadline even if campaigns are paused.
		add_action( self::RELEASE_HOOK, array( __CLASS__, 'run_release' ) );
		add_action( 'hvacb_order_refunded', array( __CLASS__, 'on_reward_source_refunded' ), 45, 3 );
		add_action( 'hvacb_booking_cancelled', array( __CLASS__, 'on_reward_source_cancelled' ), 45, 1 );
	}

	public static function register(): void {
		// Qualifying visits are independent of points: punch-card programs award no booking points.
		add_action( 'hvacb_order_settled', array( __CLASS__, 'on_order_settled' ), 30, 1 );
		add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_booking_completed' ), 30, 1 );
		// Also retry when a previously unlinked customer's points are posted later.
		add_action( 'hvacb_points_posted', array( __CLASS__, 'on_points_posted' ), 30, 5 );
		add_action( 'hvacb_customer_feedback_submitted', array( __CLASS__, 'on_feedback' ), 40, 1 );
		add_action( 'bit_crm/client_portal_access_granted', array( __CLASS__, 'on_welcome' ), 40, 2 );
	}


	/**
	 * Deliver one already-earned voucher as a scratch card. This is a delivery
	 * choice for its original unified rule, NOT another campaign award.
	 * The rule's monetary terms are snapshotted when the card is issued.
	 */
	public static function issue_for_entitlement( int $contact_id, int $user_id, int $booking_id, string $reward_key, string $event_key, array $rule ): bool {
		if ( $contact_id < 1 || $user_id < 1 || $booking_id < 1 ||
			'' === $event_key || 'scratch' !== ( $rule['delivery'] ?? '' ) ) { return false;
		}
		$reward = null;
		foreach ( (array) RewardsService::configuration()['rewards'] as $candidate ) {
			if ( $reward_key === (string) ( $candidate['id'] ?? '' ) && ! empty( $candidate['active'] ) ) {
				$reward = $candidate;
				break;
			}
		}
		if ( ! $reward ) { return false;
		}
		ScratchSchema::ensure();
		global $wpdb;
		$table = ScratchSchema::table();
		$card_key = 'earned_' . hash( 'sha256', $event_key );
		$exists = $wpdb->get_row( $wpdb->prepare( "SELECT id,wp_user_id,booking_id,prize_reward FROM {$table} WHERE card_key=%s", $card_key ), ARRAY_A );
		if ( $exists ) { return (int) $exists['wp_user_id'] === $user_id &&
			(int) $exists['booking_id'] === $booking_id && (string) $exists['prize_reward'] === $reward_key;
		}
		$now = self::now();
		$expires = gmdate( 'Y-m-d H:i:s', time() + max( 1, min( 365, (int) ( $rule['scratch_days'] ?? 30 ) ) ) * DAY_IN_SECONDS );
		$saved = $wpdb->insert( $table, array(
			'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
			'card_key' => $card_key, 'campaign_id' => (string) $rule['id'],
			'campaign_name' => (string) $rule['name'], 'delivery' => 'card',
			'source_type' => 'booking', 'source_id' => $booking_id, 'booking_id' => $booking_id,
			'customer_id' => $contact_id, 'wp_user_id' => $user_id, 'status' => 'issued',
			'prize_type' => 'reward', 'prize_points' => 0, 'prize_reward' => $reward_key,
			'prize_label' => (string) ( $reward['label'] ?? $rule['name'] ),
			'prize_snapshot' => wp_json_encode( $reward ),
			'issued_at' => $now, 'expires_at' => $expires, 'updated_at' => $now,
		) );
		if ( ! $saved ) {
			$race = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE card_key=%s", $card_key ) );
			return (int) $race > 0;
		}
		$id = (int) $wpdb->insert_id;
		do_action( 'hvacb_scratch_card_issued', $id, $user_id, $booking_id );
		RewardCardEmail::send( $user_id, array( 'name' => (string) $rule['name'], 'expires' => wp_date( 'j M Y', strtotime( $expires . ' UTC' ) ) ) );
		return true;
	}


	/** On refund, unclaimed cards and unused issued vouchers must never survive. */
	public static function on_reward_source_refunded( $booking_id, $amount = 0, $full = false ): void {
		if ( (int) $booking_id < 1 || (int) $amount < 1 ) { return;
		}
		self::reconcile_source_loss( (int) $booking_id );
	}

	public static function on_reward_source_cancelled( $booking ): void {
		if ( ! is_array( $booking ) ) { return;
		}
		self::reconcile_source_loss( (int) ( $booking['id'] ?? 0 ) );
	}

	private static function reconcile_source_loss( int $booking_id ): void {
		if ( $booking_id < 1 ) { return;
		}
		ScratchSchema::ensure();
		global $wpdb;
		$table = ScratchSchema::table();
		$cards = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,status,card_key FROM {$table} WHERE booking_id=%d AND LEFT(card_key,7)='earned_' AND status IN ('issued','revealed')",
			$booking_id
		), ARRAY_A );
		$store = new \HVACB\Growth\RedemptionStore();
		foreach ( $cards as $card ) {
			$id = (int) $card['id'];
			if ( 'issued' === (string) $card['status'] ) {
				self::move( $id, 'issued', 'void' );
				continue;
			}
			$voucher = $store->find_by_key( 'scratch_' . $id );
			if ( $voucher && 'issued' === (string) $voucher['status'] ) {
				if ( $store->transition( $voucher['id'], \HVACB\Growth\RedemptionState::ISSUED, \HVACB\Growth\RedemptionState::VOID ) ) {
					self::move( $id, 'revealed', 'void' );
				}
			} else {
				// A voucher already applied or consumed cannot be silently recovered.
				do_action( 'hvacb_needs_decision', $booking_id, 'scratch_reward_refund_requires_review' );
			}
		}
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	// ---- triggers -------------------------------------------------------------------------------------------------

	/** Order settlement may happen before or after completion; both paths converge here. */
	public static function on_order_settled( $settled ): void {
		if ( ! is_array( $settled ) ) { return;
		}
		self::award_qualified_visit( (int) ( $settled['booking_id'] ?? 0 ) );
	}

	public static function on_booking_completed( $booking ): void {
		if ( ! is_array( $booking ) ) { return;
		}
		self::award_qualified_visit( (int) ( $booking['id'] ?? 0 ) );
	}

	/** A delayed points post is a retry signal, never the proof of a qualifying visit. */
	public static function on_points_posted( $user_id, $points = 0, $type = '', $booking_id = 0, $event_id = 0 ): void {
		if ( 'booking_completed' === (string) $type && (int) $booking_id > 0 && (int) $user_id > 0 ) {
			self::award_qualified_visit( (int) $booking_id );
		}
	}

	/** Verify the native booking/order first; issue one card per campaign and booking. */
	private static function award_qualified_visit( int $booking_id ): void {
		if ( $booking_id < 1 || ! RewardsService::enabled() ) { return;
		}
		$campaigns = CampaignStore::running( 'visit' );
		if ( ! $campaigns ) { return;
		}
		$booking = ( new \HVACB\Booking\BookingRepository() )->find( $booking_id );
		if ( ! $booking || ! empty( $booking['is_test'] ) || 'completed' !== (string) ( $booking['fulfilment_status'] ?? '' )
			|| empty( $booking['completed_at'] ) || (int) ( $booking['paid_minor'] ?? 0 ) < 1 ) { return;
		}
		if ( 'eligible' !== self::booking_state( $booking_id ) ) { return;
		}
		$email = sanitize_email( (string) ( $booking['customer_email'] ?? '' ) );
		$user_id = $email ? (int) ( new CustomerDirectory() )->user_id_for_email( $email ) : 0;
		if ( $user_id < 1 ) { return; // Never award to another customer; awaiting a linked account.
		}
		$visits = self::visits( $user_id, $booking_id );
		if ( $visits < 1 ) { return;
		}
		foreach ( $campaigns as $campaign ) {
			if ( self::visit_matches( $campaign, $visits ) ) {
				self::award( $campaign, $user_id, 'booking', $booking_id, $booking_id, (int) $booking['paid_minor'] );
			}
		}
	}

	public static function on_feedback( $user_id ): void {
		foreach ( CampaignStore::running( 'feedback' ) as $c ) {
			self::award( $c, (int) $user_id, 'feedback', (int) $user_id );
		}
	}

	public static function on_welcome( $contact, $email = '' ): void {
		$email = $email ?: ( is_object( $contact ) && isset( $contact->email ) ? (string) $contact->email : '' );
		$uid   = $email ? (int) ( new CustomerDirectory() )->user_id_for_email( $email ) : 0;
		if ( $uid < 1 ) { return;
		}
		foreach ( CampaignStore::running( 'welcome' ) as $c ) {
			self::award( $c, $uid, 'welcome', $uid );
		}
	}

	/** Whether the n-th visit is one this campaign rewards: the first one at "from", then every "every" visits (0 = only at "from"). */
	public static function visit_matches( array $c, int $visits ): bool {
		$from = (int) $c['from_visit'];
		$every = (int) $c['every'];
		if ( $visits < $from ) { return false;
		}
		return 0 === $every ? $visits === $from : 0 === ( $visits - $from ) % $every;
	}

	/** This customer's completed, paid visits including this one. */
	private static function visits( int $user_id, int $booking_id ): int {
		$u = get_userdata( $user_id );
		if ( ! $u ) { return 0;
		}
		global $wpdb;
		$p = $wpdb->prefix;
		$n = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$p}hvacb_order_links l JOIN {$p}hvacb_bookings b ON b.id = l.booking_id
			 WHERE l.paid_event_fired = 1 AND b.customer_email = %s AND b.is_test = 0 AND b.fulfilment_status = 'completed' AND b.paid_minor > 0 AND b.id <> %d", $u->user_email, $booking_id ) );
		return $n + 1;
	}

	// ---- awarding -------------------------------------------------------------------------------------------------

	/** @return int the award id, or 0 when none is due. Safe to call twice for the same event. */
	public static function award( array $c, int $user_id, string $source_type, int $source_id, int $booking_id = 0, int $paid_minor = 0 ): int {
		if ( ! RewardsService::enabled() || $user_id < 1 || $source_id < 1 ) { return 0;
		}
		ScratchSchema::ensure();
		try {
			return (int) call_user_func( CustomerLock::runner(), $user_id, function () use ( $c, $user_id, $source_type, $source_id, $booking_id, $paid_minor ) {
				return self::award_locked( $c, $user_id, $source_type, $source_id, $booking_id, $paid_minor );
			} );
		} catch ( \RuntimeException $e ) {
			return 0;
		}
	}

	private static function award_locked( array $c, int $user_id, string $source_type, int $source_id, int $booking_id, int $paid_minor ): int {
		global $wpdb;
		$t   = ScratchSchema::table();
		$biz = absint( get_option( 'hvacb_business_id', 1 ) );
		$key = $c['id'] . '_' . $source_type . '_' . $source_id;
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE card_key = %s", $key ) ) ) { return 0; // one award per event, ever
		}

		if ( $c['min_amount'] > 0 && $paid_minor > 0 && $paid_minor < Money::to_minor( (string) $c['min_amount'], Currency::decimals() ) ) { return 0;
		}

		$prior = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE business_id = %d AND campaign_id = %s AND wp_user_id = %d AND status <> 'void'", $biz, $c['id'], $user_id ) );
		if ( $c['max_per_customer'] > 0 && $prior >= $c['max_per_customer'] ) { return 0;
		}
		if ( $c['total_cap'] > 0 && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE business_id = %d AND campaign_id = %s AND status <> 'void'", $biz, $c['id'] ) ) >= $c['total_cap'] ) { return 0;
		}
		if ( $c['min_gap_days'] > 0 && $prior > 0 ) {
			$last = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(issued_at) FROM {$t} WHERE business_id = %d AND campaign_id = %s AND wp_user_id = %d AND status <> 'void'", $biz, $c['id'], $user_id ) );
			if ( '' !== $last && strtotime( $last . ' UTC' ) > time() - $c['min_gap_days'] * DAY_IN_SECONDS ) { return 0;
			}
		}

		$prize = CampaignStore::prize_for( $c, $prior + 1 );
		if ( ! CampaignStore::prize_ok( $prize ) ) { return 0;
		}

		$card    = 'card' === $c['delivery'];
		$now     = self::now();
		$expires = gmdate( 'Y-m-d H:i:s', time() + ( $card ? (int) $c['card_days'] : 1 ) * DAY_IN_SECONDS );
		$ok = $wpdb->insert( $t, array(
			'business_id' => $biz, 'card_key' => $key, 'campaign_id' => $c['id'], 'campaign_name' => $c['name'], 'delivery' => $card ? 'card' : 'instant',
			'source_type' => $source_type, 'source_id' => $source_id,
			'customer_id' => (int) ( new CustomerDirectory() )->contact_id_for_user( $user_id ),
			'wp_user_id'  => $user_id, 'booking_id' => $booking_id, 'status' => 'issued',
			'prize_type'  => $prize['type'], 'prize_points' => (int) $prize['points'], 'prize_reward' => (string) $prize['reward'],
			'prize_label' => CampaignStore::prize_label( $prize ),
			'issued_at'   => $now, 'expires_at' => $expires, 'updated_at' => $now,
		) );
		$id = $ok ? (int) $wpdb->insert_id : 0;
		if ( ! $id ) { return 0;
		}
		do_action( 'hvacb_scratch_card_issued', $id, $user_id, $booking_id );
		if ( $card ) {
			RewardCardEmail::send( $user_id, array( 'name' => $c['name'], 'expires' => wp_date( 'j M Y', strtotime( $expires . ' UTC' ) ) ) );
		} else {
			self::reveal_locked( $id, $user_id ); // given at once; a failed payment leaves it issued and the daily check tries again
		}
		return $id;
	}

	// ---- gifts from the business ----------------------------------------------------------------------------------

	const RELEASE_HOOK = 'hvacb_gift_release';

	/** The scratch card made for one gift, found by the gift's own key. */
	public static function manual_card( string $grant_key ): ?array {
		ScratchSchema::ensure();
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ScratchSchema::table() . ' WHERE card_key = %s', 'gift_' . $grant_key ), ARRAY_A ) ?: null;
	}

	/**
	 * Create the scratch card for one gift. The prize is frozen on the card now and only paid when it is opened.
	 * Calling again for the same gift creates nothing new. Caller holds the customer's lock.
	 *
	 * @param array $prize type (points|reward), points, reward (id), label, snapshot (frozen reward, optional).
	 */
	public static function issue_manual( string $grant_key, int $grant_id, int $contact_id, int $user_id, array $prize, int $reveal_days, string $name ): int {
		if ( $grant_id < 1 || $contact_id < 1 || $user_id < 1 || $reveal_days < 1 ) { return 0;
		}
		$existing = self::manual_card( $grant_key );
		if ( $existing ) { return (int) $existing['id'];
		}
		global $wpdb;
		$now     = self::now();
		$expires = gmdate( 'Y-m-d H:i:s', time() + min( 365, $reveal_days ) * DAY_IN_SECONDS );
		$ok = $wpdb->insert( ScratchSchema::table(), array(
			'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ), 'card_key' => 'gift_' . $grant_key,
			'campaign_id' => '', 'campaign_name' => $name, 'delivery' => 'card',
			'source_type' => 'manual', 'source_id' => $grant_id, 'booking_id' => 0,
			'customer_id' => $contact_id, 'wp_user_id' => $user_id, 'status' => 'issued',
			'prize_type'  => 'points' === $prize['type'] ? 'points' : 'reward', 'prize_points' => (int) ( $prize['points'] ?? 0 ),
			'prize_reward' => (string) ( $prize['reward'] ?? '' ), 'prize_label' => (string) $prize['label'],
			'prize_snapshot' => isset( $prize['snapshot'] ) ? wp_json_encode( $prize['snapshot'] ) : null,
			'issued_at' => $now, 'expires_at' => $expires, 'updated_at' => $now,
		) );
		if ( ! $ok ) {
			$race = self::manual_card( $grant_key );
			return $race ? (int) $race['id'] : 0;
		}
		$id = (int) $wpdb->insert_id;
		do_action( 'hvacb_scratch_card_issued', $id, $user_id, 0 );
		self::schedule_release();
		return $id;
	}

	/** One one-time event for the earliest deadline. No recurring job: an idle site pays nothing. */
	public static function schedule_release( int $not_before = 0 ): void {
		global $wpdb;
		$next = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT MIN(expires_at) FROM ' . ScratchSchema::table() . " WHERE source_type = 'manual' AND status IN ('issued','revealing') AND expires_at > %s",
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) // a card that keeps failing for a week is left for the owner to see
		) );
		if ( '' === $next ) { return;
		}
		$at = max( (int) strtotime( $next . ' UTC' ) + 5, time() + 60, $not_before );
		$cur = wp_next_scheduled( self::RELEASE_HOOK );
		if ( $cur && $cur <= $at ) { return;
		}
		if ( $cur ) {
			wp_unschedule_event( $cur, self::RELEASE_HOOK );
		}
		wp_schedule_single_event( $at, self::RELEASE_HOOK );
	}

	/** Scheduled entry point: open, by themselves, the gift cards whose deadline has passed. */
	public static function run_release(): void {
		ScratchSchema::ensure();
		global $wpdb;
		$t    = ScratchSchema::table();
		$stale = gmdate( 'Y-m-d H:i:s', time() - 600 );
		// A card left mid-opening by a crashed request: opening is repeat-safe, so put it back.
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'issued', updated_at = %s WHERE source_type = 'manual' AND status = 'revealing' AND updated_at < %s", self::now(), $stale ) );
		$due = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id, wp_user_id FROM {$t} WHERE source_type = 'manual' AND status = 'issued' AND expires_at <= %s ORDER BY id ASC LIMIT 20",
			self::now()
		), ARRAY_A );
		$failed = false;
		foreach ( $due as $row ) {
			$res = self::reveal( (int) $row['wp_user_id'], (int) $row['id'] );
			if ( empty( $res['ok'] ) ) {
				$failed = true;
			}
		}
		self::schedule_release( $failed || count( $due ) >= 20 ? time() + 900 : 0 );
	}

	/** Whether scratch cards mean anything on this site now: something can still give one, or one is waiting to be opened. */
	public static function in_use(): bool {
		foreach ( UnifiedRuleStore::all() as $r ) {
			if ( ! empty( $r['active'] ) && empty( $r['archived'] ) && 'scratch' === ( $r['delivery'] ?? '' ) ) { return true;
			}
		}
		foreach ( array_keys( CampaignStore::TRIGGERS ) as $trigger ) {
			foreach ( CampaignStore::running( $trigger ) as $c ) {
				if ( 'card' === $c['delivery'] ) { return true;
				}
			}
		}
		ScratchSchema::ensure();
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . ScratchSchema::table() . " WHERE delivery = 'card' AND status = 'issued' AND (source_type = 'manual' OR expires_at > %s) LIMIT 1", self::now() ) );
	}

	// ---- reading --------------------------------------------------------------------------------------------------

	private static function find( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ScratchSchema::table() . ' WHERE id = %d', $id ), ARRAY_A ) ?: null;
	}

	private static function move( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$n = $wpdb->update( ScratchSchema::table(), array_merge( $extra, array( 'status' => $to, 'updated_at' => self::now() ) ), array( 'id' => $id, 'status' => $from ) );
		return 1 === (int) $n;
	}

	/** Reuse native order integrity even when a points-free program has no growth-event row. */
	private static function booking_state( int $booking_id ): string {
		if ( $booking_id < 1 ) { return 'hold';
		}
		$repo = new \HVACB\Booking\BookingRepository();
		$booking = $repo->find( $booking_id );
		if ( ! $booking || ! empty( $booking['is_test'] )
			|| 'completed' !== (string) ( $booking['fulfilment_status'] ?? '' )
			|| empty( $booking['completed_at'] ) || (int) ( $booking['paid_minor'] ?? 0 ) < 1 ) { return 'hold';
		}
		$link = $repo->order_link( $booking_id );
		if ( (int) ( $link['paid_event_fired'] ?? 0 ) !== 1 || (int) ( $link['order_id'] ?? 0 ) < 1 ) { return 'hold';
		}
		$event = ( new GrowthEventRepository() )->find_by_key( 'booking_completed_' . $booking_id );
		if ( ! $event ) {
			$event = array(
				'event_type' => 'booking_milestone',
				'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
				'source_id' => $booking_id,
				'data' => wp_json_encode( array( 'order_id' => (int) $link['order_id'] ) ),
			);
		}
		return BookingPointIntegrity::pending_state( $event );
	}

	/** A refunded or cancelled visit cannot release a scratch prize. */
	private static function visit_state( array $card ): string {
		if ( 'booking' !== (string) $card['source_type'] ) { return 'eligible';
		}
		return self::booking_state( (int) $card['booking_id'] );
	}

	/** Bring one card's status up to date: an unopened card past its date, or on a refunded visit, is closed. */
	private static function settle( array $card ): array {
		if ( 'issued' !== $card['status'] ) { return $card;
		}
		$to = null;
		// A card the business gave on purpose is never lost to a deadline: at the deadline it opens by itself.
		if ( 'manual' !== (string) $card['source_type'] && strtotime( $card['expires_at'] . ' UTC' ) < time() ) { $to = 'expired';
		} else {
			$state = self::visit_state( $card );
			if ( in_array( $state, array( 'refund', 'refund_partial', 'cancelled' ), true ) ) { $to = 'void';
			}
		}
		if ( $to && self::move( (int) $card['id'], 'issued', $to ) ) { $card['status'] = $to;
		}
		return $card;
	}

	/** A customer's scratch cards as shown on screen. The prize is only included once it has been revealed. */
	public static function for_user( int $user_id, int $limit = 20 ): array {
		if ( $user_id < 1 ) { return array();
		}
		ScratchSchema::ensure();
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ScratchSchema::table() . " WHERE wp_user_id = %d AND delivery = 'card' ORDER BY id DESC LIMIT %d", $user_id, $limit ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $card ) {
			$card = self::settle( $card );
			if ( in_array( $card['status'], array( 'void', 'revealing' ), true ) ) { continue;
			}
			$out[] = self::view( $card );
		}
		return $out;
	}

	private static function view( array $card ): array {
		$shown = 'revealed' === $card['status'];
		return array(
			'id' => (int) $card['id'], 'status' => (string) $card['status'], 'name' => '' !== (string) $card['campaign_name'] ? (string) $card['campaign_name'] : 'Scratch card',
			'expires_at' => (string) $card['expires_at'], 'revealed_at' => (string) ( $card['revealed_at'] ?? '' ),
			'prize' => $shown ? (string) $card['prize_label'] : '',
		);
	}

	// ---- revealing ------------------------------------------------------------------------------------------------

	/**
	 * Reveal a card and give its prize, once. Calling it again returns the same card without paying again.
	 *
	 * @return array{ok:bool,error?:string,card?:array}
	 */
	public static function reveal( int $user_id, int $card_id ): array {
		ScratchSchema::ensure();
		$card = self::find( $card_id );
		if ( ! $card || (int) $card['wp_user_id'] !== $user_id || $user_id < 1 || 'card' !== (string) $card['delivery'] ) { return array( 'ok' => false, 'error' => 'not_found' );
		}
		try {
			return call_user_func( CustomerLock::runner(), $user_id, function () use ( $user_id, $card_id ) {
				return self::reveal_locked( $card_id, $user_id );
			} );
		} catch ( \RuntimeException $e ) {
			return array( 'ok' => false, 'error' => 'busy' );
		}
	}

	/** Caller holds the customer's lock. */
	private static function reveal_locked( int $card_id, int $user_id ): array {
		$card = self::find( $card_id );
		if ( ! $card || (int) $card['wp_user_id'] !== $user_id ) { return array( 'ok' => false, 'error' => 'not_found' );
		}
		if ( 'revealed' === $card['status'] ) { return array( 'ok' => true, 'card' => self::view( $card ) );
		}
		$card = self::settle( $card );
		if ( 'expired' === $card['status'] ) { return array( 'ok' => false, 'error' => 'expired' );
		}
		if ( 'void' === $card['status'] ) { return array( 'ok' => false, 'error' => 'void' );
		}
		if ( 'issued' !== $card['status'] ) { return array( 'ok' => false, 'error' => 'busy' );
		}
		// A temporarily unreadable or unsettled native order must not release a prize.
		if ( 'eligible' !== self::visit_state( $card ) ) { return array( 'ok' => false, 'error' => 'unavailable' );
		}
		if ( ! self::move( $card_id, 'issued', 'revealing' ) ) { return array( 'ok' => false, 'error' => 'busy' );
		}

		$ref = self::give( $card, $user_id );
		if ( '' === $ref ) {
			self::move( $card_id, 'revealing', 'issued' ); // nothing was given: it can be tried again
			return array( 'ok' => false, 'error' => 'unavailable' );
		}
		self::move( $card_id, 'revealing', 'revealed', array( 'revealed_at' => self::now(), 'result_ref' => $ref ) );
		do_action( 'hvacb_scratch_card_revealed', $card_id, $user_id );
		return array( 'ok' => true, 'card' => self::view( self::find( $card_id ) ) );
	}

	/** Pay the frozen prize. Returns a reference to what was given (empty when nothing was). Caller holds the customer lock. */
	private static function give( array $card, int $user_id ): string {
		$id = (int) $card['id'];
		if ( 'reward' === $card['prize_type'] ) {
			$store = new \HVACB\Growth\RedemptionStore();
			$key   = 'scratch_' . $id;
			if ( ! $store->find_by_key( $key ) ) {
				$snapshot = json_decode( (string) ( $card['prize_snapshot'] ?? '' ), true );
				$available = is_array( $snapshot ) && (string) ( $snapshot['id'] ?? '' ) === (string) $card['prize_reward']
					? array( $snapshot ) : (array) RewardsService::configuration()['rewards'];
				Services::issuer()->grant( (int) $card['customer_id'], $user_id, $available, (string) $card['prize_reward'], $key );
			}
			$row = $store->find_by_key( $key );
			return $row ? 'redemption_' . (int) $row['id'] : '';
		}
		$points = (int) $card['prize_points'];
		if ( $points < 1 ) { return '';
		}
		$ref    = 'card' === $card['delivery'] ? self::REF_CARD : self::REF_INSTANT;
		$ledger = Services::ledger();
		if ( ! $ledger->has_entry( $user_id, $ref, $id ) ) {
			$note = '' !== (string) $card['campaign_name'] ? (string) $card['campaign_name'] : 'Reward';
			if ( ! $ledger->add( $user_id, $points, $ref, $id, $note ) || ! $ledger->has_entry( $user_id, $ref, $id ) ) { return '';
			}
		}
		return 'points_' . $points;
	}
}
