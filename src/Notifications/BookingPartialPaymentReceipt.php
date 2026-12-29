<?php
/**
 * Exact-once native receipt for a real positive PARTIAL payment.
 *
 * FluentCart remains the money ledger.  This class NEVER credits money:
 * it reads the current mirrored booking state and invokes BookingMail's
 * existing payment_received sender and published MailerPress visual design.
 * The final-settlement payment_received claim stays separate.
 */
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

final class BookingPartialPaymentReceipt {
    private const RETRY_HOOK = 'hvacb_booking_partial_payment_receipt_retry_v1';
    private const MAX_ATTEMPTS = 3;

    public static function register(): void {
        add_action( 'hvacb_booking_partial_payment_recorded', array( __CLASS__, 'on_payment' ), 50, 2 );
        add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 50, 3 );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
    }

    public static function eligible( array $booking ): bool {
        $paid = (int) ( $booking['paid_minor'] ?? 0 );
        $total = (int) ( $booking['total_minor'] ?? 0 );
        return (int) ( $booking['id'] ?? 0 ) > 0
            && (string) ( $booking['status'] ?? '' ) === 'success'
            && empty( $booking['is_enquiry'] ) && empty( $booking['is_test'] )
            && $total > 0 && $paid > 0 && $paid < $total
            && (string) ( $booking['payment_state'] ?? '' ) === 'partial'
            && (string) ( $booking['payment_evidence_status'] ?? '' ) !== 'reported'
            && ! empty( $booking['customer_email'] )
            && ! empty( BookingMail::settings()['payment_received'] );
    }

    public static function claim_key( int $cumulative_paid ): string {
        return 'payment_received:partial:' . max( 0, $cumulative_paid );
    }

    private static function already_sent( int $booking_id, int $paid ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}hvacb_notice_log WHERE booking_id=%d AND kind=%s LIMIT 1",
            $booking_id, self::claim_key( $paid ) ) );
    }

    /**
     * $paid is the cumulative amount on the FluentCart mirror, NOT an AI
     * generated increment. A new state version gets a separate notice claim.
     */
    public static function on_payment( $booking, $paid = 0 ): void {
        if ( ! is_array( $booking ) || ! self::eligible( $booking )
            || (int) $paid !== (int) $booking['paid_minor'] ) { return;
        }
        self::attempt( $booking, 0 );
    }

    private static function attempt( array $booking, int $attempt ): void {
        $booking_id = (int) $booking['id'];
        $paid = (int) $booking['paid_minor'];
        if ( ! self::eligible( $booking ) || self::already_sent( $booking_id, $paid ) ) { return;
        }
        $sent = BookingMail::send( 'payment_received', $booking,
            'partial:' . $paid,
            array( 'paid_minor' => $paid, 'payment_partial' => true ) );
        if ( $sent || self::already_sent( $booking_id, $paid )
            || $attempt >= self::MAX_ATTEMPTS ) { return;
        }
        $args = array( $booking_id, $paid, $attempt + 1 );
        if ( ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
            wp_schedule_single_event( time() + ( $attempt + 1 ) * 5 * MINUTE_IN_SECONDS,
                self::RETRY_HOOK, $args );
        }
    }

    public static function retry( int $booking_id, int $paid, int $attempt ): void {
        if ( $booking_id < 1 || $paid < 1 || $attempt < 1 || $attempt > self::MAX_ATTEMPTS ) {
            return;
        }
        $booking = ( new BookingRepository() )->find( $booking_id );
        // A later payment/settlement or refund supersedes this old partial
        // receipt. Never send stale "amount remaining" after full payment.
        if ( ! is_array( $booking ) || ! self::eligible( $booking )
            || (int) $booking['paid_minor'] !== $paid ) { return;
        }
        self::attempt( $booking, $attempt );
    }

    public static function smoke(): array {
        $base = array(
            'id' => 800012, 'status' => 'success',
            'is_test' => 0, 'is_enquiry' => 0,
            'customer_email' => 'synthetic@example.com',
            'total_minor' => 589764, 'paid_minor' => 117953,
            'payment_state' => 'partial', 'payment_evidence_status' => 'accepted',
        );
        $native = BookingEmail::build( 'payment_received', array(
            'name' => 'Synthetic Recipient', 'business' => 'Sample Business',
            'phone' => '', 'reference' => 'SYNTHETIC-800012',
            'services' => 'Sample service', 'when' => '', 'where' => '',
            'map' => '', 'staff' => '', 'word' => 'service request',
            'total' => '₹5,897.64', 'paid' => '₹1,179.53',
            'due' => '₹4,718.11', 'owes' => true,
            'tax' => '', 'saved' => '', 'refunded' => '',
            'points_text' => '', 'balance_text' => '',
            'invoice_no' => '', 'invoice_link' => '', 'link' => '',
            'payment_partial' => true, 'custom' => '',
        ) );
        $tests = array(
            'valid_accepted_partial' => self::eligible( $base ),
            'reported_unverified_rejected' => ! self::eligible(
                array_merge( $base, array( 'payment_evidence_status' => 'reported' ) ) ),
            'zero_paid_rejected' => ! self::eligible(
                array_merge( $base, array( 'paid_minor' => 0 ) ) ),
            'fully_paid_rejected' => ! self::eligible(
                array_merge( $base, array( 'paid_minor' => 589764, 'payment_state' => 'paid' ) ) ),
            'overpaid_rejected' => ! self::eligible(
                array_merge( $base, array( 'paid_minor' => 600000 ) ) ),
            'refunded_rejected' => ! self::eligible(
                array_merge( $base, array( 'payment_state' => 'part_refunded' ) ) ),
            'cancelled_rejected' => ! self::eligible(
                array_merge( $base, array( 'status' => 'cancelled' ) ) ),
            'test_booking_rejected' => ! self::eligible(
                array_merge( $base, array( 'is_test' => 1 ) ) ),
            'enquiry_rejected' => ! self::eligible(
                array_merge( $base, array( 'is_enquiry' => 1 ) ) ),
            'missing_email_rejected' => ! self::eligible(
                array_merge( $base, array( 'customer_email' => '' ) ) ),
            'claim_is_cumulative_versioned' => self::claim_key( 117953 )
                === 'payment_received:partial:117953',
            'distinct_versions_distinct_claims' => self::claim_key( 117953 )
                !== self::claim_key( 250000 ),
            'final_settlement_claim_separate' => self::claim_key( 589764 )
                !== 'payment_received',
            'native_payment_build_succeeds' => is_array( $native ),
            'native_partial_amount_visible' => is_array( $native )
                && str_contains( $native['html'], '₹1,179.53' ),
            'native_remaining_amount_visible' => is_array( $native )
                && str_contains( $native['html'], '₹4,718.11' ),
            'not_claimed_fully_paid' => is_array( $native )
                && ! preg_match( '/fully paid|paid in full/i', $native['html'] ),
            'single_native_sender' => is_callable( array( BookingMail::class, 'send' ) ),
        );
        $failed = array_keys( array_filter( $tests, static fn( $ok ) => ! $ok ) );
        return array( 'success' => ! $failed,
            'passed_checks' => count( $tests ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $tests,
            'no_booking_read' => true, 'no_payment_recorded' => true,
            'no_email_sent' => true );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/partial-payment-receipt-smoke', array(
            'label' => 'Read-only partial payment native receipt and idempotency contract',
            'description' => '18 synthetic positive, negative, cumulative claim and native balance checks; no payment or email.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static fn(): bool => current_user_can( 'manage_options' )
                && current_user_can( 'mailerpress_manage_campaigns' ),
            'execute_callback' => static fn( array $args = array() ): array => self::smoke(),
            'input_schema' => array( 'type' => 'object',
                'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object',
                'properties' => array( 'success' => array( 'type' => 'boolean' ) ),
                'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other',
                    'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false,
                    'idempotent' => true ),
            ),
        ) );
    }
}
