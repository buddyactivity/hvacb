<?php
namespace HVACB\Growth;

use HVACB\Loyalty\MilestoneRules;
use HVACB\Loyalty\PointsLedger;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Turns "something happened" into points, once. Each award is a row in the
 * growth events table with a unique key; points wait as `pending_user` until
 * the customer has a portal account, then post to the ledger.
 *
 * Triggers: an order settling (booking points and visit milestones), portal
 * access granted (account created, profile completed), a profile update, and
 * submitted feedback. Reward-type milestones wait as `pending_reward` until the
 * customer has an account, then fire `hvacb_milestone_reward_ready` for RewardIssuer.
 */
class GrowthEngine {
	const PENDING_USER   = 'pending_user';
	const PROCESSED      = 'processed';
	const PENDING_REWARD = 'pending_reward';

	/** @var PointsLedger */ private $ledger;
	/** @var GrowthEventRepository */ private $events;
	/** @var CustomerDirectory */ private $directory;

	public function __construct( PointsLedger $ledger, GrowthEventRepository $events, CustomerDirectory $directory ) {
		$this->ledger    = $ledger;
		$this->events    = $events;
		$this->directory = $directory;
	}

	public static function register( self $engine ) {
		add_action( 'hvacb_order_settled', array( $engine, 'on_order_settled' ), 20, 1 );
		add_action( 'hvacb_booking_completed', array( $engine, 'on_booking_completed' ), 20, 1 );
		\HVACB\Loyalty\PointsExpiry::register();
		add_action( 'bit_crm/client_portal_access_granted', array( $engine, 'on_portal_access_granted' ), 10, 2 );
		add_action( 'hvacb_contact_email_confirmed', array( $engine, 'on_contact_email_confirmed' ), 10, 3 );
		add_action( 'profile_update', array( $engine, 'on_profile_updated' ), 30, 1 );
		add_action( 'hvacb_customer_feedback_submitted', array( $engine, 'on_feedback_submitted' ), 30, 1 );
	}

	/**
	 * The Bit CRM contact saved on the booking. A customer who booked without a portal account still has
	 * one, and their points wait for it as `pending_user` until the account exists.
	 */
	private function booking_contact( $booking_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT crm_contact_id FROM {$wpdb->prefix}hvacb_bookings WHERE id = %d", (int) $booking_id ) );
	}

	/**
	 * @param array $s booking_id, order_id, contact_id, paid_minor, tax_minor, visits
	 */
	public function on_order_settled( array $s ) {
		if ( ! RewardsService::enabled() ) {
			return;
		}
		// An order settled at zero (fully covered by a plan, or fully discounted by a reward) paid
		// nothing, so it earns no points and is not a qualifying visit for milestones.
		if ( (int) ( $s['paid_minor'] ?? 0 ) < 1 ) {
			return;
		}
		$contact = (int) ( $s['contact_id'] ?? 0 );
		$booking = (int) ( $s['booking_id'] ?? 0 );
		if ( $contact < 1 && $booking > 0 ) {
			$contact = $this->booking_contact( $booking );
		}
		if ( $contact < 1 || $booking < 1 ) {
			return;
		}
		if ( RewardsService::earn_on_completion() ) {
			if ( ! $this->is_completed( $booking ) ) {
				return; // the award is made when the service is marked completed
			}
			$s['visits'] = $this->qualifying_visits( $booking );
		}
		$this->earn_for_booking( $s, $contact, $booking );
	}

	/** Points and milestones for one qualifying booking. Safe to call twice: every award has a unique key. */
	private function earn_for_booking( array $s, $contact, $booking ) {
		if ( ! RewardsService::plan_purchase_points() && $this->is_plan_purchase( $booking ) ) {
			return; // a plan is sold, not a visit: it earns nothing unless the owner allows it
		}
		$paid_minor = (int) ( $s['paid_minor'] ?? 0 );
		$tax_minor = (int) ( $s['tax_minor'] ?? 0 );
		$selected = (array) RewardsService::configuration()['earning_variations'];
		if ( $selected ) {
			$lines = ( new \HVACB\Booking\BookingRepository() )->items( (int) $booking );
			$paid_minor = \HVACB\Loyalty\RewardEligibility::paid_portion( $paid_minor, $tax_minor, $lines, $selected );
			$tax_minor = 0;
		}
		$points = RewardsService::points_for_order( $paid_minor, $tax_minor );
		if ( $points > 0 ) {
			$this->award( $contact, 'booking_completed_' . $booking, 'booking_completed', $booking, $points, 'booking_points', array( 'order_id' => (int) ( $s['order_id'] ?? 0 ) ) );
		}
		$rules = MilestoneRules::sanitize( RewardsService::milestones() );
		foreach ( MilestoneRules::due( $rules, (int) ( $s['visits'] ?? 0 ), array() ) as $rule ) {
			$key  = 'milestone_' . $contact . '_' . substr( hash( 'sha256', $rule['key'] ), 0, 16 );
			$data = array( 'milestone' => $rule['key'], 'label' => $rule['label'], 'visit' => $rule['at_visit'], 'order_id' => (int) ( $s['order_id'] ?? 0 ) );
			if ( MilestoneRules::POINTS === $rule['type'] ) {
				$this->award( $contact, $key, 'booking_milestone', $booking, (int) $rule['points'], 'milestone_' . $rule['visit'], $data );
			} else {
				$data['reward'] = $rule['reward'];
				$this->record_reward( $contact, $key, $booking, $rule, $data );
			}
		}
	}

	/** The service was marked completed. If its order is already settled, the points that were waiting are given now. */
	public function on_booking_completed( $b ) {
		if ( ! is_array( $b ) || ! RewardsService::enabled() || ! RewardsService::earn_on_completion() ) {
			return;
		}
		$booking = (int) ( $b['id'] ?? 0 );
		global $wpdb;
		$link = $booking ? $wpdb->get_row( $wpdb->prepare( "SELECT order_id, paid_event_fired FROM {$wpdb->prefix}hvacb_order_links WHERE booking_id = %d ORDER BY id DESC LIMIT 1", $booking ), ARRAY_A ) : null;
		if ( ! $link || 1 !== (int) $link['paid_event_fired'] ) {
			return; // not settled yet: settlement will give the points
		}
		$user    = (int) $this->directory->user_id_for_email( (string) ( $b['customer_email'] ?? '' ) );
		$contact = $user ? (int) $this->directory->contact_id_for_user( $user ) : 0;
		if ( $contact < 1 && $booking > 0 ) {
			$contact = $this->booking_contact( $booking ); // no portal account yet: the points wait for it
		}
		$paid    = (int) ( $b['paid_minor'] ?? 0 );
		if ( $contact < 1 || $paid < 1 ) {
			return;
		}
		$this->earn_for_booking( array(
			'booking_id' => $booking, 'order_id' => (int) $link['order_id'], 'contact_id' => $contact,
			'paid_minor' => $paid, 'tax_minor' => (int) ( $b['tax_minor'] ?? 0 ), 'visits' => $this->qualifying_visits( $booking ),
		), $contact, $booking );
	}

	private function is_completed( $booking_id ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings WHERE id = %d AND fulfilment_status = 'completed' AND completed_at IS NOT NULL", (int) $booking_id ) );
	}

	/** This customer's completed, paid visits including this one. */
	private function qualifying_visits( $booking_id ) {
		global $wpdb;
		$p     = $wpdb->prefix;
		$email = (string) $wpdb->get_var( $wpdb->prepare( "SELECT customer_email FROM {$p}hvacb_bookings WHERE id = %d", (int) $booking_id ) );
		$n     = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$p}hvacb_order_links l JOIN {$p}hvacb_bookings b ON b.id = l.booking_id
			 WHERE l.paid_event_fired = 1 AND b.customer_email = %s AND b.is_test = 0 AND b.fulfilment_status = 'completed' AND b.paid_minor > 0 AND b.id <> %d", $email, (int) $booking_id ) );
		return $n + 1;
	}

	/** Whether the booking sells a service pack or membership (a service that grants a plan). */
	private function is_plan_purchase( $booking_id ) {
		if ( ! class_exists( '\HVACB\Plans\PlanStore' ) ) {
			return false;
		}
		foreach ( ( new \HVACB\Booking\BookingRepository() )->items( (int) $booking_id ) as $item ) {
			if ( \HVACB\Plans\PlanStore::granted_by( (int) ( $item['product_id'] ?? 0 ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function on_portal_access_granted( $contact, $email = '' ) {
		if ( ! RewardsService::enabled() ) {
			return;
		}
		$contact_id = is_object( $contact ) && isset( $contact->id ) ? absint( $contact->id ) : absint( $contact );
		$email      = $email ?: ( is_object( $contact ) && isset( $contact->email ) ? (string) $contact->email : $this->directory->contact_email( $contact_id ) );
		$user_id    = $this->directory->user_id_for_email( $email );
		if ( $contact_id && $user_id ) {
			$this->award_user_event( $user_id, 'account_created' );
			$user = get_userdata( $user_id );
			if ( $user && $this->profile_is_complete( $user ) ) {
				$this->award_user_event( $user_id, 'profile_completed' );
			}
		}
		if ( $contact_id ) {
			$this->process_pending_for_contact( $contact_id );
		}
	}

	/**
	 * The customer confirmed their email and Bit CRM now has one contact for it. Points that were waiting on
	 * the old, email-less contacts move there, and post at once if the customer has a portal account.
	 * Confirming alone earns nothing: without an account the points keep waiting.
	 */
	public function on_contact_email_confirmed( $contact_id, $email = '', $merged = array() ) {
		if ( ! RewardsService::enabled() || ! absint( $contact_id ) ) {
			return;
		}
		$this->events->move_pending( (array) $merged, $contact_id );
		$this->process_pending_for_contact( absint( $contact_id ) );
	}

	public function on_profile_updated( $user_id ) {
		$user = get_userdata( absint( $user_id ) );
		if ( RewardsService::enabled() && $user && $this->profile_is_complete( $user ) ) {
			$this->award_user_event( $user->ID, 'profile_completed' );
		}
	}

	public function on_feedback_submitted( $user_id ) {
		if ( RewardsService::enabled() && absint( $user_id ) ) {
			$this->award_user_event( absint( $user_id ), 'review_feedback' );
		}
	}

	private function profile_is_complete( $user ) {
		return ! empty( $user->first_name ) && ! empty( $user->last_name ) && ! empty( $user->user_email );
	}

	private function award_user_event( $user_id, $rule_key ) {
		$points  = RewardsService::earning_event_points( $rule_key );
		$contact = $this->directory->contact_id_for_user( $user_id );
		if ( $points < 1 || ! $contact ) {
			return;
		}
		$this->award( $contact, $rule_key . '_' . $user_id, $rule_key, $user_id, $points, $rule_key, array( 'user_id' => $user_id ) );
	}

	/** Create the event once, then try to post it. Safe to call repeatedly. */
	public function award( $contact_id, $event_key, $type, $source_id, $points, $rule_id, array $data = array() ) {
		$existing = $this->events->find_by_key( $event_key );
		if ( ! $existing ) {
			$this->events->create( array(
				'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
				'event_key'   => $event_key,
				'event_type'  => $type,
				'customer_id' => (int) $contact_id,
				'source_id'   => (int) $source_id,
				'rule_id'     => $rule_id,
				'status'      => self::PENDING_USER,
				'points'      => (int) $points,
				'data'        => wp_json_encode( $data ),
			) );
			$existing = $this->events->find_by_key( $event_key ); // also covers a concurrent insert
		}
		return $existing ? $this->process( $existing ) : false;
	}

	private function record_reward( $contact_id, $event_key, $source_id, array $rule, array $data ) {
		if ( $this->events->find_by_key( $event_key ) ) {
			return;
		}
		$this->events->create( array(
			'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
			'event_key'   => $event_key,
			'event_type'  => 'booking_milestone',
			'customer_id' => (int) $contact_id,
			'source_id'   => (int) $source_id,
			'rule_id'     => 'reward_' . $rule['visit'],
			'status'      => self::PENDING_REWARD,
			'points'      => 0,
			'data'        => wp_json_encode( $data ),
		) );
		$event = $this->events->find_by_key( $event_key );
		if ( $event ) {
			$this->release_reward( $event );
		}
	}

	/** Hand a milestone reward to the issuer once the customer has an account. */
	private function release_reward( array $event ) {
		$state = \HVACB\Loyalty\BookingPointIntegrity::pending_state( $event );
		if ( in_array( $state, array( 'refund', 'refund_partial', 'cancelled' ), true ) ) {
			$this->events->update( $event['id'], array(
				'status' => 'refund_partial' === $state ? 'held_refund_review' : ( 'refund' === $state ? 'void_refunded' : 'void_cancelled' ),
			) );
			return false;
		}
		if ( 'eligible' !== $state ) { return false;
		}
		$user_id = $this->directory->user_id_for_email( $this->directory->contact_email( $event['customer_id'] ) );
		if ( ! $user_id ) {
			return false; // waits as pending_reward
		}
		$data = json_decode( (string) $event['data'], true );
		$data = is_array( $data ) ? $data : array();
		$handled = false;
		$unified_id = (string) ( $data['rule'] ?? '' );
		if ( '' !== $unified_id ) {
			foreach ( \HVACB\Loyalty\UnifiedRuleStore::all() as $rule ) {
				if ( $rule['id'] !== $unified_id || 'scratch' !== $rule['delivery'] ) { continue;
				}
				$handled = true;
				$created = \HVACB\Loyalty\ScratchService::issue_for_entitlement(
					(int) $event['customer_id'], (int) $user_id, (int) $event['source_id'],
					(string) ( $data['reward'] ?? '' ), (string) $event['event_key'], $rule
				);
				if ( ! $created ) { return false; // keep original event pending; never claim card delivered.
				}
				break;
			}
		}
		if ( ! $handled ) {
			do_action( 'hvacb_milestone_reward_ready', (int) $event['customer_id'], $user_id, (string) ( $data['reward'] ?? '' ), (string) $event['event_key'] );
		}
		$this->events->update( $event['id'], array( 'wp_user_id' => $user_id, 'status' => self::PROCESSED, 'processed_at' => current_time( 'mysql', true ) ) );
		return true;
	}

	public function process_pending_for_contact( $contact_id ) {
		$done = 0;
		foreach ( $this->events->pending_for_contact( $contact_id ) as $event ) {
			if ( self::PENDING_USER === $event['status'] && $this->process( $event ) ) {
				$done++;
			} elseif ( self::PENDING_REWARD === $event['status'] && $this->release_reward( $event ) ) {
				$done++;
			}
		}
		return $done;
	}

	/** Post one event to the ledger when the customer has an account. */
	public function process( array $event ) {
		if ( self::PROCESSED === $event['status'] ) {
			return true;
		}
		if ( self::PENDING_USER !== $event['status'] || (int) $event['points'] < 1 ) {
			return false;
		}
		$user_id = $this->directory->user_id_for_email( $this->directory->contact_email( $event['customer_id'] ) );
		if ( ! $user_id ) {
			return false; // stays pending until the portal account exists
		}
		$result = \HVACB\Loyalty\BookingPointIntegrity::post_pending(
			$event, (int) $user_id, $this->ledger, $this->events
		);
		if ( empty( $result['ok'] ) ) { return false;
		}
		$added = ! empty( $result['added'] );
		if ( $added && in_array( $event['event_type'], array( 'booking_completed', 'booking_milestone' ), true ) ) {
			do_action( 'hvacb_points_posted', $user_id, (int) $event['points'], (string) $event['event_type'], (int) $event['source_id'], (int) $event['id'] ); // source = the booking
		}
		if ( $added && in_array( $event['event_type'], array( 'account_created', 'profile_completed' ), true ) ) {
			do_action( 'hvacb_account_points_posted', $user_id, (int) $event['points'], (string) $event['event_type'], (int) $event['id'] );
		}
		return true;
	}
}
