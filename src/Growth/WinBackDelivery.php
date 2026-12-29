<?php
namespace HVACB\Growth;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

use HVACB\Marketing\MarketingSync;
use HVACB\Plans\PlanService;
use HVACB\Core\BusinessContext;

/**
 * MailerPress receives a custom trigger ONLY after a native voucher exists and
 * the customer still satisfies consent and booking suppression immediately
 * before dispatch. No independent email transport is introduced.
 */
final class WinBackDelivery {
    const HOOK = 'hvacb_winback_dispatch';

    public static function register(): void {
        add_action( self::HOOK, array( __CLASS__, 'dispatch' ), 10, 3 );
        // Voucher may be issued later when a CRM contact gets a portal account.
        add_action( 'hvacb_reward_issued', array( __CLASS__, 'on_reward_issued' ), 80, 1 );
    }

    public static function on_reward_issued( int $redemption_id ): void {
        if ( $redemption_id < 1 ) { return;
        }
        $redemption = ( new RedemptionStore() )->find( $redemption_id );
        $key = (string) ( $redemption['redemption_key'] ?? '' );
        if ( 0 !== strpos( $key, 'hvacb_winback_' ) ) { return;
        }
        $event = ( new GrowthEventRepository() )->find_by_key( $key );
        if ( ! $event || (int) $event['source_id'] < 1 ) { return;
        }
        $booking = ( new \HVACB\Booking\BookingRepository() )->find( (int) $event['source_id'] );
        if ( $booking && is_email( $booking['customer_email'] ) ) {
            self::queue( strtolower( (string) $booking['customer_email'] ),
                $key, (int) $booking['id'] );
        }
    }

    public static function queue( string $email, string $event_key, int $last_booking ): void {
        if ( ! wp_next_scheduled( self::HOOK, array( $email, $event_key, $last_booking ) ) ) {
            wp_schedule_single_event( time() + 60, self::HOOK, array( $email, $event_key, $last_booking ) );
        }
    }

    public static function dispatch( string $email, string $event_key, int $last_booking ): void {
        $settings = ReferralAttribution::settings();
        if ( ! $settings['winback_enabled'] || ! \HVACB\Growth\RewardsService::enabled() ||
            ! MarketingSync::active() || ! is_email( $email ) || $last_booking < 1 ) { return;
        }

        // Native reward settings control issuing; the single Engagement
        // Coordinator controls marketing permission, linked workflow, and
        // duplicate listeners. A reward may exist even if no email is approved.
        $gate = \HVACB\Marketing\EngagementCoordinator::signal_readiness(
            'winback', \HVACB\Marketing\EngagementCoordinator::WINBACK_HOOK
        );
        if ( ! $gate['ready'] ) { return;
        }
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        $events = new GrowthEventRepository();
        $event = $events->find_by_key( $event_key );
        if ( ! $event || 'processed' !== (string) $event['status'] ||
            (int) ( $event['business_id'] ?? 0 ) !== $bid ||
            (int) $event['source_id'] !== $last_booking ) { return;
        }
        $meta = json_decode( (string) $event['data'], true );
        if ( ! is_array( $meta ) || ! empty( $meta['winback_signal_at'] ) ) { return;
        }

        $voucher = ( new RedemptionStore() )->find_by_key( $event_key );
        if ( ! $voucher || 'issued' !== (string) $voucher['status'] ||
            (int) ( $voucher['business_id'] ?? 0 ) !== $bid ||
            (int) $voucher['booking_id'] > 0 ) { return;
        }
        $voucher_data = json_decode( (string) $voucher['data'], true );
        if ( is_array( $voucher_data ) && \HVACB\Growth\RewardIssuer::expired( $voucher_data ) ) { return;
        }

        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $last = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, completed_at FROM {$bookings}
             WHERE business_id=%d AND customer_email=%s AND is_test=0 AND status='success'
             AND fulfilment_status='completed' AND payment_state='paid' AND paid_minor>0
             ORDER BY completed_at DESC,id DESC LIMIT 1", $bid, $email
        ), ARRAY_A );
        if ( ! $last || (int) $last['id'] !== $last_booking ) { return;
        }
        $future = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$bookings} WHERE business_id=%d AND customer_email=%s AND is_test=0
             AND status='success' AND appointment_date >= %s
             AND fulfilment_status<>'completed'", $bid, $email, wp_date( 'Y-m-d' )
        ) ) > 0;
        $cases = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_feedback f
             INNER JOIN {$bookings} b ON b.crm_contact_id=f.contact_id AND f.contact_id>0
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
        $subscription = MarketingSync::state_for( $email );
        $decision = WinBackEligibility::decide( array(
            'verified' => ! empty( $subscription['verified'] ),
            'subscribed' => ! empty( $subscription['subscribed'] ),
            'future_booking' => $future,
            'open_case' => $cases,
            'plan_active' => $plan,
            'already_rewarded' => false,
            'last_completed_paid_date' => substr( (string) $last['completed_at'], 0, 10 ),
        ), wp_date( 'Y-m-d' ), $settings['winback_days'] );
        if ( ! $decision['eligible'] ) { return;
        }

        // MailerPress registers its custom hook listener only for ENABLED
        // workflows. Do not permanently mark the signal when that listener is
        // absent (e.g. during a failed enable or an early boot request).
        // This is a handoff guard, NOT proof of downstream email delivery.
        if ( ! has_action(
            'mailerpress_custom_hvacb_winback_ready',
            array( \MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger::class, 'handleCustomHook' )
        ) ) { return;
        }

        // Mark signal before firing. A retry must never trigger a second email.
        $meta['winback_signal_at'] = current_time( 'mysql', true );
        if ( ! $events->update( (int) $event['id'],
            array( 'data' => wp_json_encode( $meta ) ) ) ) { return;
        }
        // The verified MailerPress 2.2 Custom Hook trigger accepts an email.
        // Only owner-enabled workflow/transport processes this signal.
        do_action( 'mailerpress_custom_hvacb_winback_ready', $email );
    }
}
