<?php
/**
 * WordPress event and cron adapter for one combined booking-points email.
 * Controlled by the hvacb_points_digest_v1 option (seeded ON at first activation). Only bookings
 * completed after its activated_at time are summarised, so switching it on never emails history.
 */
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingRules;
use HVACB\Loyalty\Services;
use HVACB\Loyalty\UnifiedRuleStore;
use HVACB\Marketing\CampaignBuilder;

defined( 'ABSPATH' ) || exit;

final class PointsDigestBridge {
    public const OPTION = 'hvacb_points_digest_v1';
    public const CRON = 'hvacb_points_digest_send';
    private const QUIET_SECONDS = 180;

    public static function enabled(): bool {
        $opt = get_option( self::OPTION, array() );
        return is_array( $opt ) && ! empty( $opt['enabled'] )
            && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
                (string) ( $opt['activated_at'] ?? '' ) ) === 1;
    }
    private static function activation(): string {
        $opt = get_option( self::OPTION, array() );
        return is_array( $opt ) ? (string) ( $opt['activated_at'] ?? '' ) : '';
    }
    public static function register(): void {
        add_action( 'hvacb_points_posted', array( __CLASS__, 'on_points_posted' ), 40, 5 );
        add_action( 'hvacb_booking_completed', array( __CLASS__, 'on_booking_completed' ), 65, 1 );
        add_action( 'hvacb_crm_synced', array( __CLASS__, 'on_booking_wakeup' ), 65, 1 );
        add_action( 'hvacb_order_settlement_committed', array( __CLASS__, 'on_booking_wakeup' ), 65, 1 );
        add_action( self::CRON, array( __CLASS__, 'run_scheduled' ), 10, 2 );
        // No cron tasks are scheduled on registration.
    }
    public static function on_points_posted( $user_id, $points, $event_type, $booking_id, $event_id = 0 ): void {
        if ( ! self::enabled() || (int) $points < 1 || (int) $event_id < 1
            || ! in_array( (string) $event_type, array( 'booking_completed', 'booking_milestone' ), true ) ) { return;
        }
        self::queue( (int) $booking_id );
    }
    public static function on_booking_completed( $booking ): void {
        if ( self::enabled() && is_array( $booking ) ) { self::queue( (int) ( $booking['id'] ?? 0 ) );
        }
    }
    public static function on_booking_wakeup( $booking_id ): void {
        if ( self::enabled() ) { self::queue( (int) $booking_id );
        }
    }
    private static function notices( int $booking_id ): array {
        global $wpdb;
        return (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT kind FROM {$wpdb->prefix}hvacb_notice_log WHERE booking_id=%d
              AND (kind LIKE %s OR kind=%s) LIMIT 201",
            $booking_id, 'points_earned:%', 'points_earned'
        ) );
    }
    /** Event handlers queue only; they never email within a transaction. */
    public static function queue( int $booking_id, int $delay = self::QUIET_SECONDS, int $failures = 0 ): bool {
        if ( ! self::enabled() || $booking_id < 1 ) { return false;
        }
        $b = ( new BookingRepository() )->find( $booking_id );
        if ( ! is_array( $b ) || ! empty( $b['is_test'] ) || ! empty( $b['is_enquiry'] )
            || 'success' !== (string) ( $b['status'] ?? '' )
            || 'completed' !== (string) ( $b['fulfilment_status'] ?? '' )
            || (string) ( $b['completed_at'] ?? '' ) <= self::activation()
            || self::notices( $booking_id ) ) { return false;
        }
        $args = array( $booking_id, max( 0, $failures ) );
        if ( wp_next_scheduled( self::CRON, $args ) ) { return true;
        }
        return (bool) wp_schedule_single_event( time() + max( 60, $delay ), self::CRON, $args );
    }
    /** Production worker and QA use the same read-only planning method. */
    public static function inspect( int $booking_id, ?string $activationOverride = null ): array {
        if ( $booking_id < 1 ) { return array( 'state' => 'skip', 'reason' => 'invalid_booking' );
        }
        $repo = new BookingRepository();
        $b = $repo->find( $booking_id );
        if ( ! is_array( $b ) ) { return array( 'state' => 'skip', 'reason' => 'missing_booking' );
        }
        $link = $repo->order_link( $booking_id );
        $b['order_id'] = (int) ( $link['order_id'] ?? 0 );
        $b['paid_event_fired'] = (int) ( $link['paid_event_fired'] ?? 0 );
        global $wpdb;
        $events = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}hvacb_growth_events WHERE source_id=%d
              AND event_type IN ('booking_completed','booking_milestone') ORDER BY id ASC LIMIT 201",
            $booking_id
        ), ARRAY_A );
        if ( ! is_array( $events ) ) { return array( 'state' => 'skip', 'reason' => 'events_query_failed' );
        }
        $names = array();
        foreach ( UnifiedRuleStore::all() as $r ) {
            if ( ! empty( $r['id'] ) && ! empty( $r['name'] ) ) { $names[ (string) $r['id'] ] = (string) $r['name'];
            }
        }
        return PointsDigestPlanner::decide( $b, $events, self::notices( $booking_id ),
            absint( get_option( 'hvacb_business_id', 1 ) ),
            $activationOverride ?? self::activation(), gmdate( 'Y-m-d H:i:s' ),
            $names, self::QUIET_SECONDS );
    }
    public static function run_scheduled( $booking_id, $failures = 0 ): void {
        if ( ! self::enabled() ) { return;
        }
        $id = (int) $booking_id;
        if ( $id < 1 ) { return;
        }
        $plan = self::inspect( $id );
        $action = PointsDigestWorkerPolicy::next( $plan );
        if ( 'schedule_once' === (string) ( $action['action'] ?? '' ) ) {
            self::queue( $id, (int) ( $action['after_seconds'] ?? 180 ), (int) $failures );
            return;
        }
        if ( 'attempt_one_send' !== (string) ( $action['action'] ?? '' ) ) { return;
        }
        if ( empty( BookingMail::settings()['points_earned'] ) ) { return;
        }
        $b = ( new BookingRepository() )->find( $id );
        if ( ! is_array( $b ) || ! is_email( (string) ( $b['customer_email'] ?? '' ) )
            || BookingRules::is_sentinel( (string) ( $b['customer_email'] ?? '' ) ) ) { return;
        }
        $user_id = (int) ( $plan['user_id'] ?? 0 );
        $actual = get_user_by( 'email', (string) $b['customer_email'] );
        if ( ! $actual || (int) $actual->ID !== $user_id ) { return;
        }
        try {
            $balance = (int) Services::ledger()->balance( $user_id );
            $mail = PointsDigestRenderer::render( $plan, (string) $b['booking_id'],
                (string) $b['customer_name'], $balance . ' points' );
        } catch ( \Throwable $e ) {
            error_log( '[HVACB] Combined points mail not renderable for booking #' . $id );
            return;
        }
        // Delegate atomic notice claim/release to the current booking mailer.
        // Never revive an email that another filter has taken over or cancelled.
        $override = static function ( $existing, $kind ) use ( $mail ) {
            if ( 'points_earned' !== $kind || ! is_array( $existing ) ) { return $existing;
            }
            return array( 'subject' => $mail['subject'], 'html' =>
                TransactionalLayout::wrap( CampaignBuilder::brand(), $mail['subject'], $mail['html'] ) );
        };
        add_filter( 'hvacb_booking_email', $override, 999999, 2 );
        try {
            $ok = BookingMail::send( 'points_earned', $b, 'booking_summary_v1', array(
                'points_text' => (string) $plan['total_points'] . ' points',
                'balance_text' => $balance . ' points',
            ) );
        } finally {
            remove_filter( 'hvacb_booking_email', $override, 999999 );
        }
        if ( $ok || self::notices( $id ) ) { return;
        }
        $retry = PointsDigestWorkerPolicy::onMailFailure( (int) $failures + 1 );
        if ( 'schedule_once' === (string) ( $retry['action'] ?? '' ) ) {
            self::queue( $id, (int) $retry['after_seconds'], (int) $failures + 1 );
        } else {
            error_log( '[HVACB] Combined points notification needs admin review for booking #' . $id );
        }
    }
}
