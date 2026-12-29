<?php
namespace HVACB\Growth;

use HVACB\Loyalty\Services;
use HVACB\Plans\PlanService;
use HVACB\Marketing\MarketingSync;
use HVACB\Booking\BookingRules;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

/** One return incentive per last completed-paid service cycle. */
final class WinBackEngine {
    const HOOK = 'hvacb_winback_daily';
    const CURSOR = 'hvacb_winback_cursor';

    public static function register(): void {
        add_action( self::HOOK, array( __CLASS__, 'daily' ) );
        add_action( 'init', static function () {
            if ( self::ready() && ! wp_next_scheduled( self::HOOK ) ) {
                wp_schedule_event( time() + 180, 'daily', self::HOOK );
            }
        } );
    }

    private static function ready(): bool {
        $s = ReferralAttribution::settings();
        return $s['winback_enabled'] &&
            \HVACB\Growth\RewardsService::enabled() && MarketingSync::active() &&
            '' !== $s['winback_reward_id'] &&
            \HVACB\Marketing\EngagementCoordinator::signal_readiness(
                'winback', \HVACB\Marketing\EngagementCoordinator::WINBACK_HOOK
            )['ready']; // Do not issue offers that cannot reach the customer.
    }

    public static function daily(): void {
        if ( ! self::ready() ) { return;
        }
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        $cursor = (string) get_option( self::CURSOR, '' );
        $table = $wpdb->prefix . 'hvacb_bookings';
        // Stable paged batches; no full-table customer scan in one cron request.
        $emails = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT customer_email FROM {$table}
             WHERE business_id=%d AND customer_email > %s AND customer_email <> ''
               AND is_test=0 AND status='success'
               AND fulfilment_status='completed' AND payment_state='paid'
             ORDER BY customer_email ASC LIMIT 100", $bid, $cursor
        ) ) ?: array();
        foreach ( $emails as $email ) {
            if ( is_email( $email ) && ! BookingRules::is_sentinel( $email ) ) {
                self::check( strtolower( trim( $email ) ) );
            }
        }
        update_option( self::CURSOR, count( $emails ) < 100 ? '' : (string) end( $emails ), false );
    }

    public static function check( string $email ): array {
        $s = ReferralAttribution::settings();
        if ( ! self::ready() || ! is_email( $email ) ) {
            return array( 'eligible' => false, 'reason' => 'program_disabled' );
        }
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        $table = $wpdb->prefix . 'hvacb_bookings';
        $last = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,crm_contact_id,completed_at,customer_email FROM {$table}
             WHERE business_id=%d AND customer_email=%s AND is_test=0 AND status='success'
               AND fulfilment_status='completed' AND payment_state='paid'
               AND paid_minor>0 ORDER BY completed_at DESC,id DESC LIMIT 1", $bid, $email
        ), ARRAY_A );
        if ( ! $last ) { return array( 'eligible' => false, 'reason' => 'no_completed_paid_service' );
        }
        $state = MarketingSync::state_for( $email );
        $future = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE business_id=%d AND customer_email=%s AND is_test=0
             AND status='success' AND appointment_date >= %s
             AND fulfilment_status <> 'completed'", $bid, $email, wp_date( 'Y-m-d' )
        ) ) > 0;
        $case = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_feedback f
             INNER JOIN {$table} b ON b.crm_contact_id=f.contact_id AND f.contact_id>0
             WHERE b.business_id=%d AND b.customer_email=%s AND f.status IN ('new','open','in_progress')",
            $bid, $email
        ) ) > 0;
        $plan = false;
        if ( PlanService::enabled() ) {
            foreach ( PlanService::customer_views( $email ) as $view ) {
                if ( ! empty( $view['usable'] ) && (int) ( $view['balance'] ?? 0 ) > 0 ) { $plan = true;
                }
            }
        }
        $key = 'hvacb_winback_' . absint( get_option( 'hvacb_business_id', 1 ) ) . '_' . (int) $last['id'];
        $events = new GrowthEventRepository();
        $decision = WinBackEligibility::decide( array(
            'verified' => ! empty( $state['verified'] ),
            'subscribed' => ! empty( $state['subscribed'] ),
            'future_booking' => $future,
            'open_case' => $case,
            'plan_active' => $plan,
            'already_rewarded' => (bool) $events->find_by_key( $key ),
            'last_completed_paid_date' => substr( (string) $last['completed_at'], 0, 10 ),
        ), wp_date( 'Y-m-d' ), $s['winback_days'] );
        if ( ! $decision['eligible'] ) { return $decision;
        }

        $rewards = (array) \HVACB\Growth\RewardsService::configuration()['rewards'];
        $reward = null;
        foreach ( $rewards as $item ) {
            if ( (string) $item['id'] === $s['winback_reward_id'] && ! empty( $item['active'] ) &&
                empty( $item['claimable'] ) ) { $reward = $item;
            }
        }
        if ( ! $reward ) { return array( 'eligible' => false, 'reason' => 'reward_not_configured' );
        }
        $booking_id = (int) $last['id'];
        $dir = new CustomerDirectory();
        $contact = (int) ( $last['crm_contact_id'] ?? 0 );
        if ( $contact < 1 ) {
            $uid = (int) $dir->user_id_for_email( $email );
            if ( $uid > 0 ) { $contact = (int) $dir->contact_id_for_user( $uid );
            }
        }
        if ( $contact < 1 ) { return array( 'eligible' => false, 'reason' => 'customer_identity_not_linked' );
        }
        $prior = $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(created_at) FROM {$wpdb->prefix}hvacb_growth_events
             WHERE customer_id=%d AND rule_id='winback_return'
               AND status NOT IN ('void_refunded','void_cancelled')", $contact
        ) );
        if ( $prior && strtotime( (string) $prior . ' UTC' ) > time() - $s['winback_cooldown'] * DAY_IN_SECONDS ) {
            return array( 'eligible' => false, 'reason' => 'winback_cooldown' );
        }
        $repo = new \HVACB\Booking\BookingRepository();
        $link = $repo->order_link( $booking_id );
        if ( (int) ( $link['paid_event_fired'] ?? 0 ) !== 1 || (int) ( $link['order_id'] ?? 0 ) < 1 ) {
            return array( 'eligible' => false, 'reason' => 'payment_not_reconciled' );
        }
        $id = $events->create( array(
            'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
            'event_key' => $key, 'event_type' => 'booking_milestone',
            'customer_id' => $contact, 'source_id' => $booking_id,
            'rule_id' => 'winback_return', 'status' => 'pending_reward', 'points' => 0,
            'data' => wp_json_encode( array(
                'order_id' => (int) $link['order_id'], 'reward' => $s['winback_reward_id'],
                'winback_last_completed_id' => $booking_id,
            ) ),
        ) );
        if ( $id ) {
            Services::engine()->process_pending_for_contact( $contact );
            $issued = ( new RedemptionStore() )->find_by_key( $key );
            $event = $events->find_by_key( $key );
            if ( $issued && 'issued' === (string) $issued['status'] &&
                $event && 'processed' === (string) $event['status'] ) {
                WinBackDelivery::queue( $email, $key, $booking_id );
            }
        }
        return array( 'eligible' => true, 'reason' => $id ? 'reward_queued' : 'already_queued' );
    }
}
