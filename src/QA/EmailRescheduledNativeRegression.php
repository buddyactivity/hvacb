<?php
/**
 * Isolated rescheduled mail end-to-end QA: native hook and actual filter chain,
 * intercepted wp_mail, synthetic booking and rollback; no customer mail or data.
 */
namespace HVACB\QA;

use HVACB\Notifications\BookingMail;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Notifications\EmailDesignBinding;
use HVACB\Notifications\EmailRequestDesign;
use HVACB\Notifications\EmailEnquiryDesign;

defined( 'ABSPATH' ) || exit;

final class EmailRescheduledNativeRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'ability' ), 10 );
    }
    public static function ability(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-rescheduled-native-regression', array(
            'label' => 'Intercept native rescheduled email, retry, new-time deduplication and calendar links',
            'description' => 'Rollback-only synthetic requested and confirmed bookings, native reschedule listener and intercepted pre_wp_mail. No real email, customer or CRM writes.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input ): array { return self::run( $input ); },
            'input_schema' => array( 'type' => 'object', 'properties' => array(
                'confirm_isolated_test' => array( 'type' => 'boolean' ),
            ), 'required' => array( 'confirm_isolated_test' ), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ),
            ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
            ),
        ) );
    }
    private static function rows( string $table, int $id ): int {
        if ( $id < 1 ) { return 0;
        }
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE booking_id=%d", $id ) );
    }

    public static function run( array $input = array() ): array {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'permission_required' );
        }
        if ( true !== ( $input['confirm_isolated_test'] ?? false ) ) {
            return array( 'success' => false, 'error' => 'explicit_qa_confirmation_required' );
        }
        $key = 'booking.rescheduled';
        if ( empty( BookingMail::settings()['rescheduled'] ) ) {
            return array( 'success' => false, 'error' => 'owner_disabled_rescheduled_notice' );
        }
        if ( ! EmailNativeNonFinancialDesign::approved( $key ) ) {
            return array( 'success' => false, 'error' => 'validated_rescheduled_snapshot_not_published' );
        }

        global $wpdb, $wp_filter;
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $ref = 'HVACB-RESCHEDULE-QA-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
        $recipient = 'rescheduled-qa@example.invalid';
        $before = array(
            'smtp_count' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" ),
            'last_sent' => get_option( \HVACB\Support\LastSent::OPTION, null ),
            'shared_binding' => get_option( EmailNativeNonFinancialDesign::STATE_OPTION, null ),
            'confirmed_binding' => get_option( EmailDesignBinding::STATE_OPTION, null ),
            'request_binding' => get_option( EmailRequestDesign::STATE_OPTION, null ),
            'enquiry_approved' => EmailEnquiryDesign::approved(),
            'editor_id' => EmailNativeNonFinancialDesign::linked_campaign_id( $key ),
        );
        $id = 0; $started = false; $mode = 'fail'; $mails = array(); $checks = array();
        $originalRescheduled = $wp_filter['hvacb_booking_rescheduled'] ?? null;
        $originalEvent = $wp_filter['hvacb_booking_event'] ?? null;
        $originalPreMail = $wp_filter['pre_wp_mail'] ?? null;
        $originalMailer = $wp_filter['phpmailer_init'] ?? null;
        $native = null; $priority = 50; $accepted = 1;
        if ( $originalRescheduled instanceof \WP_Hook ) {
            foreach ( $originalRescheduled->callbacks as $p => $entries ) {
                foreach ( $entries as $entry ) {
                    $fn = $entry['function'] ?? null;
                    if ( ! $fn instanceof \Closure || (int) $p !== 50 ) { continue;
                    }
                    $file = str_replace( '\\', '/', (string) ( new \ReflectionFunction( $fn ) )->getFileName() );
                    if ( ! str_ends_with( $file, '/src/Notifications/BookingMail.php' ) ) { continue;
                    }
                    if ( $native ) { return array( 'success' => false, 'error' => 'ambiguous_rescheduled_native_listener' );
                    }
                    $native = $fn; $priority = (int) $p;
                    $accepted = (int) ( $entry['accepted_args'] ?? 1 );
                }
            }
        }
        if ( ! $native ) { return array( 'success' => false, 'error' => 'missing_rescheduled_native_listener' );
        }
        $checks['native_rescheduled_listener_found'] = true;
        $intercept = static function ( $previous, array $args ) use ( &$mails, &$mode ): bool {
            $mails[] = array( 'mode' => $mode, 'to' => (string) ( $args['to'] ?? '' ),
                'subject' => (string) ( $args['subject'] ?? '' ),
                'html' => (string) ( $args['message'] ?? '' ) );
            return $mode === 'success'; // Never call PHPMailer/SMTP.
        };
        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                throw new \RuntimeException( 'transaction_unavailable' );
            }
            $started = true;
            $start1 = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
            $start2 = gmdate( 'Y-m-d H:i:s', time() + 31 * DAY_IN_SECONDS );
            $start3 = gmdate( 'Y-m-d H:i:s', time() + 32 * DAY_IN_SECONDS );
            $end1 = gmdate( 'Y-m-d H:i:s', strtotime( $start1 . ' UTC' ) + HOUR_IN_SECONDS );
            $now = gmdate( 'Y-m-d H:i:s' );
            $ok = $wpdb->insert( $bookings, array(
                'booking_id' => $ref, 'status' => 'success', 'booking_mode' => 'scheduled',
                'source' => 'regression', 'is_test' => 0, 'is_enquiry' => 0,
                'customer_name' => 'Synthetic <b>Guest</b> & Co', 'customer_email' => $recipient,
                'customer_phone' => '+10000000000', 'email_verified' => 0,
                'marketing_opt_in' => 0, 'crm_sync_status' => 'pending',
                'service_location' => 'business', 'starts_at_utc' => $start1, 'ends_at_utc' => $end1,
                'currency' => 'INR', 'subtotal_minor' => 0, 'total_minor' => 0,
                'paid_minor' => 0, 'payment_state' => 'unpaid',
                'confirmation_status' => 'requested', 'fulfilment_status' => 'not_started',
                'created_at' => $now, 'updated_at' => $now,
            ) );
            if ( $ok !== 1 || (int) $wpdb->insert_id < 1 ) {
                throw new \RuntimeException( 'synthetic_booking_insert_failed' );
            }
            $id = (int) $wpdb->insert_id;
            if ( 1 !== $wpdb->insert( $items, array(
                'booking_id' => $id, 'product_id' => 0, 'variant_id' => null,
                'product_name' => 'Synthetic reschedule QA service', 'quantity' => 1,
                'duration_minutes' => 60, 'unit_minor' => 0, 'line_minor' => 0,
                'pricing_mode' => 'fixed', 'created_at' => $now,
            ) ) ) { throw new \RuntimeException( 'synthetic_item_insert_failed' );
            }
            $b = ( new \HVACB\Booking\BookingRepository() )->find( $id );
            if ( ! is_array( $b ) || (string) ( $b['booking_id'] ?? '' ) !== $ref
                || (string) ( $b['confirmation_status'] ?? '' ) !== 'requested'
                || (string) ( $b['booking_mode'] ?? '' ) !== 'scheduled' ) {
                throw new \RuntimeException( 'synthetic_booking_readback_failed' );
            }
            $wp_filter['hvacb_booking_rescheduled'] = new \WP_Hook();
            add_action( 'hvacb_booking_rescheduled', $native, $priority, $accepted );
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter( 'pre_wp_mail', $intercept, -999999, 2 );

            do_action( 'hvacb_booking_rescheduled', $b, $b );
            $checks['first_attempt_intercepted_failure'] = count( $mails ) === 1
                && $mails[0]['mode'] === 'fail';
            $checks['failed_rescheduled_claim_released'] = self::rows( $notices, $id ) === 0;
            $mode = 'success';
            do_action( 'hvacb_booking_rescheduled', $b, $b );
            $checks['failed_rescheduled_retry_accepted'] = count( $mails ) === 2;
            $checks['successful_rescheduled_claim_retained'] = self::rows( $notices, $id ) === 1;
            do_action( 'hvacb_booking_rescheduled', $b, $b );
            $checks['same_updated_time_is_deduplicated'] = count( $mails ) === 2
                && self::rows( $notices, $id ) === 1;
            $m = $mails[1] ?? array();
            $subject = (string) ( $m['subject'] ?? '' );
            $html = (string) ( $m['html'] ?? '' );
            $when1 = wp_date( 'D j M Y, g:i a', strtotime( $start1 . ' UTC' ) );
            $checks['requested_booking_uses_new_time'] = str_contains( $html, $when1 )
                && str_contains( $html, $ref );
            $checks['subject_contains_booking_ref'] = str_contains( $subject, $ref )
                && str_contains( strtolower( $subject ), 'rescheduled' );
            $checks['customer_name_is_html_escaped'] = str_contains( $html,
                'Synthetic &lt;b&gt;Guest&lt;/b&gt; &amp; Co' )
                && ! str_contains( $html, '<b>Guest</b>' );
            $checks['new_time_uses_site_timezone'] = $when1 === wp_date( 'D j M Y, g:i a', strtotime( $start1 . ' UTC' ) )
                && str_contains( $html, $when1 );
            $checks['no_unresolved_hvacb_tokens'] = ! str_contains( $html, '[[HVACB:' )
                && ! str_contains( $subject, '[[HVACB:' );
            $checks['no_false_confirmation_or_payment'] = ! preg_match(
                '/\b(?:confirmed|completed|paid|charged|approved|refunded)\b/i',
                wp_strip_all_tags( $html ) );
            $checks['existing_calendar_link_retained'] = str_contains( $html, 'Add to Google Calendar' )
                && str_contains( $html, 'calendar.google.com' );

            $b2 = $b; $b2['starts_at_utc'] = $start2;
            $b2['ends_at_utc'] = gmdate( 'Y-m-d H:i:s', strtotime( $start2 . ' UTC' ) + HOUR_IN_SECONDS );
            $b2['confirmation_status'] = 'confirmed';
            do_action( 'hvacb_booking_rescheduled', $b2, $b );
            $checks['different_new_time_sends_one_new_notice'] = count( $mails ) === 3
                && self::rows( $notices, $id ) === 2;
            $checks['confirmed_booking_supported_without_new_claims'] = str_contains(
                (string) ( $mails[2]['html'] ?? '' ),
                wp_date( 'D j M Y, g:i a', strtotime( $start2 . ' UTC' ) ) );
            do_action( 'hvacb_booking_rescheduled', $b2, $b );
            $checks['second_changed_time_duplicate_blocked'] = count( $mails ) === 3
                && self::rows( $notices, $id ) === 2;

            $b3 = $b; $b3['starts_at_utc'] = $start3;
            $off = static function () { return array( 'rescheduled' => 0 ); };
            add_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            try {
                do_action( 'hvacb_booking_rescheduled', $b3, $b );
                $checks['owner_disabled_switch_prevents_send'] = count( $mails ) === 3
                    && self::rows( $notices, $id ) === 2;
            } finally {
                remove_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            }
            $testB = $b3; $testB['is_test'] = 1;
            do_action( 'hvacb_booking_rescheduled', $testB, $b );
            $checks['test_booking_guard_prevents_send'] = count( $mails ) === 3
                && self::rows( $notices, $id ) === 2;
            $enquiry = $b3; $enquiry['is_enquiry'] = 1;
            do_action( 'hvacb_booking_rescheduled', $enquiry, $b );
            $checks['enquiry_guard_prevents_rescheduled_email'] = count( $mails ) === 3
                && self::rows( $notices, $id ) === 2;
            $nativeMail = array( 'subject' => 'Original', 'html' => '<body>Original</body>' );
            $vars = array( 'when' => $when1, 'reference' => $ref );
            $invalid = $b; $invalid['confirmation_status'] = 'declined';
            $checks['declined_state_never_uses_rescheduled_design'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'rescheduled', $invalid, $vars );
            $varsBlank = array( 'when' => '', 'reference' => $ref );
            $checks['missing_new_time_falls_back_to_native'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'rescheduled', $b, $varsBlank );
            $checks['unrelated_kind_untouched'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'confirmed', $b, $vars );
            $checks['only_synthetic_destination'] = ! array_filter( $mails,
                static fn( array $mail ): bool => (string) ( $mail['to'] ?? '' ) !== $recipient );
            $checks['editor_campaign_binding_unchanged'] = $before['editor_id'] ===
                EmailNativeNonFinancialDesign::linked_campaign_id( $key );
        } catch ( \Throwable $e ) {
            $checks['unexpected_regression_exception'] = false;
            $checks['error_detail'] = substr( $e->getMessage(), 0, 160 );
        } finally {
            if ( $originalRescheduled instanceof \WP_Hook ) { $wp_filter['hvacb_booking_rescheduled'] = $originalRescheduled;
            } else { unset( $wp_filter['hvacb_booking_rescheduled'] );
            }
            if ( $originalEvent instanceof \WP_Hook ) { $wp_filter['hvacb_booking_event'] = $originalEvent;
            } else { unset( $wp_filter['hvacb_booking_event'] );
            }
            if ( $originalPreMail instanceof \WP_Hook ) { $wp_filter['pre_wp_mail'] = $originalPreMail;
            } else { unset( $wp_filter['pre_wp_mail'] );
            }
            if ( $originalMailer instanceof \WP_Hook ) { $wp_filter['phpmailer_init'] = $originalMailer;
            } else { unset( $wp_filter['phpmailer_init'] );
            }
            if ( $started ) { $wpdb->query( 'ROLLBACK' );
            }
            wp_cache_delete( \HVACB\Support\LastSent::OPTION, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
        $remaining = array(
            'bookings' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE booking_id=%s", $ref ) ),
            'items' => self::rows( $items, $id ),
            'notices' => self::rows( $notices, $id ),
        );
        $checks['synthetic_transaction_rolled_back'] = array_sum( $remaining ) === 0;
        $checks['smtp_log_unchanged'] = $before['smtp_count'] ===
            (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $checks['last_sent_status_rolled_back'] = $before['last_sent'] ===
            get_option( \HVACB\Support\LastSent::OPTION, null );
        $checks['shared_site_design_bindings_unchanged'] = $before['shared_binding'] ===
            get_option( EmailNativeNonFinancialDesign::STATE_OPTION, null );
        $checks['confirmed_design_binding_unchanged'] = $before['confirmed_binding'] ===
            get_option( EmailDesignBinding::STATE_OPTION, null );
        $checks['request_design_binding_unchanged'] = $before['request_binding'] ===
            get_option( EmailRequestDesign::STATE_OPTION, null );
        $checks['enquiry_snapshot_unchanged'] = $before['enquiry_approved'] ===
            EmailEnquiryDesign::approved();
        $failed = array_keys( array_filter( $checks, static fn( $v ) => false === $v ) );
        return array( 'success' => ! $failed,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'intercepted_email_attempts' => count( $mails ),
            'remaining_fixture_rows' => $remaining,
            'no_external_mail_sent' => true );
    }
}
