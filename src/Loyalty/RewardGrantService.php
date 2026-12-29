<?php
/**
 * Give a Reward: the one service that turns a confirmed gift into points or a held voucher.
 *
 * It owns no balance and no voucher table. Points go through the points ledger adapter and vouchers through
 * the existing issuer and redemption store, each under the customer's advisory lock and each with a stable
 * reference, so a retry or a crash can be reconciled against the native record instead of repeating a write.
 *
 * Lock order: the grant row is claimed first (a compare-and-set, no lock held), then the customer lock is
 * taken once around the native write. No mail is sent and no lock is held across any slow call.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingRules;
use HVACB\Admin\Bookings\Scope;
use HVACB\Core\AuditLog;
use HVACB\Core\BusinessContext;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\PointsExclusion;
use HVACB\Growth\RedemptionStore;
use HVACB\Growth\RewardIssuer;
use HVACB\Growth\RewardsService;
use HVACB\Identity\PortalCustomer;
use HVACB\Notifications\RewardGiftMail;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class RewardGrantService {

	const RETRY_HOOK   = 'hvacb_gift_retry';
	const REF          = 'hvacb_manual_reward';
	const ADJUST_REF   = 'hvacb_manual_adjust';
	const RESERVE_DAYS = 180;
	const MAX_ATTEMPTS = 5;
	const STALE_SECS   = 600;

	/** @var PointsLedger */
	private $ledger;
	/** @var RewardIssuer */
	private $issuer;
	/** @var RewardGrantRepository */
	private $repo;
	/** @var RedemptionStore */
	private $store;
	/** @var callable */
	private $lock;

	public function __construct( PointsLedger $ledger, RewardIssuer $issuer, RewardGrantRepository $repo, RedemptionStore $store, callable $lock ) {
		$this->ledger = $ledger;
		$this->issuer = $issuer;
		$this->repo   = $repo;
		$this->store  = $store;
		$this->lock   = $lock;
	}

	/* ------------------------------------------------------------ switches */

	/** Taking points back is a separate switch (off on a new install) and a separate owner-only permission. */
	public static function can_adjust( int $user_id ): bool {
		return self::enabled() && ! empty( RewardGrantSettings::get()['adjust_enabled'] ) && user_can( $user_id, 'hvacb_adjust_points' );
	}

	/** Owner and administrator are not subject to the manager limits. */
	public static function is_owner_tier( int $user_id ): bool {
		return user_can( $user_id, 'hvacb_manage_team' );
	}

	/** @return array{points:int,value_minor:int,daily:int} what a manager may give. */
	public static function manager_limits(): array {
		$s = RewardGrantSettings::get();
		return array( 'points' => $s['manager_max_points'], 'value_minor' => $s['manager_max_value_minor'], 'daily' => $s['manager_daily'] );
	}

	/** Gifts this person may still give today, or null when there is no limit (owner tier). */
	public function daily_left( int $actor_id ): ?int {
		if ( self::is_owner_tier( $actor_id ) ) {
			return null;
		}
		$used = $this->repo->used_today( (int) BusinessContext::business_id(), $actor_id, (string) current_time( 'Y-m-d' ) );
		return max( 0, self::manager_limits()['daily'] - $used );
	}

	/** Gifts can be given only while loyalty and the owner's gift switch are both on. */
	public static function enabled(): bool {
		return RewardsService::enabled() && RewardGrantSettings::get()['enabled'];
	}

	public static function can_issue( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'hvacb_issue_rewards' );
	}

	/* ------------------------------------------------------------ prepare */

	/**
	 * Check a request without writing anything: permission, switches, recipient and the gift itself.
	 *
	 * @return array{ok:bool,code:string,errors:string[],draft:array,label:string,fingerprint:string,recipient:array}
	 */
	public function prepare( int $actor_id, int $contact_id, array $input ): array {
		$fail = static function ( string $code, array $errors = array() ): array {
			return array( 'ok' => false, 'code' => $code, 'errors' => $errors, 'draft' => array(), 'label' => '', 'fingerprint' => '', 'recipient' => array() );
		};
		if ( ! self::enabled() ) {
			return $fail( 'disabled' );
		}
		$adjust = 'adjust' === ( $input['kind'] ?? '' );
		if ( $adjust ? ! self::can_adjust( $actor_id ) : ! self::can_issue( $actor_id ) ) {
			return $fail( 'forbidden' );
		}
		$recipient = $this->recipient( $contact_id, true );
		if ( empty( $recipient['ok'] ) ) {
			// No account yet: a gift can be held for a customer with a usable email address, and is only
			// given once that address is verified as theirs. Taking points back needs a real account.
			$mail = (string) $recipient['email'];
			if ( 'no_account' !== $recipient['code'] || $adjust || ! is_email( $mail ) || BookingRules::is_sentinel( $mail ) ) {
				return $fail( (string) $recipient['code'] );
			}
			$recipient['ok']       = true;
			$recipient['reserved'] = true;
		}
		if ( $adjust && ( ! MyCredLedger::available() || ! MyCredLedger::history_available() ) ) {
			return $fail( 'points_unavailable' );
		}
		// An origin booking is only a pointer for the owner's records. It must be a booking this person may see
		// and that belongs to this customer; it is never used to decide who gets the gift.
		$origin = absint( $input['origin_booking_id'] ?? 0 );
		if ( $origin > 0 && ! $this->origin_ok( $origin, $contact_id ) ) {
			return $fail( 'booking_mismatch' );
		}
		$input['origin_booking_id'] = $origin;
		if ( 'points' === ( $input['kind'] ?? '' ) && ! ( MyCredLedger::available() && MyCredLedger::history_available() ) ) {
			return $fail( 'points_unavailable' );
		}
		if ( 'catalogue' === ( $input['kind'] ?? '' ) ) {
			$input['reward'] = $this->catalogue_row( (string) ( $input['reward_id'] ?? '' ) );
		}
		$points_in = absint( $input['points'] ?? 0 );
		if ( $adjust && $points_in > $this->ledger->balance( (int) $recipient['user_id'] ) ) {
			return $fail( 'insufficient_balance' ); // never clamped: the owner picks an amount the customer has
		}
		$norm = RewardGrantPolicy::normalize( $input, $contact_id, Currency::decimals(), Currency::code(), RewardGrantSettings::get()['valid_days'], RewardGrantSettings::get()['reveal_days'] );
		if ( ! $norm['ok'] ) {
			return $fail( 'invalid', $norm['errors'] );
		}
		$draft = $norm['draft'];
		if ( RewardGrantPolicy::KIND_ADDON === $draft['kind'] ) {
			// A free service is the owner's call, only for a customer with a verified account, and only for a service that still exists.
			if ( ! self::is_owner_tier( $actor_id ) ) {
				return $fail( 'owner_only_kind' );
			}
			if ( ! empty( $recipient['reserved'] ) ) {
				return $fail( 'verified_required' );
			}
			if ( ! RewardsService::variation_ok( (int) $draft['variation_id'] ) ) {
				return $fail( 'service_unavailable' );
			}
		}
		if ( ! $adjust && ! self::is_owner_tier( $actor_id ) ) {
			$lim   = self::manager_limits();
			$over  = RewardGrantPolicy::KIND_POINTS === $draft['kind'] ? (int) $draft['points'] > $lim['points']
				: ( RewardGrantPolicy::KIND_FIXED === $draft['kind'] ? (int) $draft['value_minor'] > $lim['value_minor'] : (int) $draft['max_discount_minor'] > $lim['value_minor'] );
			if ( $over ) {
				return $fail( 'over_manager_limit' );
			}
			if ( 0 === $this->daily_left( $actor_id ) ) {
				return $fail( 'daily_limit' );
			}
		}
		$label = RewardGrantPolicy::label( $norm['draft'], array( Currency::class, 'format' ) );
		return array(
			'ok'          => true,
			'code'        => '',
			'errors'      => array(),
			'draft'       => $norm['draft'],
			'label'       => $label,
			'fingerprint' => RewardGrantPolicy::fingerprint( $norm['draft'] ),
			'recipient'   => $recipient,
		);
	}

	private function origin_ok( int $booking_id, int $contact_id ): bool {
		$b = ( new BookingRepository() )->find( $booking_id );
		return is_array( $b ) && (int) ( $b['business_id'] ?? 0 ) === (int) BusinessContext::business_id()
			&& (int) ( $b['crm_contact_id'] ?? 0 ) === $contact_id && Scope::can_see( $b );
	}

	/** An active fixed or percentage reward from the catalogue, or an empty array. */
	private function catalogue_row( string $id ): array {
		foreach ( RewardsService::rewards() as $r ) {
			if ( (string) ( $r['id'] ?? '' ) === $id && in_array( (string) $r['type'], array( 'fixed_discount', 'percentage_discount', 'free_addon' ), true ) ) {
				return $r;
			}
		}
		return array();
	}

	/**
	 * Who the gift goes to. Only a verified customer account qualifies: the contact's email must match a
	 * website account that Bit CRM treats as a customer portal user, linked back to the same contact, and
	 * the account must not be a business-side one. A phone number is never used.
	 *
	 * @param bool $scoped True when the signed-in person's own customer scope applies (a screen request).
	 * @return array{ok:bool,code:string,user_id:int,email:string,name:string}
	 */
	public function recipient( int $contact_id, bool $scoped ): array {
		$no = static function ( string $code ): array {
			return array( 'ok' => false, 'code' => $code, 'user_id' => 0, 'email' => '', 'name' => '' );
		};
		$name = '';
		if ( $scoped ) {
			$c = StatementService::contact( $contact_id );
			if ( ! $c ) {
				return $no( 'customer_not_found' );
			}
			$email = (string) $c['email'];
			$name  = (string) $c['name'];
		} else {
			$email = ( new CustomerDirectory() )->contact_email( $contact_id );
		}
		if ( '' === $email ) {
			return $no( 'no_email' );
		}
		$portal = PortalCustomer::for_email( $email );
		if ( ! $portal ) {
			$r          = $no( 'no_account' );
			$r['email'] = $email;
			$r['name']  = $name;
			return $r;
		}
		if ( (int) $portal['contact_id'] !== $contact_id ) {
			return $no( 'identity_mismatch' );
		}
		if ( PointsExclusion::is_excluded( (int) $portal['user_id'] ) ) {
			return $no( 'excluded_account' );
		}
		return array( 'ok' => true, 'code' => '', 'user_id' => (int) $portal['user_id'], 'email' => $email, 'name' => $name );
	}

	/* ------------------------------------------------------------ confirm */

	/**
	 * Confirm a gift: validate again, write the durable record, then try to deliver it.
	 * The same confirmation (same idempotency key and same terms) always returns the same gift.
	 *
	 * @return array{ok:bool,code:string,errors:string[],duplicate:bool,grant:?array}
	 */
	public function confirm( int $actor_id, int $contact_id, array $input, string $idempotency_key ): array {
		$out = array( 'ok' => false, 'code' => '', 'errors' => array(), 'duplicate' => false, 'grant' => null );
		if ( '' === $idempotency_key || strlen( $idempotency_key ) > 128 ) {
			$out['code'] = 'invalid';
			return $out;
		}
		$prep = $this->prepare( $actor_id, $contact_id, $input );
		if ( ! $prep['ok'] ) {
			$out['code']   = $prep['code'];
			$out['errors'] = $prep['errors'];
			return $out;
		}
		$business = (int) BusinessContext::business_id();
		$key      = RewardGrantPolicy::grant_key( $business, $idempotency_key );
		$hash     = $prep['fingerprint'];

		$existing = $this->repo->find_by_key( $key );
		$slot     = false;
		$day      = (string) current_time( 'Y-m-d' );
		if ( ! $existing && ! self::is_owner_tier( $actor_id ) ) {
			// Take today's slot in one atomic step; only a new gift uses one, a repeat of the same confirmation does not.
			if ( ! $this->repo->claim_daily( $business, $actor_id, $day, self::manager_limits()['daily'] ) ) {
				$out['code'] = 'daily_limit';
				return $out;
			}
			$slot = true;
		}
		if ( ! $existing ) {
			$draft = $prep['draft'];
			$id    = $this->repo->create( array(
				'business_id'       => $business,
				'grant_key'         => $key,
				'contact_id'        => $contact_id,
				'wp_user_id'        => (int) $prep['recipient']['user_id'],
				'state'             => ! empty( $prep['recipient']['reserved'] ) ? RewardGrantPolicy::STATE_RESERVED : RewardGrantPolicy::STATE_ALLOCATED,
				'issuer_id'         => $actor_id,
				'origin_booking_id' => $draft['origin_booking_id'] > 0 ? $draft['origin_booking_id'] : null,
				'kind'              => $draft['kind'],
				'delivery'          => $draft['delivery'],
				'payload_hash'      => $hash,
				'notify_state'      => ! empty( $draft['notify'] ) ? 'pending' : 'not_requested',
				'snapshot'          => (string) wp_json_encode( array( 'draft' => $draft, 'label' => $prep['label'], 'reserved_email' => ! empty( $prep['recipient']['reserved'] ) ? strtolower( (string) $prep['recipient']['email'] ) : '' ) ),
				'reason_code'       => $draft['reason_code'],
				'reason_note'       => '' !== $draft['reason_note'] ? $draft['reason_note'] : null,
				'public_message'    => '' !== $draft['public_message'] ? $draft['public_message'] : null,
			) );
			$existing = $id > 0 ? $this->repo->find( $id ) : $this->repo->find_by_key( $key ); // a parallel confirm may have won
			if ( $slot && $id < 1 ) {
				$this->repo->release_daily( $business, $actor_id, $day ); // nothing new was saved, so the slot is not used
			}
			if ( $id > 0 && $existing ) {
				AuditLog::record( ! empty( $prep['recipient']['reserved'] ) ? 'gift_reserved' : 'gift_allocated', ! empty( $prep['recipient']['reserved'] ) ? 'A reward gift was held until the customer verifies their account.' : 'A reward gift was confirmed.', array( 'grant' => $id, 'kind' => $draft['kind'], 'reason' => $draft['reason_code'] ), 'reward_grant', $id );
			}
		} else {
			$out['duplicate'] = true;
		}
		if ( ! $existing ) {
			$out['code'] = 'db_error';
			return $out;
		}
		if ( ! hash_equals( (string) $existing['payload_hash'], $hash ) ) {
			$out['code'] = 'key_conflict';
			return $out;
		}
		$grant = $existing;
		if ( RewardGrantPolicy::STATE_ALLOCATED === $existing['state'] ) {
			$grant = $this->deliver( (int) $existing['id'] );
		}
		$out['ok']    = true;
		$out['grant'] = $grant ?: $existing;
		return $out;
	}

	/* ------------------------------------------------------------ challenge rewards */

	/**
	 * Turn one frozen Challenges prize slot into a reward gift. This is a trusted system path: it has no manager
	 * quota, it never re-decides who won or what the prize is, and the same slot always yields the same gift
	 * (the key comes from the slot, so a retry or a second worker finds the first gift instead of making another).
	 * It still checks that the customer can receive the reward, and it never substitutes a different prize.
	 * It does not depend on the Give a reward switch: Challenges and manual gifts are separate features that share one delivery engine.
	 */
	public function allocate_challenge_reward( int $allocation_id ): void {
		$store = new \HVACB\Challenges\ChallengeStore();
		$a     = $store->allocation( $allocation_id );
		if ( ! $a || ! in_array( (string) $a['status'], array( 'allocated', 'waiting_account' ), true ) ) {
			return;
		}
		$prize = json_decode( (string) $a['prize'], true );
		$draft = is_array( $prize ) && isset( $prize['draft'] ) && is_array( $prize['draft'] ) ? $prize['draft'] : array();
		$review = static function ( \HVACB\Challenges\ChallengeStore $st, int $id, string $why ): void {
			$st->move_allocation( $id, 'allocated', 'needs_review', array( 'last_error' => $why ) );
			AuditLog::record( 'challenge_reward_review', 'A challenge prize needs the owner to look at it.', array( 'allocation' => $id, 'why' => $why ), 'challenge_allocation', $id );
		};
		if ( ! $draft || (int) ( $draft['contact_id'] ?? 0 ) !== (int) $a['contact_id'] ) {
			$review( $store, $allocation_id, 'prize_invalid' );
			return;
		}
		$contact   = (int) $a['contact_id'];
		$recipient = $this->recipient( $contact, false );
		$reserved  = false;
		if ( empty( $recipient['ok'] ) ) {
			$mail = (string) $recipient['email'];
			if ( 'no_account' === $recipient['code'] && is_email( $mail ) && ! BookingRules::is_sentinel( $mail ) && RewardGrantPolicy::KIND_ADDON !== $draft['kind'] ) {
				$recipient['ok'] = true;
				$reserved        = true; // held until the customer verifies this address
			} elseif ( 'no_account' === $recipient['code'] ) {
				$store->move_allocation( $allocation_id, (string) $a['status'], 'waiting_account', array( 'last_error' => 'no_account', 'release_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ) ) );
				return;
			} else {
				$review( $store, $allocation_id, (string) $recipient['code'] );
				return;
			}
		}
		if ( RewardGrantPolicy::KIND_POINTS === $draft['kind'] && ! ( MyCredLedger::available() && MyCredLedger::history_available() ) ) {
			$store->set_allocation( $allocation_id, array( 'release_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'last_error' => 'points_unavailable' ) );
			return;
		}
		if ( RewardGrantPolicy::KIND_ADDON === $draft['kind'] && ! RewardsService::variation_ok( (int) $draft['variation_id'] ) ) {
			$review( $store, $allocation_id, 'service_unavailable' ); // nothing is substituted
			return;
		}
		$draft['source']      = 'challenge';
		$draft['reason_note'] = RewardGrantPolicy::clean_text( 'Challenge: ' . (string) ( $prize['challenge'] ?? '' ), 300 );
		$draft['reason_code'] = (string) ( $draft['reason_code'] ?? '' );
		$hash                 = RewardGrantPolicy::fingerprint( $draft );
		$business             = (int) BusinessContext::business_id();
		$key                  = RewardGrantPolicy::grant_key( $business, 'challenge:' . (string) $a['alloc_key'] );
		$existing             = $this->repo->find_by_key( $key );
		if ( ! $existing ) {
			$id       = $this->repo->create( array(
				'business_id'    => $business, 'grant_key' => $key, 'source_type' => 'challenge', 'source_id' => $allocation_id,
				'contact_id'     => $contact, 'wp_user_id' => $reserved ? 0 : (int) $recipient['user_id'], 'issuer_id' => 0,
				'state'          => $reserved ? RewardGrantPolicy::STATE_RESERVED : RewardGrantPolicy::STATE_ALLOCATED,
				'kind'           => $draft['kind'], 'delivery' => RewardGrantPolicy::DELIVERY_IMMEDIATE, 'payload_hash' => $hash,
				'notify_state'   => 'pending', // a winner is always told
				'snapshot'       => (string) wp_json_encode( array( 'draft' => $draft, 'label' => (string) ( $prize['label'] ?? '' ), 'reserved_email' => $reserved ? strtolower( (string) $recipient['email'] ) : '' ) ),
				'reason_code'    => $draft['reason_code'], 'reason_note' => $draft['reason_note'],
			) );
			$existing = $id > 0 ? $this->repo->find( $id ) : $this->repo->find_by_key( $key );
		}
		if ( ! $existing ) {
			$store->set_allocation( $allocation_id, array( 'release_at' => gmdate( 'Y-m-d H:i:s', time() + 900 ), 'last_error' => 'db_error' ) );
			return;
		}
		if ( ! hash_equals( (string) $existing['payload_hash'], $hash ) ) {
			$review( $store, $allocation_id, 'key_conflict' );
			return;
		}
		$store->move_allocation( $allocation_id, (string) $a['status'], 'granted', array( 'grant_id' => (int) $existing['id'], 'last_error' => '' ) );
		AuditLog::record( 'challenge_reward_granted', 'A challenge prize became a reward gift.', array( 'allocation' => $allocation_id, 'grant' => (int) $existing['id'] ), 'challenge_allocation', $allocation_id );
		if ( RewardGrantPolicy::STATE_ALLOCATED === $existing['state'] ) {
			$this->deliver( (int) $existing['id'] ); // a failure here is retried by the gift system's own job
		}
	}

	/* ------------------------------------------------------------ deliver */

	/**
	 * Deliver one allocated gift. Safe to call again: a gift already issued, or being delivered by another
	 * request, is returned unchanged.
	 */
	public function deliver( int $grant_id ): ?array {
		$g = $this->repo->find( $grant_id );
		if ( ! $g || RewardGrantPolicy::STATE_ALLOCATED !== $g['state'] ) {
			return $g;
		}
		if ( ! self::enabled() && 'challenge' !== (string) $g['source_type'] ) {
			return $g; // switched off: the gift waits, it is not forfeited. A challenge prize is not a "Give a reward" gift and does not depend on that switch.
		}
		if ( ! $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_ALLOCATED, RewardGrantPolicy::STATE_ISSUING, array( 'attempts' => (int) $g['attempts'] + 1 ) ) ) {
			return $this->repo->find( $grant_id ); // someone else has it
		}
		$g = $this->repo->find( $grant_id );
		try {
			$snap  = json_decode( (string) $g['snapshot'], true );
			$draft = is_array( $snap ) && isset( $snap['draft'] ) ? (array) $snap['draft'] : array();
			if ( array() === $draft ) {
				return $this->hold( $g, 'snapshot_unreadable', true );
			}
			$who = $this->recipient( (int) $g['contact_id'], false );
			if ( empty( $who['ok'] ) || (int) $who['user_id'] !== (int) $g['wp_user_id'] ) {
				return $this->hold( $g, 'identity_changed', true );
			}
			if ( RewardGrantPolicy::KIND_ADJUST === $g['kind'] ) {
				$result = $this->deliver_adjust( $g, $draft, (int) $who['user_id'] );
			} elseif ( RewardGrantPolicy::DELIVERY_SCRATCH === ( $draft['delivery'] ?? '' ) ) {
				$result = $this->deliver_scratch( $g, $draft, (string) ( $snap['label'] ?? '' ), (int) $who['user_id'] );
			} elseif ( RewardGrantPolicy::KIND_POINTS === $g['kind'] ) {
				$result = $this->deliver_points( $g, $draft, (int) $who['user_id'] );
			} else {
				$result = $this->deliver_voucher( $g, $draft, (string) ( $snap['label'] ?? '' ), (int) $who['user_id'] );
			}
		} catch ( \Throwable $e ) {
			$busy = $e instanceof \RuntimeException && 'customer_busy' === $e->getMessage();
			return $this->hold( $g, $busy ? 'customer_busy' : 'delivery_error', false );
		}
		if ( 'issued' === $result['state'] ) {
			return $this->finish( $g, (string) $result['ref'] );
		}
		if ( 'blocked' === $result['state'] ) {
			// Not applied and not retried: the owner decides (cancel it, or give a smaller adjustment).
			$this->repo->transition( (int) $g['id'], RewardGrantPolicy::STATE_ISSUING, RewardGrantPolicy::STATE_ALLOCATED, array(
				'last_error'      => (string) $result['error'],
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 365 * DAY_IN_SECONDS ),
			) );
			return $this->repo->find( (int) $g['id'] );
		}
		return $this->hold( $g, (string) $result['error'], 'review' === $result['state'] );
	}

	/**
	 * Deliver a gift as a scratch card. The card carries the frozen prize but nothing is paid until it is opened,
	 * by the customer or by itself at the deadline. The prize is not in any customer-visible text before that.
	 *
	 * @return array{state:string,ref:string,error:string}
	 */
	private function deliver_scratch( array $g, array $draft, string $label, int $user_id ): array {
		$contact = (int) $g['contact_id'];
		return call_user_func( $this->lock, $user_id, function () use ( $g, $draft, $label, $user_id, $contact ) {
			$card = ScratchService::manual_card( (string) $g['grant_key'] );
			if ( ! $card ) {
				if ( RewardGrantPolicy::KIND_POINTS === $g['kind'] ) {
					$n     = (int) $draft['points'];
					$prize = array( 'type' => 'points', 'points' => $n, 'label' => sprintf( _n( '%s point', '%s points', $n, 'hvacb' ), number_format_i18n( $n ) ) );
				} else {
					$frozen = RewardGrantPolicy::frozen_reward( $draft, (string) $g['grant_key'], sprintf( /* translators: %s: what the gift is, e.g. 500 off */ __( 'Gift: %s', 'hvacb' ), $label ) );
					$prize  = array( 'type' => 'reward', 'reward' => $frozen['id'], 'label' => $label, 'snapshot' => $frozen );
				}
				ScratchService::issue_manual( (string) $g['grant_key'], (int) $g['id'], $contact, $user_id, $prize, (int) $draft['reveal_days'], __( 'A gift for you', 'hvacb' ) );
				$card = ScratchService::manual_card( (string) $g['grant_key'] );
			}
			if ( ! $card ) {
				return array( 'state' => 'retry', 'ref' => '', 'error' => 'card_not_created' );
			}
			if ( (int) $card['customer_id'] !== $contact || (int) $card['wp_user_id'] !== $user_id || (int) $card['source_id'] !== (int) $g['id'] ) {
				return array( 'state' => 'review', 'ref' => '', 'error' => 'card_mismatch' );
			}
			return array( 'state' => 'issued', 'ref' => 'scratch:' . (int) $card['id'], 'error' => '' );
		} );
	}

	/** @return array{state:string,ref:string,error:string} */
	private function deliver_adjust( array $g, array $draft, int $user_id ): array {
		$id = (int) $g['id'];
		return call_user_func( $this->lock, $user_id, function () use ( $id, $draft, $user_id ) {
			if ( ! MyCredLedger::history_available() ) {
				return array( 'state' => 'retry', 'ref' => '', 'error' => 'history_unavailable' );
			}
			if ( ! $this->ledger->has_entry( $user_id, self::ADJUST_REF, $id ) ) {
				if ( (int) $draft['points'] > $this->ledger->balance( $user_id ) ) {
					return array( 'state' => 'blocked', 'ref' => '', 'error' => 'insufficient_balance' ); // re-checked under the lock
				}
				if ( ! $this->ledger->subtract( $user_id, (int) $draft['points'], self::ADJUST_REF, $id, 'Adjustment by the business' ) ) {
					return array( 'state' => 'retry', 'ref' => '', 'error' => 'points_not_taken' );
				}
				if ( ! $this->ledger->has_entry( $user_id, self::ADJUST_REF, $id ) ) {
					return array( 'state' => 'review', 'ref' => '', 'error' => 'debit_unconfirmed' );
				}
			}
			return array( 'state' => 'issued', 'ref' => 'adjust:' . $id, 'error' => '' );
		} );
	}

	/* ------------------------------------------------------- held for an account */

	/**
	 * A customer's email was just verified: give them any gifts that were held for them. Only a held gift
	 * whose customer record still carries the very same email, and whose verified account belongs to that
	 * same customer record, is released. Phone numbers, merges and changed emails never bind a gift.
	 */
	public static function on_email_verified( $email ): void {
		if ( ! is_string( $email ) || '' === $email ) {
			return;
		}
		$svc = Services::grants();
		foreach ( $svc->repo->reserved_for_email( (int) BusinessContext::business_id(), strtolower( $email ) ) as $row ) {
			$g = $svc->repo->find( (int) $row['id'] );
			if ( $g && ( self::enabled() || 'challenge' === (string) $g['source_type'] ) ) {
				$svc->bind( (int) $row['id'] );
			}
		}
	}

	/** Try to release one held gift. Also used by the owner's "Check again". */
	public function bind( int $grant_id ): ?array {
		$g = $this->repo->find( $grant_id );
		if ( ! $g || RewardGrantPolicy::STATE_RESERVED !== $g['state'] ) {
			return $g;
		}
		if ( (int) strtotime( (string) $g['created_at'] . ' UTC' ) < time() - self::RESERVE_DAYS * DAY_IN_SECONDS ) {
			if ( $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_RESERVED, RewardGrantPolicy::STATE_CANCELLED, array( 'cancel_reason' => 'hold_expired', 'cancelled_at' => current_time( 'mysql', true ) ) ) ) {
				AuditLog::record( 'gift_cancelled', 'A held reward gift expired before the customer verified an account.', array( 'grant' => $grant_id ), 'reward_grant', $grant_id );
			}
			return $this->repo->find( $grant_id );
		}
		$snap = json_decode( (string) $g['snapshot'], true );
		$held = is_array( $snap ) ? strtolower( (string) ( $snap['reserved_email'] ?? '' ) ) : '';
		$now  = strtolower( (string) ( new CustomerDirectory() )->contact_email( (int) $g['contact_id'] ) );
		if ( '' === $held || $held !== $now ) {
			$this->repo->touch( $grant_id, array( 'last_error' => 'email_changed' ) );
			return $this->repo->find( $grant_id ); // stays held: the owner sees why and decides
		}
		$who = $this->recipient( (int) $g['contact_id'], false );
		if ( empty( $who['ok'] ) ) {
			$this->repo->touch( $grant_id, array( 'last_error' => (string) $who['code'] ) );
			return $this->repo->find( $grant_id );
		}
		if ( $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_RESERVED, RewardGrantPolicy::STATE_ALLOCATED, array( 'wp_user_id' => (int) $who['user_id'], 'last_error' => '' ) ) ) {
			AuditLog::record( 'gift_bound', 'A held reward gift was released to the verified customer account.', array( 'grant' => $grant_id ), 'reward_grant', $grant_id );
			return $this->deliver( $grant_id );
		}
		return $this->repo->find( $grant_id );
	}

	/** @return array{state:string,ref:string,error:string} */
	private function deliver_points( array $g, array $draft, int $user_id ): array {
		$id = (int) $g['id'];
		return call_user_func( $this->lock, $user_id, function () use ( $id, $draft, $user_id ) {
			if ( ! MyCredLedger::history_available() ) {
				return array( 'state' => 'retry', 'ref' => '', 'error' => 'history_unavailable' );
			}
			if ( ! $this->ledger->has_entry( $user_id, self::REF, $id ) ) {
				if ( ! $this->ledger->add( $user_id, (int) $draft['points'], self::REF, $id, 'Gift from the business' ) ) {
					return array( 'state' => 'retry', 'ref' => '', 'error' => 'points_not_added' );
				}
				if ( ! $this->ledger->has_entry( $user_id, self::REF, $id ) ) {
					return array( 'state' => 'review', 'ref' => '', 'error' => 'credit_unconfirmed' );
				}
			}
			return array( 'state' => 'issued', 'ref' => 'points:' . $id, 'error' => '' );
		} );
	}

	/** @return array{state:string,ref:string,error:string} */
	private function deliver_voucher( array $g, array $draft, string $label, int $user_id ): array {
		$contact = (int) $g['contact_id'];
		$key     = RewardGrantPolicy::voucher_key( (string) $g['grant_key'] );
		return call_user_func( $this->lock, $user_id, function () use ( $g, $draft, $label, $user_id, $contact, $key ) {
			$row = $this->store->find_by_key( $key );
			if ( ! $row ) {
				$frozen = RewardGrantPolicy::frozen_reward( $draft, (string) $g['grant_key'], sprintf( /* translators: %s: what the gift is, e.g. 500 off */ __( 'Gift: %s', 'hvacb' ), $label ) );
				$this->issuer->grant( $contact, $user_id, array( $frozen ), $frozen['id'], $key ); // returns nothing: verify the stored row
				$row = $this->store->find_by_key( $key );
			}
			if ( ! $row ) {
				return array( 'state' => 'retry', 'ref' => '', 'error' => 'voucher_not_created' );
			}
			if ( (int) $row['customer_id'] !== $contact || (int) $row['wp_user_id'] !== $user_id ||
				(string) $row['reward_type'] !== (string) $draft['kind'] || (int) $row['points_cost'] !== 0 ) {
				return array( 'state' => 'review', 'ref' => '', 'error' => 'voucher_mismatch' );
			}
			return array( 'state' => 'issued', 'ref' => 'redemption:' . (int) $row['id'], 'error' => '' );
		} );
	}

	private function finish( array $g, string $ref ): ?array {
		$id = (int) $g['id'];
		if ( $this->repo->transition( $id, RewardGrantPolicy::STATE_ISSUING, RewardGrantPolicy::STATE_ISSUED, array( 'child_ref' => $ref, 'last_error' => '', 'next_attempt_at' => null ) ) ) {
			AuditLog::record( 'gift_issued', 'A reward gift was delivered to the customer account.', array( 'grant' => $id, 'kind' => $g['kind'] ), 'reward_grant', $id );
			$this->after_issued( $g );
		}
		return $this->repo->find( $id );
	}

	/** The optional email is queued only once the gift is really given, and never inside a lock or this request's critical path. */
	private function after_issued( array $g ): void {
		if ( 'pending' === (string) $g['notify_state'] ) {
			RewardGiftMail::queue( (int) $g['id'] );
		}
	}

	/**
	 * Put a gift that could not be delivered somewhere safe. Retryable failures wait and try again a
	 * bounded number of times; anything uncertain goes to review and is never repeated automatically.
	 */
	private function hold( array $g, string $error, bool $review ): ?array {
		$id       = (int) $g['id'];
		$attempts = (int) $g['attempts'];
		$error    = substr( $error, 0, 120 );
		if ( $review || $attempts >= self::MAX_ATTEMPTS ) {
			$this->repo->transition( $id, RewardGrantPolicy::STATE_ISSUING, RewardGrantPolicy::STATE_NEEDS_REVIEW, array( 'last_error' => $error ) );
			AuditLog::record( 'gift_needs_review', 'A reward gift needs the owner to look at it.', array( 'grant' => $id, 'error' => $error ), 'reward_grant', $id );
		} else {
			$wait = array( 1 => 120, 2 => 300, 3 => 900, 4 => 1800 );
			$secs = $wait[ $attempts ] ?? 1800;
			$this->repo->transition( $id, RewardGrantPolicy::STATE_ISSUING, RewardGrantPolicy::STATE_ALLOCATED, array(
				'last_error'      => $error,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $secs ),
			) );
			self::schedule_retry( $secs );
		}
		return $this->repo->find( $id );
	}

	/* ------------------------------------------------------- reconcile/recheck */

	/**
	 * Look at the native record for a gift stuck mid-delivery (or in review) and finish or release it.
	 * The native reference is the evidence: found means issued, absent means nothing was written.
	 *
	 * @param bool $from_review True for an owner's explicit re-check of a gift in review.
	 */
	public function reconcile( int $grant_id, bool $from_review = false ): ?array {
		$g = $this->repo->find( $grant_id );
		if ( ! $g ) {
			return null;
		}
		$from = $from_review ? RewardGrantPolicy::STATE_NEEDS_REVIEW : RewardGrantPolicy::STATE_ISSUING;
		if ( $from !== $g['state'] ) {
			return $g;
		}
		$user = (int) $g['wp_user_id'];
		if ( RewardGrantPolicy::DELIVERY_SCRATCH === (string) $g['delivery'] ) {
			$card  = ScratchService::manual_card( (string) $g['grant_key'] );
			$found = $card && (int) $card['wp_user_id'] === $user && (int) $card['customer_id'] === (int) $g['contact_id'];
			$ref   = $card ? 'scratch:' . (int) $card['id'] : '';
		} elseif ( in_array( $g['kind'], array( RewardGrantPolicy::KIND_POINTS, RewardGrantPolicy::KIND_ADJUST ), true ) ) {
			if ( ! MyCredLedger::history_available() ) {
				return $g; // cannot look: change nothing
			}
			$adj   = RewardGrantPolicy::KIND_ADJUST === $g['kind'];
			$found = $this->ledger->has_entry( $user, $adj ? self::ADJUST_REF : self::REF, (int) $g['id'] );
			$ref   = ( $adj ? 'adjust:' : 'points:' ) . (int) $g['id'];
		} else {
			$row   = $this->store->find_by_key( RewardGrantPolicy::voucher_key( (string) $g['grant_key'] ) );
			$found = $row && (int) $row['wp_user_id'] === $user && (int) $row['customer_id'] === (int) $g['contact_id'];
			$ref   = $row ? 'redemption:' . (int) $row['id'] : '';
		}
		if ( $found ) {
			$this->repo->transition( (int) $g['id'], $from, RewardGrantPolicy::STATE_ISSUED, array( 'child_ref' => $ref, 'last_error' => '' ) );
			AuditLog::record( 'gift_issued', 'A reward gift was confirmed against its record.', array( 'grant' => (int) $g['id'] ), 'reward_grant', (int) $g['id'] );
			$this->after_issued( $g );
		} elseif ( $this->repo->transition( (int) $g['id'], $from, RewardGrantPolicy::STATE_ALLOCATED, array( 'last_error' => 'released_no_record', 'attempts' => 0, 'next_attempt_at' => null ) ) ) {
			self::schedule_retry( 60 );
		}
		return $this->repo->find( (int) $g['id'] );
	}

	/* ------------------------------------------------------------ cancel */

	/**
	 * Cancel a gift that has not started delivery. A gift being delivered or already given is never
	 * cancelled here: points that were posted and vouchers that were issued need an owner's review.
	 *
	 * @return array{ok:bool,code:string}
	 */
	public function cancel( int $grant_id, int $actor_id, string $reason ): array {
		if ( ! self::can_issue( $actor_id ) ) {
			return array( 'ok' => false, 'code' => 'forbidden' );
		}
		$reason = RewardGrantPolicy::clean_text( $reason, RewardGrantPolicy::MAX_NOTE );
		if ( '' === $reason ) {
			return array( 'ok' => false, 'code' => 'reason_required' );
		}
		$g = $this->repo->find( $grant_id );
		if ( ! $g || (int) $g['business_id'] !== (int) BusinessContext::business_id() ) {
			return array( 'ok' => false, 'code' => 'not_found' );
		}
		$cancel = array(
			'cancel_reason' => $reason,
			'cancelled_by'  => $actor_id,
			'cancelled_at'  => current_time( 'mysql', true ),
		);
		$ok = $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_ALLOCATED, RewardGrantPolicy::STATE_CANCELLED, $cancel )
			|| $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_RESERVED, RewardGrantPolicy::STATE_CANCELLED, $cancel );
		if ( $ok ) {
			AuditLog::record( 'gift_cancelled', 'A reward gift was cancelled before delivery.', array( 'grant' => $grant_id ), 'reward_grant', $grant_id );
		}
		return array( 'ok' => $ok, 'code' => $ok ? '' : 'not_cancellable' );
	}

	/* ------------------------------------------------------------ withdraw */

	/**
	 * Take back a voucher or reward that was given and has not been used. Owner tier only, a reason is required.
	 *
	 * The voucher is moved from issued to void by a compare-and-set, so a booking that picks it up at the same
	 * moment either wins (it is then in use and cannot be withdrawn) or loses (it is withdrawn and cannot be
	 * applied). A voucher that is already on a booking, used, or in any other state is never touched. The gift
	 * row is marked withdrawn only after the voucher is void; if that second write is interrupted, repeating
	 * the action finishes it, because the voucher carries a marker naming this gift.
	 *
	 * @return array{ok:bool,code:string}
	 */
	public function withdraw( int $grant_id, int $actor_id, string $reason ): array {
		if ( ! self::is_owner_tier( $actor_id ) ) { // not tied to the "Give a Reward" switch: an owner can always take a gift back.
			return array( 'ok' => false, 'code' => 'forbidden' );
		}
		$reason = RewardGrantPolicy::clean_text( $reason, RewardGrantPolicy::MAX_NOTE );
		if ( '' === $reason ) {
			return array( 'ok' => false, 'code' => 'reason_required' );
		}
		$g = $this->repo->find( $grant_id );
		if ( ! $g || (int) $g['business_id'] !== (int) BusinessContext::business_id() ) {
			return array( 'ok' => false, 'code' => 'not_found' );
		}
		if ( RewardGrantPolicy::STATE_WITHDRAWN === (string) $g['state'] ) {
			return array( 'ok' => false, 'code' => 'already_withdrawn' );
		}
		if ( ! RewardGrantPolicy::is_withdrawable( $g ) ) {
			return array( 'ok' => false, 'code' => 'not_withdrawable' );
		}
		$rid     = (int) substr( (string) $g['child_ref'], strlen( 'redemption:' ) );
		$user_id = (int) $g['wp_user_id'];
		$contact = (int) $g['contact_id'];
		try {
			$res = call_user_func( $this->lock, $user_id, function () use ( $grant_id, $actor_id, $reason, $rid, $user_id, $contact ) {
				$row = $this->store->find( $rid );
				if ( ! $row || (int) $row['customer_id'] !== $contact || (int) $row['wp_user_id'] !== $user_id ) {
					return array( 'ok' => false, 'code' => 'not_found' );
				}
				$data   = json_decode( (string) $row['data'], true );
				$data   = is_array( $data ) ? $data : array();
				$status = (string) $row['status'];
				if ( 'issued' === $status ) {
					$data['withdrawn'] = array( 'grant' => $grant_id, 'by' => $actor_id, 'at' => current_time( 'mysql', true ) );
					if ( ! $this->store->transition( $rid, \HVACB\Growth\RedemptionState::ISSUED, \HVACB\Growth\RedemptionState::VOID, array( 'data' => wp_json_encode( $data ) ) ) ) {
						return array( 'ok' => false, 'code' => 'in_use' ); // it moved while we were looking: leave it alone.
					}
				} elseif ( 'void' !== $status || (int) ( $data['withdrawn']['grant'] ?? 0 ) !== $grant_id ) {
					return array( 'ok' => false, 'code' => 'in_use' ); // applied, used, or void for another reason.
				}
				$ok = $this->repo->transition( $grant_id, RewardGrantPolicy::STATE_ISSUED, RewardGrantPolicy::STATE_WITHDRAWN, array(
					'cancel_reason' => $reason,
					'cancelled_by'  => $actor_id,
					'cancelled_at'  => current_time( 'mysql', true ),
				) );
				return array( 'ok' => $ok, 'code' => $ok ? '' : 'not_withdrawable' );
			} );
		} catch ( \RuntimeException $e ) {
			return array( 'ok' => false, 'code' => 'busy' );
		}
		if ( ! empty( $res['ok'] ) ) {
			AuditLog::record( 'gift_withdrawn', 'A reward gift that had not been used was withdrawn.', array( 'grant' => $grant_id, 'redemption' => $rid ), 'reward_grant', $grant_id );
		}
		return $res;
	}

	/**
	 * Take back any unused voucher a customer holds, whichever rule issued it. Owner tier only, reason required.
	 * A voucher that came from a gift is withdrawn through its gift so both records agree. A voucher the customer
	 * bought with points and a scratch prize are refused (see RewardGrantPolicy::voucher_withdraw_block()).
	 * The rule's own record is left alone, so a milestone is not paid out again.
	 *
	 * @return array{ok:bool,code:string}
	 */
	public function withdraw_voucher( int $redemption_id, int $actor_id, string $reason ): array {
		if ( ! self::is_owner_tier( $actor_id ) ) {
			return array( 'ok' => false, 'code' => 'forbidden' );
		}
		$reason = RewardGrantPolicy::clean_text( $reason, RewardGrantPolicy::MAX_NOTE );
		if ( '' === $reason ) {
			return array( 'ok' => false, 'code' => 'reason_required' );
		}
		$row = $this->store->find( $redemption_id );
		if ( ! $row || (int) $row['business_id'] !== (int) BusinessContext::business_id() ) {
			return array( 'ok' => false, 'code' => 'not_found' );
		}
		$key = (string) $row['redemption_key'];
		if ( 0 === strpos( $key, 'hvacb_gift_' ) ) {
			$grant = $this->repo->find_by_key( substr( $key, strlen( 'hvacb_gift_' ) ) );
			return $grant ? $this->withdraw( (int) $grant['id'], $actor_id, $reason ) : array( 'ok' => false, 'code' => 'not_withdrawable' );
		}
		$block = RewardGrantPolicy::voucher_withdraw_block( $row );
		if ( '' !== $block ) {
			return array( 'ok' => false, 'code' => $block );
		}
		$user_id = (int) $row['wp_user_id'];
		try {
			$res = call_user_func( $this->lock, $user_id, function () use ( $redemption_id, $actor_id, $reason ) {
				$fresh = $this->store->find( $redemption_id ); // re-read under the lock: it may have moved.
				if ( ! $fresh ) {
					return array( 'ok' => false, 'code' => 'not_found' );
				}
				$block = RewardGrantPolicy::voucher_withdraw_block( $fresh );
				if ( '' !== $block ) {
					return array( 'ok' => false, 'code' => $block );
				}
				$data              = json_decode( (string) $fresh['data'], true );
				$data              = is_array( $data ) ? $data : array();
				$data['withdrawn'] = array( 'grant' => 0, 'by' => $actor_id, 'at' => current_time( 'mysql', true ), 'reason' => $reason );
				$ok                = $this->store->transition( $redemption_id, \HVACB\Growth\RedemptionState::ISSUED, \HVACB\Growth\RedemptionState::VOID, array( 'data' => wp_json_encode( $data ) ) );
				return array( 'ok' => $ok, 'code' => $ok ? '' : 'in_use' ); // lost the race to a booking: leave it alone.
			} );
		} catch ( \RuntimeException $e ) {
			return array( 'ok' => false, 'code' => 'busy' );
		}
		if ( ! empty( $res['ok'] ) ) {
			AuditLog::record( 'voucher_withdrawn', 'An unused voucher was withdrawn by the business.', array( 'redemption' => $redemption_id ), 'redemption', $redemption_id );
		}
		return $res;
	}

	/* ------------------------------------------------------------ background */

	public static function schedule_retry( int $in_seconds = 120 ): void {
		if ( ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + max( 60, $in_seconds ), self::RETRY_HOOK );
		}
	}

	/**
	 * The retry job: a small bounded batch of due gifts. Nothing runs while gifts are switched off, and a
	 * job that finds nothing due schedules nothing, so an idle site pays no recurring cost.
	 */
	public static function process_due(): void {
		$svc      = Services::grants();
		$business = (int) BusinessContext::business_id();
		$stale    = gmdate( 'Y-m-d H:i:s', time() - self::STALE_SECS );
		$on       = self::enabled();
		foreach ( $svc->repo->due( $business, self::MAX_ATTEMPTS, $stale, 10 ) as $row ) {
			if ( ! $on && 'challenge' !== (string) $row['source_type'] ) {
				continue; // Give a reward is off: only challenge prizes keep being delivered
			}
			if ( RewardGrantPolicy::STATE_ISSUING === $row['state'] ) {
				$svc->reconcile( (int) $row['id'] );
			} else {
				$svc->deliver( (int) $row['id'] );
			}
		}
		if ( $svc->repo->due( $business, self::MAX_ATTEMPTS, $stale, 1 ) ) {
			self::schedule_retry( 300 );
		}
	}

	public function repository(): RewardGrantRepository {
		return $this->repo;
	}
}
