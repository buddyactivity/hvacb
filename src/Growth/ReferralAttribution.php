<?php
namespace HVACB\Growth;

use HVACB\Booking\BookingRepository;
use HVACB\Loyalty\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Business-scoped referral identity and conversion.
 * A share/registration alone can never award points; the source booking must
 * be completed AND fully paid via the native order link.
 *
 * Enabled by default on new installations; owners may pause either program.
 */
final class ReferralAttribution {
    const TABLE = 'hvacb_referral_attributions';
    const SETTINGS = 'hvacb_growth_addons_v1';

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function settings(): array {
        $raw = get_option( self::SETTINGS, array() );
        $raw = is_array( $raw ) ? $raw : array();
        return array(
            'referral_enabled' => ! empty( $raw['referral_enabled'] ),
            'winback_enabled' => ! empty( $raw['winback_enabled'] ),
            'referral_points' => max( 1, min( 100000, absint( $raw['referral_points'] ?? 150 ) ) ),
            'friend_percent' => max( 0, min( 100, (float) ( $raw['friend_percent'] ?? 5 ) ) ),
            'friend_cap_minor' => max( 0, absint( $raw['friend_cap_minor'] ?? ( 200 * ( 10 ** \HVACB\Support\Currency::decimals() ) ) ) ),
            'referral_min_minor' => max( 1, absint( $raw['referral_min_minor'] ?? ( 1500 * ( 10 ** \HVACB\Support\Currency::decimals() ) ) ) ),
            'winback_days' => max( 30, min( 730, absint( $raw['winback_days'] ?? 90 ) ) ),
            'winback_cooldown' => max( 30, min( 730, absint( $raw['winback_cooldown'] ?? 180 ) ) ),
            'winback_reward_id' => sanitize_key( (string) ( $raw['winback_reward_id'] ?? '' ) ),
            'referrer_benefit' => ReferralBenefitOptions::for_side( 'referrer', $raw ),
            'friend_benefit' => ReferralBenefitOptions::for_side( 'friend', $raw ),
        );
    }

    /** Code includes an authenticated user id with a tamper-resistant signature. */
    public static function code_for_user( int $user_id ): string {
        if ( $user_id < 1 || ! get_userdata( $user_id ) ) { return '';
        }
        $id = strtoupper( base_convert( (string) $user_id, 10, 36 ) );
        $sig = strtoupper( substr( hash_hmac( 'sha256', 'hvacb-referral:' . $user_id, wp_salt( 'auth' ) ), 0, 16 ) );
        return 'HV' . $id . '-' . $sig;
    }

    public static function referrer( string $code ): int {
        $code = strtoupper( trim( $code ) );
        if ( ! preg_match( '/^HV([0-9A-Z]{1,12})-([0-9A-F]{16})$/D', $code, $m ) ) { return 0;
        }
        $id = (int) base_convert( $m[1], 36, 10 );
        if ( $id < 1 || strlen( (string) $id ) > 15 ) { return 0;
        }
        $expected = self::code_for_user( $id );
        return '' !== $expected && hash_equals( $expected, $code ) ? $id : 0;
    }

    /** Zero-PII hash enforces a single attributed referral for an email. */
    private static function referee_hash( string $email ): string {
        return hash_hmac( 'sha256', strtolower( trim( $email ) ), wp_salt( 'auth' ) );
    }

    public static function already_captured( int $booking_id, string $code ): bool {
        if ( $booking_id < 1 || '' === trim( $code ) ) { return false;
        }
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() .
            ' WHERE booking_id=%d AND source_code=%s',
            $booking_id, strtoupper( trim( $code ) )
        ) ) > 0;
    }

    /** Must be called for the proven email BEFORE native order submission. */
    public static function validate( string $code, string $email, int $exclude_booking = 0 ) {
        if ( ! self::settings()['referral_enabled'] || ! \HVACB\Marketing\ActivationReadiness::growth( 'referral' )['ready'] ) {
            return new \WP_Error( 'referrals_disabled', 'Referral rewards are currently unavailable.' );
        }
        $email = strtolower( trim( $email ) );
        $id = self::referrer( $code );
        if ( ! is_email( $email ) || ! $id ) {
            return new \WP_Error( 'invalid_referral', 'This referral code is not valid.' );
        }
        $referrer = get_userdata( $id );
        if ( ! $referrer || strtolower( (string) $referrer->user_email ) === $email ) {
            return new \WP_Error( 'self_referral', 'This referral code cannot be used by its owner.' );
        }
        global $wpdb;
        $own_email = strtolower( (string) $referrer->user_email );
        $prior_referrer = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings
             WHERE business_id=%d AND customer_email=%s AND status='success' AND is_test=0 AND email_verified=1
               AND fulfilment_status='completed' AND payment_state='paid' AND paid_minor>0",
            (int) \HVACB\Core\BusinessContext::business_id(), $own_email
        ) );
        if ( $prior_referrer < 1 ) { return new \WP_Error( 'unqualified_referrer', 'This customer does not yet qualify to refer a friend.' );
        }
        $previous = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings
             WHERE business_id=%d AND customer_email=%s AND status NOT IN ('failed','cancelled') AND is_test=0 AND email_verified=1 AND id<>%d",
            (int) \HVACB\Core\BusinessContext::business_id(), $email, $exclude_booking
        ) );
        if ( $previous > 0 ) { return new \WP_Error( 'returning_referee', 'This referral applies to new customers only.' );
        }
        $claimed = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::table() . " WHERE business_id=%d AND referee_hash=%s",
            absint( get_option( 'hvacb_business_id', 1 ) ), self::referee_hash( $email )
        ) );
        if ( $claimed > 0 ) { return new \WP_Error( 'already_referred', 'A referral is already attached to this customer.' );
        }
        return $id;
    }

    /**
     * Record verified attribution AFTER booking and native order creation.
     * Unique constraints prevent a second referrer from claiming the same email.
     */
    public static function capture( int $booking_id, string $email, string $code ): bool {
        $id = self::validate( $code, $email, $booking_id );
        if ( is_wp_error( $id ) || $booking_id < 1 ) { return false;
        }
        global $wpdb;
        $now = current_time( 'mysql', true );
        // Flag possible household/self-referral for review rather than
        // granting points automatically when both customers share a phone.
        $same_phone = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings prior
             INNER JOIN {$wpdb->prefix}hvacb_bookings current_booking
                 ON current_booking.customer_phone=prior.customer_phone
             WHERE current_booking.id=%d AND prior.customer_email=%s
               AND prior.id<>current_booking.id
               AND prior.customer_phone<>''", $booking_id,
            strtolower( (string) get_userdata( $id )->user_email )
        ) ) > 0;
        $cfg = self::settings();
        $snapshot = wp_json_encode( array(
            'referrer' => $cfg['referrer_benefit'],
            'friend' => $cfg['friend_benefit'],
            'min_minor' => $cfg['referral_min_minor'],
        ) );
        return false !== $wpdb->insert( self::table(), array(
            'business_id' => absint( get_option( 'hvacb_business_id', 1 ) ),
            'booking_id' => $booking_id,
            'referee_hash' => self::referee_hash( $email ),
            'referrer_user_id' => $id,
            'status' => $same_phone ? 'manual_review' : 'pending',
            'source_code' => strtoupper( trim( $code ) ),
            'benefit_snapshot' => $snapshot,
            'created_at' => $now,
            'updated_at' => $now,
        ), array( '%d','%d','%s','%d','%s','%s','%s','%s','%s' ) );
    }

    /** Read the reward terms promised when this booking was captured. */
    public static function snapshot_for_booking( int $booking_id ): array {
        if ( $booking_id < 1 ) { return array();
        }
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare(
            'SELECT benefit_snapshot FROM ' . self::table() . ' WHERE booking_id=%d LIMIT 1', $booking_id
        ) );
        $snapshot = json_decode( (string) $raw, true );
        return is_array( $snapshot ) ? $snapshot : array();
    }

    /** Release unused attribution when native checkout never created an order. */
    public static function release_failed( int $booking_id ): void {
        if ( $booking_id < 1 ) { return;
        }
        global $wpdb;
        $wpdb->delete( self::table(), array(
            'booking_id' => $booking_id, 'status' => 'pending',
        ), array( '%d','%s' ) );
        $wpdb->delete( self::table(), array(
            'booking_id' => $booking_id, 'status' => 'manual_review',
        ), array( '%d','%s' ) );
    }

    public static function register(): void {
        add_action( 'rest_api_init', static function () {
            register_rest_route( HVACB_REST_NAMESPACE, '/referrals/mine', array(
                'methods' => 'GET', 'callback' => array( __CLASS__, 'mine' ),
                'permission_callback' => static function () { return is_user_logged_in(); },
            ) );
        } );
        add_action( 'hvacb_order_settled', array( __CLASS__, 'settled' ), 45, 1 );
        add_action( 'hvacb_booking_completed', array( __CLASS__, 'completed' ), 45, 1 );
        add_action( 'hvacb_order_refunded', array( __CLASS__, 'refunded' ), 45, 3 );
        add_action( 'hvacb_referral_reconcile_pending', array( __CLASS__, 'reconcile_pending' ) );
        // Refund obligations survive an owner's choice to disable referrals.
        add_action( 'hvacb_referral_refund_recovery', array( \HVACB\Growth\ReferralPointsReversal::class, 'reconcile' ) );
        add_action( 'init', static function () {
            if ( self::settings()['referral_enabled'] && ! wp_next_scheduled( 'hvacb_referral_reconcile_pending' ) ) {
                wp_schedule_event( time() + 300, 'daily', 'hvacb_referral_reconcile_pending' );
            }
            if ( (int) get_option( \HVACB\Database\Installer::OPTION, 0 ) >= 15 &&
                ! wp_next_scheduled( 'hvacb_referral_refund_recovery' ) ) {
                wp_schedule_event( time() + 3600, 'daily', 'hvacb_referral_refund_recovery' );
            }
        } );
    }

    /** Read-only, authenticated customer referral-code display. */
    public static function mine() {
        $uid = get_current_user_id();
        $user = $uid > 0 ? get_userdata( $uid ) : null;
        if ( ! $user || ! self::settings()['referral_enabled'] ||
            ! \HVACB\Marketing\ActivationReadiness::growth( 'referral' )['ready'] ) {
            return new \WP_Error( 'unavailable', 'Referral sharing is not available.', array( 'status' => 403 ) );
        }
        $email = strtolower( (string) $user->user_email );
        global $wpdb;
        $eligible = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings
              WHERE business_id=%d AND customer_email=%s
              AND email_verified=1 AND is_test=0 AND status='success'
              AND fulfilment_status='completed' AND payment_state='paid' AND paid_minor>0",
              (int) \HVACB\Core\BusinessContext::business_id(), $email
        ) );
        if ( $eligible < 1 ) {
            return new \WP_Error( 'not_eligible', 'Complete your first paid service before referring a friend.', array( 'status' => 403 ) );
        }
        $code = self::code_for_user( $uid );
        $summary = array( 'pending' => 0, 'qualified' => 0, 'review' => 0, 'reversed' => 0 );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT status, COUNT(*) AS total FROM ' . self::table() .
            ' WHERE business_id=%d AND referrer_user_id=%d GROUP BY status',
            absint( get_option( 'hvacb_business_id', 1 ) ), $uid
        ), ARRAY_A ) ?: array();
        foreach ( $rows as $row ) {
            $status = (string) $row['status'];
            $name = in_array( $status, array( 'manual_review','refund_review','partial_refund_review' ), true )
                ? 'review' : $status;
            if ( isset( $summary[$name] ) ) { $summary[$name] += (int) $row['total'];
            }
        }
        return rest_ensure_response( array( 'code' => $code,
            'share_url' => add_query_arg( 'referral', rawurlencode( $code ), \HVACB\Storefront\Settings::page_url( 'home' ) ?: home_url( '/' ) ),
            'summary' => $summary,
        ) );
    }

    public static function settled( $data ): void {
        if ( is_array( $data ) ) { self::qualify( absint( $data['booking_id'] ?? 0 ) );
        }
    }

    public static function completed( $data ): void {
        if ( is_array( $data ) ) { self::qualify( absint( $data['id'] ?? 0 ) );
        }
    }

    /** Full refunds revoke earned referral points; partial refunds need review. */
    public static function refunded( int $booking_id, $amount, $full ): void {
        if ( $booking_id < 1 ) { return;
        }
        global $wpdb;
        $status = $full ? 'refund_review' : 'partial_refund_review';
        $wpdb->update( self::table(), array(
            'status' => $status,
            'updated_at' => current_time( 'mysql', true ),
        ), array( 'booking_id' => $booking_id ), array( '%s','%s' ), array( '%d' ) );
        if ( $full ) {
            // Native myCred reversal is idempotent and under a customer lock.
            ReferralPointsReversal::reverse_for_booking( $booking_id );
        }
    }

    /** Retry delivery when the CRM contact is linked after the customer's booking. */
    public static function reconcile_pending(): void {
        // Historical obligations survive changes to program enablement.
        ReferralPointsReversal::reconcile();
        // A pause stops new claims, not rewards already promised to captured referrals.
        // Keep retrying pre-pause qualifying bookings; award keys make retries idempotent.
        if ( ! \HVACB\Growth\RewardsService::enabled() ) { return;
        }
        global $wpdb;
        $rows = $wpdb->get_col(
            "SELECT booking_id FROM " . self::table() .
            " WHERE status IN ('pending','qualified') ORDER BY id ASC LIMIT 100"
        ) ?: array();
        foreach ( $rows as $id ) { self::qualify( (int) $id );
        }
    }

    /** Issuance uses the existing myCred event/RewardIssuer ledgers and stable keys. */
    private static function deliver_benefit( string $side, array $ref, array $benefit,
        int $booking_id, int $order_id, int $contact, int $user_id ): bool {
        if ( $contact < 1 || $user_id < 1 || ! ReferralBenefitOptions::valid( $benefit ) ) { return false;
        }
        $referral_id = (int) $ref['id'];
        $kind = (string) $benefit['kind'];
        // The referred friend's first-order fixed/percent discount is already in FluentCart.
        if ( 'friend' === $side && in_array( $kind, array( 'amount','percentage' ), true ) ) { return true;
        }
        $key = 'referrer' === $side ? 'hvacb_referral_' . $referral_id : 'hvacb_referral_friend_' . $referral_id;
        if ( 'points' === $kind ) {
            Services::engine()->award( $contact, $key, 'booking_milestone', $booking_id,
                (int) $benefit['points'], 'referral_verified_' . $side,
                array( 'order_id' => $order_id, 'referral_id' => $referral_id, 'side' => $side ) );
            return (bool) ( new GrowthEventRepository() )->find_by_key( $key );
        }
        $voucher_key = $key . '_voucher';
        $store = new RedemptionStore();
        if ( $store->find_by_key( $voucher_key ) ) { return true;
        }
        $reward_id = 'rw_referral_' . $side . '_' . $referral_id;
        $reward = ReferralBenefitOptions::voucher( $benefit, $reward_id );
        if ( ! $reward ) { return false;
        }
        Services::issuer()->grant( $contact, $user_id, array( $reward ), $reward_id, $voucher_key );
        return (bool) $store->find_by_key( $voucher_key );
    }

    public static function qualify( int $booking_id ): void {
        $settings = self::settings();
        // Existing captured referrals remain payable even if the owner later pauses
        // acceptance of NEW referral codes. validate() still enforces that pause.
        if ( ! \HVACB\Growth\RewardsService::enabled() || $booking_id < 1 ) { return;
        }
        global $wpdb;
        $ref = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE booking_id=%d LIMIT 1', $booking_id
        ), ARRAY_A );
        if ( ! $ref || ! in_array( $ref['status'], array( 'pending','qualified' ), true ) ) { return;
        }
        $booking = ( new BookingRepository() )->find( $booking_id );
        if ( ! $booking || ! empty( $booking['is_test'] ) || 'success' !== $booking['status'] ||
            'completed' !== $booking['fulfilment_status'] || 'paid' !== $booking['payment_state'] ||
            (int) $booking['paid_minor'] <= 0 ) { return;
        }
        // Threshold is eligible catalogue service value, before a verified
        // referred-friend discount; zero-priced complimentary lines never count.
        $eligible_minor = 0;
        foreach ( ( new BookingRepository() )->items( $booking_id ) as $item ) {
            if ( (int) ( $item['unit_minor'] ?? 0 ) > 0 && 'estimate' !== (string) ( $item['pricing_mode'] ?? '' ) ) {
                $eligible_minor += max( 0, (int) ( $item['line_minor'] ?? 0 ) );
            }
        }
        $snapshot = json_decode( (string) ( $ref['benefit_snapshot'] ?? '' ), true );
        $snapshot = is_array( $snapshot ) ? $snapshot : array();
        $minimum = max( 1, (int) ( $snapshot['min_minor'] ?? $settings['referral_min_minor'] ) );
        if ( $eligible_minor < $minimum ) { return;
        }
        $link = ( new BookingRepository() )->order_link( $booking_id );
        if ( (int) ( $link['paid_event_fired'] ?? 0 ) !== 1 || (int) ( $link['order_id'] ?? 0 ) < 1 ) { return;
        }
        $uid = (int) $ref['referrer_user_id'];
        $dir = new CustomerDirectory();
        $contact = (int) $dir->contact_id_for_user( $uid );
        if ( $contact < 1 ) { return; // pending until verified customer account/CRM link.
        }
        $referrer_benefit = is_array( $snapshot['referrer'] ?? null )
            ? $snapshot['referrer'] : $settings['referrer_benefit'];
        $friend_benefit = is_array( $snapshot['friend'] ?? null )
            ? $snapshot['friend'] : $settings['friend_benefit'];
        // Referrer must already have a linked account and CRM contact.
        if ( ! self::deliver_benefit( 'referrer', $ref, $referrer_benefit, $booking_id,
            (int) $link['order_id'], $contact, $uid ) ) { return;
        }
        // The friend's first-order discount was charged through native FluentCart.
        // For a points/free-service reward wait for verified account/contact so
        // vouchers cannot be stranded under an unknown user.
        $friend_user = (int) email_exists( (string) $booking['customer_email'] );
        $friend_contact = (int) ( $booking['crm_contact_id'] ?? 0 );
        if ( $friend_contact < 1 && $friend_user > 0 ) {
            $friend_contact = (int) $dir->contact_id_for_user( $friend_user );
        }
        if ( ! in_array( (string) ( $friend_benefit['kind'] ?? '' ),
            array( 'amount','percentage' ), true ) &&
            ( empty( $booking['email_verified'] ) || $friend_contact < 1 || $friend_user < 1 ) ) {
            return;
        }
        if ( ! self::deliver_benefit( 'friend', $ref, $friend_benefit, $booking_id,
            (int) $link['order_id'], max( 1, $friend_contact ), max( 1, $friend_user ) ) ) { return;
        }
        // One durable transition is the only source for downstream marketing
        // or private referral notices. Settled/completed retries cannot fire twice.
        $updated = $wpdb->update( self::table(), array(
            'status' => 'qualified', 'qualified_at' => current_time( 'mysql', true ),
            'updated_at' => current_time( 'mysql', true ),
        ), array( 'id' => (int) $ref['id'], 'status' => 'pending' ),
            array( '%s','%s','%s' ), array( '%d','%s' ) );
        if ( 1 === (int) $updated ) {
            do_action( 'hvacb_referral_qualified', $uid, $booking_id, (int) $ref['id'] );
        }
    }
}
