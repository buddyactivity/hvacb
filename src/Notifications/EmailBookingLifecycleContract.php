<?php
/**
 * Pure, source-reviewed field/meaning guard for three native booking-status emails.
 *
 * Important: this class does NOT send, modify options, inspect customer records,
 * or create MailerPress campaigns. Native BookingLifecycle and BookingMail own
 * event eligibility and delivery; the immutable design adapter only changes
 * HTML/text after an already-eligible event.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailBookingLifecycleContract {
    public const KINDS = array(
        'booking.cancelled' => 'cancelled',
        'booking.completed' => 'completed',
        'booking.no_show'   => 'no_show',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    /** Only six source-verified, text-only request-neutral fields. */
    public static function fields( string $key ): array {
        return self::supports( $key ) ? EmailFieldMeanings::fields( $key ) : array();
    }

    public static function purpose( string $key ): string {
        switch ( $key ) {
            case 'booking.cancelled':
                return 'A booking or enquiry was cancelled in the authoritative lifecycle. Cancellation is not a promise of a refund or payment adjustment.';
            case 'booking.completed':
                return 'A real confirmed non-enquiry booking was marked completed by the authorized lifecycle. Service completion does not imply payment, a refund, or rewards.';
            case 'booking.no_show':
                return 'A confirmed scheduled booking was recorded as a missed appointment after its end time. Treat the customer respectfully; sending is OFF by default.';
        }
        return 'Unsupported status event.';
    }

    public static function authoring_rules( string $key ): array {
        $common = array(
            'Only use customer.name, booking.reference, booking.services, business.name, business.phone and terminology.booking as exact HVACB text tokens.',
            'Do not invent a payment, refund, credit, invoice, reward, visit date, staff name or reservation URL.',
            'Use the current client-owned business brand and site Media Library. Do not import any development-domain campaign IDs or links.',
            'The visual design replaces content only inside the already-eligible native BookingMail event. No new MailerPress send.',
            'An invalid design must fall back to the original native message; no notification eligibility or duplicate-send changes.',
        );
        if ( $key === 'booking.cancelled' ) { return array_merge( array(
            'State explicitly that the booking/request was cancelled. The action may apply to a price enquiry as well as a booked appointment.',
            'Do not confuse a cancelled booking with a business-declined request; that is a different native email key.',
            'Do not promise or deny a refund, charge or specific financial consequence.',
        ), $common );
        }
        if ( $key === 'booking.completed' ) { return array_merge( array(
            'Say that the service/visit was recorded as completed, not that any payment, invoice or review has been finalized.',
            'Completion is recorded only for a confirmed non-enquiry booking by the existing BookingLifecycle.',
            'Avoid quoting a proposed appointment time as the exact work-completion time.',
        ), $common );
        }
        if ( $key === 'booking.no_show' ) { return array_merge( array(
            'The no-show notice is OFF by default in BookingEmail::OFF_BY_DEFAULT; preserve that switch and any site-specific decision to keep it OFF.',
            'A human/authorized lifecycle records the missed appointment after the scheduled end; do not blame the customer or assume why they were absent.',
            'Do not assert a no-show charge, payment, refund, penalty or rebooking promise.',
        ), $common );
        }
        return array();
    }

    /**
     * Validate only event meaning. General HTML, token allowlists, assets,
     * immutable hashes and editor/compiled consistency are validated by the
     * shared EmailNativeNonFinancialDesign engine.
     */
    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unreviewed booking lifecycle event.' );
        }
        $copy = trim( wp_strip_all_tags( $subject . ' ' . $html ) );
        $issues = array();
        if ( preg_match( '/\b(?:today|tomorrow|yesterday|next\s+week)\b/i', $copy ) ) {
            $issues[] = 'Relative dates are not verified for this status event.';
        }
        if ( preg_match( '/(?:₹|\$|€|£)\s*\d|(?:\d[\d,.]*)\s*(?:rupees|dollars|usd|inr)\b/i', $copy ) ) {
            $issues[] = 'This status event has no approved financial amount fields.';
        }
        if ( preg_match( '/\b(?:paid|refunded|refund\s+(?:has|is|will)|charged|payment\s+(?:received|due)|invoice\s+(?:paid|issued)|points\s+(?:earned|added))\b/i', $copy ) ) {
            $issues[] = 'Do not claim a financial or loyalty outcome in a booking status message.';
        }
        if ( $key === 'booking.cancelled' ) {
            if ( ! preg_match( '/\b(?:cancelled|canceled|cancellation)\b/i', $copy ) ) {
                $issues[] = 'A cancellation email must explicitly say that the request was cancelled.';
            }
            if ( preg_match( '/\b(?:declined|completed|confirmed|approved|missed\s+(?:appointment|visit))\b/i', $copy ) ) {
                $issues[] = 'A cancellation must not imply another lifecycle status.';
            }
        } elseif ( $key === 'booking.completed' ) {
            if ( ! preg_match( '/\b(?:completed|complete|finished)\b/i', $copy )
                || ! preg_match( '/\b(?:service|visit|appointment|work)\b/i', $copy ) ) {
                $issues[] = 'A completion notice must describe the recorded service or visit as complete.';
            }
            if ( preg_match( '/\b(?:cancelled|canceled|declined|no[- ]show|missed\s+appointment|approved)\b/i', $copy ) ) {
                $issues[] = 'A completed service message must not claim another lifecycle outcome.';
            }
        } elseif ( $key === 'booking.no_show' ) {
            if ( ! preg_match( '/\b(?:missed|no[- ]show|unable\s+to\s+meet|could\s+not\s+meet|couldn.t\s+meet|did\s+not\s+take\s+place)\b/i', $copy ) ) {
                $issues[] = 'A missed-appointment notice must accurately describe that the visit did not take place.';
            }
            if ( preg_match( '/\b(?:you\s+(?:failed|neglected|refused)|your\s+fault|penalty|fine|charged|cancelled|completed)\b/i', $copy ) ) {
                $issues[] = 'Avoid blaming the customer or claiming a penalty or another status.';
            }
        }
        return array_values( array_unique( $issues ) );
    }

    /**
     * Second defensive gate for an already dispatched native kind. Keep this
     * deliberately stricter than the native lifecycle and never widen sending.
     */
    public static function eligible( string $key, array $booking ): bool {
        if ( ! self::supports( $key ) || ! empty( $booking['is_test'] ) ) { return false;
        }
        $status = (string) ( $booking['status'] ?? '' );
        $confirm = (string) ( $booking['confirmation_status'] ?? '' );
        $fulfil = (string) ( $booking['fulfilment_status'] ?? '' );
        $mode = (string) ( $booking['booking_mode'] ?? '' );
        if ( $key === 'booking.cancelled' ) {
            // Lifecycle cancel is distinct from decline; enquiries can be cancelled.
            return $status === 'cancelled' && $confirm !== 'declined' && $fulfil !== 'completed';
        }
        if ( $status !== 'success' || ! empty( $booking['is_enquiry'] ) || $confirm !== 'confirmed' ) {
            return false;
        }
        if ( $key === 'booking.completed' ) { return $fulfil === 'completed';
        }
        return $key === 'booking.no_show' && $mode === 'scheduled' && $fulfil === 'no_show';
    }

    /** Pure synthetic smoke: no WP data, options, mail, cron or network. */
    public static function smoke(): array {
        $base = array(
            'status' => 'success', 'confirmation_status' => 'confirmed',
            'fulfilment_status' => 'not_started', 'booking_mode' => 'scheduled',
            'is_enquiry' => 0, 'is_test' => 0,
        );
        $cancelled = array_merge( $base, array( 'status' => 'cancelled' ) );
        $completed = array_merge( $base, array( 'fulfilment_status' => 'completed' ) );
        $noShow = array_merge( $base, array( 'fulfilment_status' => 'no_show' ) );
        $copy = static function ( string $kind, string $message ): array {
            $html = '<html><body>Hello [[HVACB:customer.name]], ' .
                'request [[HVACB:booking.reference]] at [[HVACB:business.name]]: ' .
                $message . '</body></html>';
            return self::content_issues( $kind, 'Update [[HVACB:booking.reference]]', $html );
        };
        $checks = array(
            'three_exactly_allowlisted_kinds' => count( self::KINDS ) === 3,
            'native_no_show_off_by_default' => in_array( 'no_show', BookingEmail::OFF_BY_DEFAULT, true ),
            'protected_security_not_supported' => ! self::supports( 'identity.verification' ),
            'finance_not_supported' => ! self::supports( 'booking.payment_received' ),
            'six_safe_fields_per_event' =>
                count( self::fields( 'booking.cancelled' ) ) === 6
                && count( self::fields( 'booking.completed' ) ) === 6
                && count( self::fields( 'booking.no_show' ) ) === 6,
            'cancelled_valid_event' => self::eligible( 'booking.cancelled', $cancelled ),
            'cancelled_enquiry_allowed' => self::eligible( 'booking.cancelled',
                array_merge( $cancelled, array( 'is_enquiry' => 1 ) ) ),
            'declined_not_a_cancellation' => ! self::eligible( 'booking.cancelled',
                array_merge( $cancelled, array( 'confirmation_status' => 'declined' ) ) ),
            'completed_not_a_cancellation' => ! self::eligible( 'booking.cancelled',
                array_merge( $cancelled, array( 'fulfilment_status' => 'completed' ) ) ),
            'cancelled_text_valid' => ! $copy( 'booking.cancelled', 'Your request was cancelled.' ),
            'cancelled_text_requires_status' => !! $copy( 'booking.cancelled', 'Thank you for contacting us.' ),
            'cancelled_rejects_refund_claim' => !! $copy( 'booking.cancelled', 'Your request was cancelled and refunded.' ),
            'completed_confirmed_booking_eligible' => self::eligible( 'booking.completed', $completed ),
            'completed_not_for_enquiries' => ! self::eligible( 'booking.completed',
                array_merge( $completed, array( 'is_enquiry' => 1 ) ) ),
            'completed_not_for_requested' => ! self::eligible( 'booking.completed',
                array_merge( $completed, array( 'confirmation_status' => 'requested' ) ) ),
            'completed_text_valid' => ! $copy( 'booking.completed', 'Your service visit is complete.' ),
            'completed_text_requires_status' => !! $copy( 'booking.completed', 'Thanks for your time.' ),
            'completed_rejects_payment_claim' => !! $copy( 'booking.completed', 'Your service is complete and paid.' ),
            'no_show_after_lifecycle_event_eligible' => self::eligible( 'booking.no_show', $noShow ),
            'no_show_not_for_unscheduled' => ! self::eligible( 'booking.no_show',
                array_merge( $noShow, array( 'booking_mode' => 'immediate' ) ) ),
            'no_show_not_for_unconfirmed' => ! self::eligible( 'booking.no_show',
                array_merge( $noShow, array( 'confirmation_status' => 'requested' ) ) ),
            'no_show_not_for_enquiries' => ! self::eligible( 'booking.no_show',
                array_merge( $noShow, array( 'is_enquiry' => 1 ) ) ),
            'no_show_text_valid' => ! $copy( 'booking.no_show', 'We missed you at your appointment.' ),
            'no_show_rejects_blame' => !! $copy( 'booking.no_show', 'We missed you. You failed to attend the appointment.' ),
            'no_show_rejects_financial_penalty' => !! $copy( 'booking.no_show', 'We missed you. A penalty applies.' ),
            'test_booking_never_uses_custom_design' => ! self::eligible( 'booking.completed',
                array_merge( $completed, array( 'is_test' => 1 ) ) ),
            'unknown_event_fails_closed' => ! self::eligible( 'booking.unknown', $base ),
            'relative_date_rejected' => !! $copy( 'booking.completed', 'Your service is complete today.' ),
            'active_success_cannot_render_cancelled' => ! self::eligible( 'booking.cancelled', $base ),
        );
        $failed = array_keys( array_filter( $checks, static function ( $ok ): bool { return ! $ok; } ) );
        return array(
            'success' => ! $failed,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed,
            'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true,
        );
    }

    /** Use the existing administrator/MailerPress QA permission; no access-control redesign. */
    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-booking-status-contract-smoke', array(
            'label' => 'Read-only booking cancelled/completed/no-show field and lifecycle contract smoke',
            'description' => 'Synthetic field, event meaning and defensive guard assertions. No customer lookup or email.',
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
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
