<?php
/**
 * Challenges: the background engine. It records order evidence from payment events, creates and advances rounds,
 * freezes entries and winners, and hands each frozen winner to the gift system.
 *
 * Everything is off until the owner enables Challenges and activates one. While off, the order-event callbacks
 * return on a single option read, so a business that never uses Challenges pays nothing. Work is a one-time cron
 * event that re-schedules itself only while something is waiting; there is no always-on job.
 *
 * Lock order: a round's finalizing lease (a conditional UPDATE, nothing held) is taken first; the customer lock
 * is taken later, inside the gift system, and never while a round lease is being written. No mail is sent here.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Core\AuditLog;
use HVACB\Identity\PortalCustomer;
use HVACB\Loyalty\RewardGrantPolicy;
use HVACB\Loyalty\RewardGrantSettings;
use HVACB\Loyalty\Services;
use HVACB\Plans\EntitlementStore;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class ChallengeEngine {
	const TICK       = 'hvacb_challenge_tick';
	const MAX_ORDERS = 20000;
	const MAX_ROUNDS = 10;

	public static function enabled(): bool {
		return '1' === (string) get_option( 'hvacb_challenges_enabled', '0' );
	}

	/** True once any challenge has been activated. A cheap guard for the order-event callbacks. */
	public static function live(): bool {
		return self::enabled() && '1' === (string) get_option( 'hvacb_challenges_live', '0' );
	}

	/* ------------------------------------------------------------ order evidence */

	/** Booking events that can change an order's standing. Accepts the booking row or its id. */
	public static function on_booking( $arg = null ): void {
		if ( ! self::live() ) {
			return;
		}
		$id = is_array( $arg ) ? (int) ( $arg['booking_id'] ?? $arg['id'] ?? 0 ) : (int) $arg;
		self::guarded( static function () use ( $id ) { self::record_booking( $id, null ); } );
	}

	public static function on_refund( $booking_id = 0, $refunded = 0, $full = false ): void {
		if ( ! self::live() ) {
			return;
		}
		$id  = (int) $booking_id;
		$ref = (int) $refunded;
		self::guarded( static function () use ( $id, $ref ) { self::record_booking( $id, $ref ); } );
	}

	/** An evidence problem must never break a payment, a completion or a refund. */
	private static function guarded( callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			AuditLog::record( 'challenge_record_failed', 'Challenges could not record an order. The order itself is unaffected.', array( 'error' => substr( $e->getMessage(), 0, 120 ) ) );
		}
	}

	/** Record one booking's order in every round whose intake window contains its creation time. */
	public static function record_booking( int $booking_id, ?int $refunded ): void {
		if ( $booking_id < 1 ) {
			return;
		}
		$store = new ChallengeStore();
		// A round is created by the background job, which on shared hosting can run late. Make sure today's round
		// exists first, so an order placed just after midnight is never lost.
		foreach ( $store->challenges( array( 'active' ), 20 ) as $ch ) {
			self::ensure_rounds( $store, $ch, time() );
		}
		$rounds = $store->rounds_in( array( RoundState::SCHEDULED, RoundState::OPEN, RoundState::GRACE ), 50 );
		if ( ! $rounds ) {
			return;
		}
		$b    = ( new BookingRepository() )->find( $booking_id );
		$link = $b ? ( new OrderLinkStore() )->primary_by_booking_id( $booking_id ) : null;
		$oid  = $link ? (int) $link['order_id'] : 0;
		if ( ! $b || $oid < 1 ) {
			return; // no native order, so nothing a challenge can count
		}
		$created = (int) strtotime( (string) $b['created_at'] . ' UTC' );
		$now     = time();
		foreach ( $rounds as $r ) {
			$snap   = json_decode( (string) $r['snapshot'], true );
			$window = array( 'start_ts' => (int) strtotime( $r['start_utc'] . ' UTC' ), 'end_ts' => (int) strtotime( $r['end_utc'] . ' UTC' ), 'cutoff_ts' => (int) strtotime( $r['cutoff_utc'] . ' UTC' ) );
			if ( ! is_array( $snap ) || $now >= $window['cutoff_ts'] || ! ChallengeSchedule::in_intake( $created, $window ) || $created < (int) ( $snap['activated_ts'] ?? PHP_INT_MAX ) ) {
				continue; // outside this round, or placed before the challenge was switched on: never counted
			}
			$have    = $store->order( (int) $r['id'], $oid );
			$total   = (int) $b['total_minor'];
			$paid    = (int) $b['paid_minor'];
			$state   = (string) $b['payment_state'];
			$settled = in_array( $state, array( 'paid', 'part_refunded', 'refunded' ), true ) && $total > 0 && $paid >= $total;
			$set_ts  = $have && ! empty( $have['settled_utc'] ) ? (int) strtotime( $have['settled_utc'] . ' UTC' ) : ( $settled ? $now : 0 );
			$done_ts = 'completed' === (string) $b['fulfilment_status'] && ! empty( $b['completed_at'] ) ? (int) strtotime( (string) $b['completed_at'] . ' UTC' ) : 0;
			$refund  = null !== $refunded ? $refunded : ( $have ? (int) $have['refunded_minor'] : ( 'refunded' === $state ? $paid : 0 ) );
			$status  = ! empty( $b['cancelled_at'] ) ? 'cancelled' : ( ! empty( $b['no_show_at'] ) ? 'no_show' : (string) $b['status'] );
			$contact = (int) ( $b['crm_contact_id'] ?? 0 );
			if ( $contact < 1 ) {
				$portal  = PortalCustomer::for_email( (string) $b['customer_email'] );
				$contact = $portal ? (int) $portal['contact_id'] : 0;
			}
			$facts = array(
				'created_ts' => $created, 'is_test' => ! empty( $b['is_test'] ), 'is_enquiry' => ! empty( $b['is_enquiry'] ), 'status' => $status,
				'fulfilment' => (string) $b['fulfilment_status'], 'payment_state' => $settled ? 'paid' : ( 'partial' === $state ? 'part_paid' : $state ),
				'completed_ts' => $done_ts, 'settled_ts' => $set_ts > 0 ? $set_ts : null, 'total_minor' => $total, 'paid_minor' => $paid,
				'tax_minor' => (int) $b['tax_minor'], 'refunded_minor' => $refund,
				'is_plan' => (int) ( $b['entitlement_units'] ?? 0 ) > 0 || EntitlementStore::has_source_grant( $booking_id ), 'is_renewal' => false, 'is_standalone' => false,
			);
			$v = ChallengeEligibility::evaluate( $facts, array( 'round' => $window, 'min_spend_minor' => (int) ( $snap['rule']['min_spend_minor'] ?? 0 ), 'count_on' => (string) ( $snap['rule']['count_on'] ?? 'completed' ) ) );
			if ( 'qualified' === $v['verdict'] && $contact < 1 ) {
				$v = array( 'verdict' => 'review', 'reason' => 'no_customer', 'net_minor' => 0, 'qualified_ts' => 0 ); // never matched by name or phone
			}
			$store->save_order( (int) $r['id'], $oid, array(
				'booking_id' => $booking_id, 'contact_id' => $contact, 'created_utc' => gmdate( 'Y-m-d H:i:s', $created ),
				'completed_utc' => $done_ts > 0 ? gmdate( 'Y-m-d H:i:s', $done_ts ) : null, 'settled_utc' => $set_ts > 0 ? gmdate( 'Y-m-d H:i:s', $set_ts ) : null,
				'qualified_utc' => $v['qualified_ts'] > 0 ? gmdate( 'Y-m-d H:i:s', $v['qualified_ts'] ) : null,
				'verdict' => $v['verdict'], 'reason' => $v['reason'], 'net_minor' => $v['net_minor'], 'refunded_minor' => $refund,
			) );
		}
	}

	/* ------------------------------------------------------------ the tick */

	public static function schedule_tick( int $in_seconds = 60 ): void {
		$want = time() + max( 30, $in_seconds );
		$at   = wp_next_scheduled( self::TICK );
		if ( $at && $at <= $want ) {
			return; // one is already due sooner
		}
		if ( $at ) {
			wp_unschedule_event( $at, self::TICK ); // a later safety-net run must not delay a nearer boundary
		}
		wp_schedule_single_event( $want, self::TICK );
	}

	public static function tick(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$store = new ChallengeStore();
		$now   = time();
		foreach ( $store->challenges( array( 'active' ), 20 ) as $ch ) {
			self::ensure_rounds( $store, $ch, $now );
		}
		foreach ( $store->rounds_in( array( RoundState::SCHEDULED, RoundState::OPEN, RoundState::GRACE ), 50 ) as $r ) {
			self::advance( $store, $r, $now );
		}
		$done = 0;
		foreach ( $store->rounds_in( array( RoundState::FINALIZING ), 5 ) as $r ) {
			if ( $done++ < 2 ) {
				self::finalize( $store, $r );
			}
		}
		$grants = Services::grants();
		foreach ( $store->due_allocations( 20 ) as $a ) {
			$grants->allocate_challenge_reward( (int) $a['id'] );
		}
		$waiting = \HVACB\Notifications\ChallengeResultsMail::run_batch( $store, 25 );
		foreach ( $store->rounds_in( array( RoundState::FINALIZED ), 20 ) as $r ) {
			if ( ! $store->due_allocations_in_round( (int) $r['id'] ) ) {
				$store->transition_round( (int) $r['id'], RoundState::FINALIZED, RoundState::CLOSED );
			}
		}
		self::reschedule( $store, $now, $waiting );
	}

	private static function reschedule( ChallengeStore $store, int $now, int $waiting = 0 ): void {
		$open = $store->rounds_in( array( RoundState::SCHEDULED, RoundState::OPEN, RoundState::GRACE ), 1 );
		if ( ! $open && ! $store->any_active() && '1' === (string) get_option( 'hvacb_challenges_live', '0' ) ) {
			update_option( 'hvacb_challenges_live', '0', false ); // nothing left to record: order events go back to doing nothing
		}
		$busy = $waiting > 0 || $store->rounds_in( array( RoundState::FINALIZING ), 1 ) || $store->due_allocations( 1 );
		if ( $busy ) {
			self::schedule_tick( 300 );
			return;
		}
		$next = $now + 3600; // a safety net while anything is active, so a quiet cron never strands a round
		foreach ( $store->rounds_in( array( RoundState::SCHEDULED, RoundState::OPEN, RoundState::GRACE ), 50 ) as $r ) {
			foreach ( array( 'start_utc', 'end_utc', 'cutoff_utc' ) as $col ) {
				$ts = (int) strtotime( $r[ $col ] . ' UTC' );
				if ( $ts > $now && $ts < $next ) {
					$next = $ts + 5;
				}
			}
		}
		if ( $store->any_active() || $store->rounds_in( array( RoundState::SCHEDULED, RoundState::OPEN, RoundState::GRACE ), 1 ) ) {
			self::schedule_tick( max( 60, $next - $now ) );
		}
	}

	/** Create each round that has started, from the challenge's cursor, bounded per run. */
	private static function ensure_rounds( ChallengeStore $store, array $ch, int $now ): void {
		$cfg = json_decode( (string) $ch['config'], true );
		if ( ! is_array( $cfg ) || empty( $cfg['norm'] ) ) {
			return;
		}
		$n = $cfg['norm'];
		$latest = ChallengeSchedule::latest_started( $n['recurrence'], $n['timezone'], $n['anchor'], $now, $n['once_end'], (int) $n['grace_days'] );
		$from   = (int) ( $cfg['cursor'] ?? 0 );
		$made   = 0;
		for ( $i = $from; $i <= $latest && $made < self::MAX_ROUNDS; $i++, $made++ ) {
			$w = ChallengeSchedule::round( $n['recurrence'], $n['timezone'], $n['anchor'], $i, $n['once_end'], (int) $n['grace_days'] );
			if ( ! $w ) {
				break;
			}
			$late = $now >= $w['cutoff_ts']; // we are creating a round whose whole window is already over
			$id   = $store->create_round( (int) $ch['id'], $w['key'], (int) $ch['revision'], $w, self::snapshot( $ch, $cfg, $w ) );
			if ( $id > 0 && $late ) {
				$store->touch_round( $id, array( 'last_error' => 'missed_round' ) );
			}
			$cfg['cursor'] = $i + 1;
		}
		if ( (int) ( $cfg['cursor'] ?? 0 ) !== $from ) {
			$store->save_challenge( (int) $ch['id'], (string) $ch['name'], $cfg, false );
		}
	}

	/** Everything a round needs, frozen: later edits to the challenge or the reward list never change it. */
	private static function snapshot( array $ch, array $cfg, array $w ): array {
		$n     = $cfg['norm'];
		$cat   = array();
		$rows  = (array) ( \HVACB\Growth\RewardsService::configuration()['rewards'] ?? array() );
		foreach ( (array) $n['tiers'] as $t ) {
			if ( 'catalogue' === ( $t['prize']['kind'] ?? '' ) ) {
				foreach ( $rows as $row ) {
					if ( (string) ( $row['id'] ?? '' ) === (string) $t['prize']['reward_id'] ) {
						$cat[ (string) $row['id'] ] = $row;
					}
				}
			}
		}
		return array(
			'v' => 1, 'challenge_id' => (int) $ch['id'], 'name' => (string) $ch['name'], 'revision' => (int) $ch['revision'],
			'window' => $w, 'rule' => array( 'min_spend_minor' => (int) $n['min_spend_minor'], 'count_on' => (string) ( $n['count_on'] ?? 'completed' ) ), 'selection' => $cfg['selection'],
			'tiers' => $n['tiers'], 'catalogue' => $cat, 'currency' => Currency::code(), 'decimals' => Currency::decimals(),
			'valid_days' => (int) RewardGrantSettings::get()['valid_days'], 'terms' => (string) $n['terms'], 'show_names' => ! empty( $n['show_names'] ),
			'results_email' => (string) $n['results_email'], 'winner_email' => ! empty( $n['winner_email'] ),
			'activated_ts' => (int) strtotime( (string) $ch['activated_at'] . ' UTC' ), 'approved_by' => (int) $ch['activated_by'],
		);
	}

	private static function advance( ChallengeStore $store, array $r, int $now ): void {
		$w     = array( 'start_ts' => (int) strtotime( $r['start_utc'] . ' UTC' ), 'end_ts' => (int) strtotime( $r['end_utc'] . ' UTC' ), 'cutoff_ts' => (int) strtotime( $r['cutoff_utc'] . ' UTC' ) );
		$phase = ChallengeSchedule::phase( $w, $now );
		if ( 'missed_round' === (string) $r['last_error'] && RoundState::FINALIZING === $phase ) {
			$store->transition_round( (int) $r['id'], (string) $r['state'], RoundState::NEEDS_REVIEW ); // no evidence was collected for it
			return;
		}
		$from = (string) $r['state'];
		foreach ( RoundState::path( $from, $phase, $w['cutoff_ts'] <= $w['end_ts'] ) as $to ) {
			if ( ! $store->transition_round( (int) $r['id'], $from, $to ) ) {
				return; // another worker moved it
			}
			$from = $to;
		}
	}

	/* ------------------------------------------------------------ finalize */

	/** Freeze entries, choose winners once, and write the prize slots. Safe to run again after a crash. */
	public static function finalize( ChallengeStore $store, array $r ): void {
		$id = (int) $r['id'];
		if ( ! $store->claim_round( $id ) ) {
			return; // another worker holds the lease
		}
		$snap = json_decode( (string) $r['snapshot'], true );
		if ( ! is_array( $snap ) || hash( 'sha256', (string) $r['snapshot'] ) !== (string) $r['snapshot_digest'] ) {
			$store->transition_round( $id, RoundState::FINALIZING, RoundState::NEEDS_REVIEW, array( 'last_error' => 'snapshot_changed' ) );
			return;
		}
		$marks = (string) $r['last_error'];
		if ( $store->count_orders( $id, 'review' ) > 0 && false === strpos( $marks, 'accepted_review' ) ) {
			$store->transition_round( $id, RoundState::FINALIZING, RoundState::NEEDS_REVIEW, array( 'last_error' => 'orders_need_review' ) );
			return;
		}
		if ( $store->count_orders( $id, 'qualified' ) > self::MAX_ORDERS ) {
			$store->transition_round( $id, RoundState::FINALIZING, RoundState::NEEDS_REVIEW, array( 'last_error' => 'too_large' ) );
			return;
		}
		$spec = (array) $snap['selection'];
		$mode = (string) ( $spec['mode'] ?? '' );
		$by   = array();
		$after = 0;
		do {
			$page = $store->orders_page( $id, 'qualified', $after, 500 );
			foreach ( $page as $o ) {
				$by[ (int) $o['contact_id'] ][] = array( 'order_id' => (string) $o['order_id'], 'verdict' => 'qualified', 'net_minor' => (int) $o['net_minor'], 'qualified_ts' => (int) strtotime( $o['qualified_utc'] . ' UTC' ) );
				$after = (int) $o['id'];
			}
		} while ( 500 === count( $page ) );

		$entries = array();
		$secret  = wp_salt( 'auth' );
		foreach ( $by as $contact => $orders ) {
			if ( $contact < 1 ) {
				continue;
			}
			$e     = ChallengeEligibility::entry( $orders );
			$first = 'first_n' === $mode ? $e['first_ts']
				: ( 'ranked' === $mode ? ChallengeEligibility::reached_ts( $orders, $e['count'], 0 )
				: ChallengeEligibility::reached_ts( $orders, (int) ( $spec['threshold_count'] ?? 0 ), (int) ( $spec['threshold_spend_minor'] ?? 0 ) ) );
			$ref   = substr( hash_hmac( 'sha256', $id . ':' . $contact, $secret ), 0, 16 );
			$store->save_entry( $id, (int) $contact, $ref, $e['count'], $e['spend_minor'], $first );
			$entries[] = array( 'entry_id' => $ref, 'customer' => (string) $contact, 'count' => $e['count'], 'spend_minor' => $e['spend_minor'], 'first_ts' => $first );
		}
		if ( false !== strpos( $marks, 'budget_approved' ) && ! in_array( $mode, ChallengeSelection::LIMITED, true ) ) {
			$spec['budget_minor'] = PHP_INT_MAX >> 8;
			$spec['budget_points'] = 0;
		}
		if ( 'random' === $mode ) {
			// The seed is fixed by the round itself and a server secret, so it cannot be steered after entries are known,
			// and the same round always redraws the same winners. It is kept in the round's audit record.
			$spec['seed'] = hash_hmac( 'sha256', (string) $r['snapshot_digest'] . '|' . $id . '|' . (string) $r['occurrence_key'], $secret );
		}
		$res = ChallengeSelection::select( $entries, $spec );
		if ( '' !== $res['error'] ) {
			$store->transition_round( $id, RoundState::FINALIZING, RoundState::NEEDS_REVIEW, array( 'last_error' => $res['error'] ) );
			return;
		}
		$rows = array();
		foreach ( $store->entries( $id ) as $row ) {
			$rows[ $row['entry_ref'] ] = $row;
		}
		$wins = array();
		foreach ( $res['allocations'] as $a ) {
			$row   = $rows[ $a['entry_id'] ] ?? null;
			$prize = $row ? self::prize_for( $snap, (int) $a['tier'] - 1, (int) $row['contact_id'] ) : null;
			if ( ! $row || ! $prize ) {
				$store->transition_round( $id, RoundState::FINALIZING, RoundState::NEEDS_REVIEW, array( 'last_error' => 'prize_unavailable' ) );
				return; // nothing is substituted
			}
			$key = substr( hash( 'sha256', 'challenge|' . $id . '|' . $a['tier'] . '|' . $a['slot'] ), 0, 40 );
			if ( $store->save_allocation( $id, (int) $row['id'], (int) $row['contact_id'], (int) $a['tier'], (int) $a['slot'], (int) $a['rank'], $key, $prize ) < 1 ) {
				$store->touch_round( $id, array( 'last_error' => 'allocation_write_failed', 'next_attempt_at' => null ) );
				return; // resumes on the next run with the same frozen result
			}
			$wins[] = (int) $row['id'];
		}
		$store->set_entry_results( $id, $wins );
		$digest = hash( 'sha256', (string) wp_json_encode( array( $res['allocations'], $res['unallocated'] ) ) );
		if ( $store->transition_round( $id, RoundState::FINALIZING, RoundState::FINALIZED, array(
			'selection_digest' => $digest, 'entries_n' => count( $entries ), 'winners_n' => count( $wins ), 'finalized_at' => current_time( 'mysql', true ), 'last_error' => '', 'next_attempt_at' => null,
		) ) ) {
			AuditLog::record( 'challenge_finalized', 'A challenge round was finalized.', array( 'round' => $id, 'entries' => count( $entries ), 'winners' => count( $wins ), 'digest' => $digest ), 'challenge_round', $id );
		}
	}

	/** The frozen prize for one tier and winner, built from the round's own snapshot, never from today's settings. */
	private static function prize_for( array $snap, int $tier_index, int $contact_id ): ?array {
		$tier = $snap['tiers'][ $tier_index ] ?? null;
		if ( ! is_array( $tier ) ) {
			return null;
		}
		$in = (array) $tier['prize'];
		if ( 'catalogue' === ( $in['kind'] ?? '' ) ) {
			$row = $snap['catalogue'][ (string) ( $in['reward_id'] ?? '' ) ] ?? null;
			if ( ! is_array( $row ) ) {
				return null;
			}
			$in['reward'] = $row;
		}
		$n = RewardGrantPolicy::normalize( $in, $contact_id, (int) $snap['decimals'], (string) $snap['currency'], (int) $snap['valid_days'] );
		if ( ! $n['ok'] ) {
			return null;
		}
		$draft           = $n['draft'];
		$draft['source'] = 'challenge';
		return array( 'draft' => $draft, 'label' => RewardGrantPolicy::label( $draft, array( Currency::class, 'format' ) ), 'challenge' => (string) $snap['name'] );
	}
}
