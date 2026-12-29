<?php
/**
 * Group 2: pure source-reviewed appointment reminder design contract.
 *
 * The existing BookingMail::sweep()/BookingEmail::reminder_due() exclusively
 * choose when to send. This class permits a visual override only for an
 * eligible, already-selected native event; it never schedules or sends mail.
 *
 * Client designs and immutable snapshots are stored per WordPress installation.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailBookingReminderContract {
    public const KINDS = array(
        'booking.reminder_24h' => 'reminder_24h',
        'booking.reminder_same_day' => 'reminder_same_day',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    /**
     * Exact safe fact contract: native BookingMail::vars()['when'] is generated
     * by wp_date() in the current client site's WordPress timezone.
     */
    public static function fields( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $fields = EmailFieldMeanings::fields( $key );
        $fields['booking.when'] = 'Actual upcoming appointment date and time, formatted by BookingMail in the client site timezone';
        return $fields;
    }

    public static function purpose( string $key ): string {
        if ( $key === 'booking.reminder_24h' ) {
            return 'A scheduled, confirmed, unstarted appointment is in the native 20-to-24-hour reminder window. Give the exact site-local date/time; do not assert tomorrow.';
        }
        if ( $key === 'booking.reminder_same_day' ) {
            return 'A scheduled, confirmed, unstarted appointment is in the native 1-to-3-hour reminder window. Give the exact site-local date/time; do not assert today.';
        }
        return 'Unsupported reminder event.';
    }

    public static function authoring_rules( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $prefix = $key === 'booking.reminder_24h'
            ? 'The native hourly scheduler selects this notice about 20–24 hours before the start, not at exactly 24 hours.'
            : 'The native hourly scheduler selects this notice about 1–3 hours before the start, which can cross a local calendar-day boundary.';
        return array(
            $prefix,
            'Always state that this is a reminder for an upcoming, confirmed service/appointment.',
            'Show the recorded service date/time with [[HVACB:booking.when]]; do not say today, tomorrow, tonight or make other relative-date promises.',
            'Use only the seven verified plain-text HVACB fields: customer.name, booking.reference, booking.services, business.name, business.phone, terminology.booking, booking.when.',
            'Do not infer a technician name, service address, travel ETA, payment, refund, invoice or completed visit.',
            'Only the existing BookingMail hourly reminder sweep may send; preserve its owner on/off switch, exact windows, creation-time eligibility and notice-log deduplication.',
            'Keep client site brand, Media Library images, MailerPress campaign identity and editor URL; never use developer-site IDs or media on a client domain.',
            'Saving a valid draft can publish an immutable local snapshot only if the client site policy explicitly includes this key. An invalid draft must keep the last good snapshot.',
        );
    }

    /**
     * Semantic checks in addition to the shared HTML, token, asset, fingerprint
     * and source/compiled checks performed by EmailNativeNonFinancialDesign.
     */
    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) {
            return array( 'Unsupported or unreviewed reminder key.' );
        }
        $combined = $subject . "\n" . $html;
        $copy = trim( wp_strip_all_tags( $combined ) );
        $issues = array();
        if ( ! preg_match( '/\b(?:reminder|upcoming appointment|upcoming service)\b/i', $copy ) ) {
            $issues[] = 'Clearly identify the email as an upcoming appointment reminder.';
        }
        if ( ! str_contains( $combined, '[[HVACB:booking.when]]' ) ) {
            $issues[] = 'The exact site-local appointment time is required.';
        }
        if ( preg_match( '/\b(?:today|tomorrow|tonight|yesterday|next week|this morning|later today|in 24 hours|in 3 hours)\b/i', $copy ) ) {
            $issues[] = 'Relative dates and exact countdown claims can be wrong near the site midnight or between hourly sweeps.';
        }
        if ( preg_match( '/\b(?:cancelled|canceled|declined|completed|finished|no[- ]show|missed appointment|refunded|charged|paid|payment received|invoice paid|points earned)\b/i', $copy ) ) {
            $issues[] = 'A reminder must not imply a different lifecycle, financial or loyalty outcome.';
        }
        if ( preg_match( '/(?:₹|\$|€|£)\s*\d|\b(?:\d[\d,.]*)\s*(?:rupees|dollars|usd|inr)\b/i', $copy ) ) {
            $issues[] = 'This reminder contract does not authorize a payment or price amount.';
        }
        if ( preg_match( '/\b(?:your technician will|staff member [A-Za-z]+ will|arrive exactly|guaranteed arrival)\b/i', $copy ) ) {
            $issues[] = 'Do not fabricate a technician assignment or guaranteed arrival.';
        }
        return array_values( array_unique( $issues ) );
    }

    /**
     * Second defensive event gate; can only narrow, never widen, the native
     * hourly scheduler. $now makes all window assertions deterministic.
     */
    public static function eligible( string $key, array $booking, ?int $now = null ): bool {
        if ( ! self::supports( $key ) ) { return false;
        }
        if ( (string) ( $booking['status'] ?? '' ) !== 'success'
            || (string) ( $booking['confirmation_status'] ?? '' ) !== 'confirmed'
            || (string) ( $booking['booking_mode'] ?? '' ) !== 'scheduled'
            || (string) ( $booking['fulfilment_status'] ?? '' ) !== 'not_started'
            || ! empty( $booking['is_enquiry'] ) || ! empty( $booking['is_test'] ) ) {
            return false;
        }

        $starts = (string) ( $booking['starts_at_utc'] ?? '' );
        $created = (string) ( $booking['created_at'] ?? '' );
        if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $starts )
            || ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $created ) ) {
            return false;
        }
        $startTs = strtotime( $starts . ' UTC' );
        $createdTs = strtotime( $created . ' UTC' );
        $current = $now ?? time();
        if ( false === $startTs || false === $createdTs || $startTs <= $current ) {
            return false;
        }
        return BookingEmail::reminder_due( self::KINDS[$key], $startTs, $createdTs, $current );
    }

    /** Pure synthetic checks; never runs a cron, touches a user or sends mail. */
    public static function smoke(): array {
        $now = 1999990000; // fixed timestamp, independent of live clock and site.
        $base = array(
            'status' => 'success',
            'confirmation_status' => 'confirmed',
            'booking_mode' => 'scheduled',
            'fulfilment_status' => 'not_started',
            'is_enquiry' => 0, 'is_test' => 0,
            'created_at' => gmdate( 'Y-m-d H:i:s', $now - 48 * HOUR_IN_SECONDS ),
            'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now + 21 * HOUR_IN_SECONDS ),
        );
        $same = $base;
        $same['starts_at_utc'] = gmdate( 'Y-m-d H:i:s', $now + 2 * HOUR_IN_SECONDS );
        $copy = static function ( string $key, string $copy ): array {
            return self::content_issues( $key, 'Appointment reminder [[HVACB:booking.reference]]',
                '<body>Hello [[HVACB:customer.name]]; [[HVACB:booking.when]]. ' . $copy . '</body>' );
        };
        $checks = array(
            'two_exactly_reviewed_keys' => count( self::KINDS ) === 2,
            'security_verification_not_supported' => ! self::supports( 'identity.verification' ),
            'financial_events_not_supported' => ! self::supports( 'booking.payment_due' ),
            'seven_verified_text_fields_both' =>
                count( self::fields( 'booking.reminder_24h' ) ) === 7
                && count( self::fields( 'booking.reminder_same_day' ) ) === 7,
            'time_token_allowed_both' =>
                isset( self::fields( 'booking.reminder_24h' )['booking.when'] )
                && isset( self::fields( 'booking.reminder_same_day' )['booking.when'] ),
            'day_before_in_native_window' => self::eligible( 'booking.reminder_24h', $base, $now ),
            'day_before_not_same_day_notice' => ! self::eligible( 'booking.reminder_same_day', $base, $now ),
            'same_day_in_native_window' => self::eligible( 'booking.reminder_same_day', $same, $now ),
            'same_day_not_day_before_notice' => ! self::eligible( 'booking.reminder_24h', $same, $now ),
            'too_early_not_sent' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now + 27 * HOUR_IN_SECONDS ) ) ), $now ),
            'too_late_not_sent' => ! self::eligible( 'booking.reminder_same_day',
                array_merge( $same, array( 'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now + 20 * MINUTE_IN_SECONDS ) ) ), $now ),
            'newly_created_booking_not_sent' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'created_at' => gmdate( 'Y-m-d H:i:s', $now ) ) ), $now ),
            'unconfirmed_request_excluded' => ! self::eligible( 'booking.reminder_same_day',
                array_merge( $same, array( 'confirmation_status' => 'requested' ) ), $now ),
            'cancelled_booking_excluded' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'status' => 'cancelled' ) ), $now ),
            'completed_booking_excluded' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'fulfilment_status' => 'completed' ) ), $now ),
            'no_show_booking_excluded' => ! self::eligible( 'booking.reminder_same_day',
                array_merge( $same, array( 'fulfilment_status' => 'no_show' ) ), $now ),
            'enquiry_excluded' => ! self::eligible( 'booking.reminder_same_day',
                array_merge( $same, array( 'is_enquiry' => 1 ) ), $now ),
            'test_booking_excluded' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'is_test' => 1 ) ), $now ),
            'invalid_timestamp_excluded' => ! self::eligible( 'booking.reminder_24h',
                array_merge( $base, array( 'starts_at_utc' => 'unparseable' ) ), $now ),
            'valid_day_before_copy' => ! $copy( 'booking.reminder_24h', 'We look forward to the scheduled service.' ),
            'valid_same_day_copy' => ! $copy( 'booking.reminder_same_day', 'We look forward to the scheduled service.' ),
            'wrong_tomorrow_claim_rejected' => !! $copy( 'booking.reminder_24h', 'We will visit tomorrow.' ),
            'wrong_today_claim_rejected' => !! $copy( 'booking.reminder_same_day', 'We will visit today.' ),
            'completed_service_claim_rejected' => !! $copy( 'booking.reminder_same_day', 'Your service is completed.' ),
            'financial_claim_rejected' => !! $copy( 'booking.reminder_24h', 'Your service is paid.' ),
            'missing_time_token_rejected' => !! self::content_issues( 'booking.reminder_24h',
                'Reminder [[HVACB:booking.reference]]', '<body>We look forward to your service.</body>' ),
            'unknown_event_fails_closed' => ! self::eligible( 'booking.unknown', $base, $now ),
        );
        $failed = array_keys( array_filter( $checks, static function ( $ok ): bool { return ! $ok; } ) );
        return array(
            'success' => ! $failed,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true,
            'no_customer_records_read' => true,
        );
    }

    /** Existing read-only QA permissions; owner role redesign deferred. */
    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-reminder-contract-smoke', array(
            'label' => 'Read-only reminder windows, facts and message-safety smoke',
            'description' => 'Synthetic day-before and same-day tests; no WordPress email, cron, customer or database writes.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::smoke();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ), 'passed_checks' => array( 'type' => 'integer' ) ),
                'additionalProperties' => true ),
            'meta' => array( 'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
