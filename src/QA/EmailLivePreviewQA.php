<?php
/**
 * Dev QA: build real approved HVACB designs with synthetic source facts,
 * then optionally send a small labelled preview batch to a registered admin.
 *
 * No bookings, orders, payments, entitlements, users or ledger entries are
 * created or modified. This checks rendering and wp_mail transport, not the
 * exact native event hooks or remote inbox rendering.
 */
namespace HVACB\QA;

use HVACB\Marketing\CampaignBuilder;
use HVACB\Notifications\AccountEmail;
use HVACB\Notifications\BookingEmail;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Notifications\EmailAccountRewardsDesign;
use HVACB\Notifications\EmailPlanDesignAdapter;
use HVACB\Notifications\TransactionalLayout;
use HVACB\Plans\PlanEmail;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailLivePreviewQA {
    public const KEYS = array(
        'booking.cancelled', 'booking.completed',
        'booking.reminder_24h', 'booking.reminder_same_day',
        'booking.invoice', 'booking.payment_received', 'booking.payment_due',
        'booking.payment_failed', 'booking.refunded', 'booking.points_earned',
        'account.welcome', 'account.profile_bonus',
        'plan.activated', 'plan.used', 'plan.expiring', 'plan.expired',
        'plan.visit_due', 'plan.visit_overdue', 'plan.visit_offer',
    );
    private const SEND_PREFIX = 'hvacb_dev_mail_preview_attempt_v1_';

    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
    }

    private static function facts(): array {
        $brand = Brand::get();
        $name = trim( (string) ( $brand['name'] ?? '' ) );
        if ( $name === '' ) { $name = 'Sample Service Business';
        }
        return array(
            'name' => 'Sample Development Recipient',
            'business' => $name,
            'phone' => '000-000-0000',
            'reference' => 'HVACB-DEV-PREVIEW-001',
            'services' => 'Sample AC maintenance, one service',
            'when' => wp_date( 'l, j M Y g:i A', time() + 21 * HOUR_IN_SECONDS ),
            'where' => '',
            'map' => '',
            'staff' => '',
            'word' => 'service request',
            'total' => '₹100.00',
            'paid' => '₹25.00',
            'refunded' => '₹10.00',
            'due' => '₹75.00',
            'points_text' => '25 points',
            'balance_text' => '125 points',
            'link' => 'https://example.invalid/rewards',
            'invoice_no' => 'DEV-INVOICE-001',
            'invoice_link' => 'https://example.invalid/invoice/DEV-INVOICE-001',
            'lines' => array( array( 'Sample maintenance', '₹90.00' ) ),
            'tax' => '₹10.00',
            'owes' => true,
            'saved' => '',
            'custom' => '',
        );
    }

    /** Returns a synthetic preview of the same native design filter path. */
    private static function build( string $key, ?\WP_User $recipient = null ): array {
        if ( ! in_array( $key, self::KEYS, true ) ) {
            return array( 'success' => false, 'error' => 'unreviewed_preview_key' );
        }
        $snapshot = EmailNativeNonFinancialDesign::approved( $key );
        if ( ! is_array( $snapshot ) ) {
            return array( 'success' => false, 'error' => 'no_approved_immutable_snapshot' );
        }
        $kind = substr( $key, strpos( $key, '.' ) + 1 );
        $facts = self::facts();
        $mail = null; $marker = '';
        try {
            if ( str_starts_with( $key, 'booking.' ) ) {
                $now = time();
                if ( $kind === 'reminder_same_day' ) {
                    $facts['when'] = wp_date( 'l, j M Y g:i A', $now + 2 * HOUR_IN_SECONDS );
                }
                $start = ( $kind === 'reminder_same_day' ? 2 : 21 ) * HOUR_IN_SECONDS + $now;
                $booking = array(
                    'status' => 'success', 'confirmation_status' => 'confirmed',
                    'fulfilment_status' => 'not_started',
                    'booking_mode' => 'scheduled', 'is_enquiry' => 0, 'is_test' => 0,
                    'booking_id' => $facts['reference'],
                    'customer_name' => $facts['name'],
                    'customer_email' => $recipient ? $recipient->user_email : 'qa@example.invalid',
                    'email_verified' => 1,
                    'total_minor' => 10000, 'paid_minor' => 2500,
                    'payment_state' => 'partial', 'payment_evidence_status' => 'none',
                    'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $start ),
                    'created_at' => gmdate( 'Y-m-d H:i:s', $now - 48 * HOUR_IN_SECONDS ),
                );
                if ( $kind === 'cancelled' ) {
                    $booking['status'] = 'cancelled';
                    $booking['confirmation_status'] = 'cancelled';
                }
                if ( $kind === 'completed' || $kind === 'payment_due' ) {
                    $booking['fulfilment_status'] = 'completed';
                }
                if ( $kind === 'payment_failed' ) {
                    $booking['payment_state'] = 'unpaid';
                    $booking['paid_minor'] = 0;
                }
                if ( $kind === 'refunded' ) { $booking['payment_state'] = 'part_refunded';
                }
                $base = BookingEmail::build( $kind, $facts );
                if ( ! is_array( $base ) ) { return array( 'success' => false, 'error' => 'native_builder_missing' );
                }
                $base['html'] = TransactionalLayout::wrap(
                    CampaignBuilder::brand(), (string) $base['subject'], (string) $base['html'] );
                if ( $kind === 'points_earned' ) {
                    $base['html'] = str_replace( '</body>',
                        '<table role="presentation" data-hvacb-qa-digest="1">'
                        . '<tr><td>Sample booking points</td><td>+20</td></tr>'
                        . '<tr><td>Sample milestone</td><td>+5</td></tr></table></body>',
                        $base['html'] );
                    // Already assembled digest: apply visual intro AFTER the native digest.
                    $mail = EmailNativeNonFinancialDesign::filter_booking_after_digest(
                        $base, $kind, $booking, $facts );
                    $marker = 'data-hvacb-native-rewards="1"';
                } else {
                    $mail = EmailNativeNonFinancialDesign::filter_booking_primary(
                        $base, $kind, $booking, $facts );
                }
                if ( in_array( $kind, array( 'invoice','payment_received','payment_due','payment_failed','refunded' ), true ) ) {
                    $marker = 'data-hvacb-native-financial="1"';
                }
            } elseif ( str_starts_with( $key, 'account.' ) ) {
                $facts['link'] = 'https://example.invalid/rewards';
                $base = AccountEmail::build( $kind, $facts );
                if ( ! is_array( $base ) ) { return array( 'success' => false, 'error' => 'native_account_builder_missing' );
                }
                $original = TransactionalLayout::wrap(
                    CampaignBuilder::brand(), (string) $base['subject'], (string) $base['html'] );
                $event = array(
                    'points' => 25,
                    'type' => $kind === 'welcome' ? 'account_created' : 'profile_completed',
                    'subject' => $base['subject'],
                );
                $user = new \stdClass();
                $user->ID = $recipient ? (int) $recipient->ID : 1;
                $user->user_email = $recipient ? (string) $recipient->user_email : 'qa@example.com';
                $user->display_name = $facts['name'];
                $rendered = EmailAccountRewardsDesign::filter_wrapped(
                    $original, $kind, $user, $event );
                $mail = array( 'subject' => $base['subject'], 'html' => $rendered );
                $marker = 'data-hvacb-native-rewards="1"';
            } else {
                $facts = array_merge( $facts, array(
                    'plan' => 'Development Service Plan',
                    'granted' => '6 visits',
                    'left' => '3 visits',
                    'ends' => '31 Dec 2036',
                    'booking' => 'HVACB-DEV-PREVIEW-001',
                    'due' => '20 May 2036',
                    'window_end' => '30 May 2036',
                    'hold' => '4 hours',
                    'slots' => array( array(
                        'label' => 'Synthetic Wednesday at 10 AM',
                        'url' => 'https://example.invalid/wp-admin/admin-post.php?action=hvacb_demo&token=NOT-REAL',
                    ) ),
                    'link' => 'https://example.invalid/plan',
                ) );
                $entitlement = array(
                    'id' => 654321, 'status' => $kind === 'expired' ? 'expired' : 'active',
                    'customer_name' => $facts['name'],
                    'granted_units' => 6, 'expires_on' => '2036-12-31',
                );
                $base = PlanEmail::build( $kind, $facts );
                if ( ! is_array( $base ) ) { return array( 'success' => false, 'error' => 'native_plan_builder_missing' );
                }
                $base['html'] = TransactionalLayout::wrap(
                    CampaignBuilder::brand(), (string) $base['subject'], (string) $base['html'] );
                $mail = EmailPlanDesignAdapter::filter_wrapped(
                    $base, $kind, $entitlement, $facts );
                $marker = 'data-hvacb-native-plan="1"';
            }
            if ( ! is_array( $mail ) || ! is_string( $mail['html'] ?? null )
                || ! is_string( $mail['subject'] ?? null ) ) {
                return array( 'success' => false, 'error' => 'no_composed_mail' );
            }
            $html = (string) $mail['html'];
            if ( $html === '' || strlen( $html ) > 1048576
                || preg_match( '/\[\[HVACB:/', $html . $mail['subject'] )
                || ! str_contains( $html, $facts['name'] )
                || ! str_contains( $html, $facts['business'] ) ) {
                return array( 'success' => false, 'error' => 'unresolved_or_missing_facts' );
            }
            if ( $marker !== '' && ! str_contains( $html, $marker ) ) {
                return array( 'success' => false, 'error' => 'original_native_record_not_appended' );
            }
            if ( $key === 'booking.invoice' && ( ! str_contains( $html, 'Sample maintenance' )
                || ! str_contains( $html, 'DEV-INVOICE-001' ) ) ) {
                return array( 'success' => false, 'error' => 'invoice_record_not_preserved' );
            }
            if ( $key === 'plan.visit_offer' &&
                ! str_contains( $html, 'admin-post.php' ) ) {
                return array( 'success' => false, 'error' => 'native_offer_link_not_preserved' );
            }
            if ( $key === 'booking.points_earned' &&
                ! str_contains( $html, 'data-hvacb-qa-digest' ) ) {
                return array( 'success' => false, 'error' => 'native_digest_not_preserved' );
            }
            return array(
                'success' => true, 'key' => $key, 'subject' => (string) $mail['subject'],
                'html' => $html, 'html_bytes' => strlen( $html ),
                'snapshot_hash' => (string) ( $snapshot['hash'] ?? '' ),
                'native_record_preserved' => $marker === '' || str_contains( $html, $marker ),
                'no_unresolved_tokens' => true,
            );
        } catch ( \Throwable $e ) {
            return array( 'success' => false, 'error' => 'preview_exception',
                'detail' => substr( $e->getMessage(), 0, 180 ) );
        }
    }

    public static function audit(): array {
        $rows = array(); $failures = array();
        foreach ( self::KEYS as $key ) {
            $p = self::build( $key );
            $row = array(
                'key' => $key, 'success' => (bool) ( $p['success'] ?? false ),
                'html_bytes' => (int) ( $p['html_bytes'] ?? 0 ),
                'snapshot_hash' => (string) ( $p['snapshot_hash'] ?? '' ),
                'native_record_preserved' => $p['native_record_preserved'] ?? false,
                'error' => (string) ( $p['error'] ?? '' ),
                'detail' => (string) ( $p['detail'] ?? '' ),
            );
            if ( ! $row['success'] ) { $failures[] = $key;
            }
            $rows[] = $row;
        }
        return array( 'success' => ! $failures,
            'passed' => count( self::KEYS ) - count( $failures ),
            'failed_keys' => $failures, 'total' => count( self::KEYS ),
            'rows' => $rows, 'no_customer_records_read' => true,
            'no_mail_sent' => true, 'no_booking_or_payment_created' => true );
    }

    public static function send( array $input ): array {
        if ( (string) ( $input['confirm_send'] ?? '' ) !== 'SEND HVACB DEVELOPMENT PREVIEWS TO SITE ADMIN' ) {
            return array( 'success' => false, 'error' => 'explicit_confirmation_required' );
        }
        $id = (int) ( $input['recipient_user_id'] ?? 0 );
        $user = $id > 0 ? get_userdata( $id ) : false;
        if ( ! $user instanceof \WP_User || ! in_array( 'administrator', (array) $user->roles, true )
            || ! is_email( $user->user_email ) ) {
            return array( 'success' => false, 'error' => 'recipient_must_be_existing_site_admin' );
        }
        $keys = (array) ( $input['keys'] ?? array() );
        $keys = array_values( array_unique( array_filter( $keys, 'is_string' ) ) );
        if ( ! $keys || count( $keys ) > 5
            || array_diff( $keys, self::KEYS ) ) {
            return array( 'success' => false, 'error' => 'choose_one_to_five_reviewed_keys' );
        }
        $rows = array();
        foreach ( $keys as $key ) {
            $p = self::build( $key, $user );
            if ( ! ( $p['success'] ?? false ) ) {
                $rows[] = array( 'key' => $key, 'success' => false,
                    'reason' => $p['error'] ?? 'preview_not_ready' );
                continue;
            }
            $hash = hash( 'sha256', $key . "\n" . $id . "\n" . (string) $p['snapshot_hash'] );
            $option = self::SEND_PREFIX . $hash;
            // One email attempt per existing admin recipient + exact snapshot.
            if ( ! add_option( $option, 'sending', '', false ) ) {
                $rows[] = array( 'key' => $key, 'success' => false,
                    'reason' => 'already_attempted_this_revision' );
                continue;
            }
            $subject = '[HVACB DEV PREVIEW — NOT A REAL BOOKING] ' . $p['subject'];
            $html = (string) $p['html'];
            $notice = '<div role="note" style="padding:12px;background:#fff4d6;color:#222;text-align:center;font-weight:bold">'
                . 'HVACB DEVELOPMENT PREVIEW ONLY — SYNTHETIC DETAILS — NO REAL BOOKING, CHARGE, REWARD OR RESERVED SLOT'
                . '</div>';
            $html = preg_replace( '/<body\b([^>]*)>/i',
                '<body$1>' . $notice, $html, 1 );
            if ( ! is_string( $html ) || strlen( $html ) > 1048576 ) {
                delete_option( $option );
                $rows[] = array( 'key' => $key, 'success' => false, 'reason' => 'invalid_composed_html' );
                continue;
            }
            $accepted = (bool) wp_mail( $user->user_email, $subject, $html,
                array( 'Content-Type: text/html; charset=UTF-8' ) );
            update_option( $option, $accepted ? 'accepted_by_wp_mail' : 'wp_mail_failed', false );
            if ( ! $accepted ) { delete_option( $option );
            }
            $rows[] = array(
                'key' => $key, 'success' => $accepted,
                'wp_mail_accepted' => $accepted, 'snapshot_hash' => $p['snapshot_hash'],
                'html_bytes' => strlen( $html ),
                'recipient_user_id' => $id, 'subject' => $subject,
                'actual_inbox_delivery_not_verified' => true,
                'synthetic_only' => true,
            );
        }
        return array(
            'success' => (bool) $rows && count( $rows ) === count( $keys )
                && ! array_filter( $rows, static function ( array $row ): bool {
                    return empty( $row['success'] );
                } ),
            'attempted' => count( $rows), 'accepted' => count( array_filter(
                $rows, static function ( array $row ): bool { return ! empty( $row['wp_mail_accepted'] ); } ) ),
            'rows' => $rows, 'no_bookings_or_payments_created' => true,
            'transport_only_inbox_unverified' => true,
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        $permission = static function (): bool {
            return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
        };
        $meta = array( 'show_in_rest' => true,
            'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                'sub_group_label' => 'HVACB Release QA' ),
            'mcp' => array( 'public' => false, 'type' => 'tool' ) );
        wp_register_ability( 'hvacb-release-qa/email-live-preview-audit', array(
            'label' => 'Audit 19 approved native mail design previews without sending',
            'description' => 'Composes current immutable designs with synthetic booking/payment/account/plan facts, verifies native content, no sends.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => $permission,
            'execute_callback' => static function ( array $input = array() ): array { return self::audit(); },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => $meta + array( 'annotations' => array(
                'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
        ) );
        wp_register_ability( 'hvacb-release-qa/email-live-preview-send', array(
            'label' => 'Send one to five synthetic native design previews via wp_mail to existing administrator',
            'description' => 'Explicit opt-in to actual SMTP sending; per key/recipient/snapshot one-shot guard. No customer/order/plan data edits.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => $permission,
            'execute_callback' => static function ( array $input ): array { return self::send( $input ); },
            'input_schema' => array( 'type' => 'object',
                'properties' => array(
                    'confirm_send' => array( 'type' => 'string',
                        'enum' => array( 'SEND HVACB DEVELOPMENT PREVIEWS TO SITE ADMIN' ) ),
                    'recipient_user_id' => array( 'type' => 'integer', 'minimum' => 1 ),
                    'keys' => array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 5,
                        'items' => array( 'type' => 'string', 'enum' => self::KEYS ) ),
                ), 'required' => array( 'confirm_send','recipient_user_id','keys' ),
                'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => $meta + array( 'annotations' => array(
                'readonly' => false, 'destructive' => false, 'idempotent' => false ) ),
        ) );
    }
}
