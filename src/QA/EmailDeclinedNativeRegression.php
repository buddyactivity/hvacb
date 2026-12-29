<?php
/**
 * Rollback-only native declined-event regression.
 * Intercepts all wp_mail before SMTP; inserts only .invalid synthetic fixtures.
 */
namespace HVACB\QA;

use HVACB\Notifications\BookingMail;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Notifications\EmailEnquiryDesign;
use HVACB\Notifications\EmailDesignBinding;
use HVACB\Notifications\EmailRequestDesign;

defined( 'ABSPATH' ) || exit;

final class EmailDeclinedNativeRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
    }
    public static function register_ability(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-declined-native-regression', array(
            'label' => 'Isolated declined email retry, deduplication and native sender regression',
            'description' => 'Synthetic declined booking in a rollback transaction; pre_wp_mail blocks all real emails, no CRM/commerce or customers contacted.',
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
    private static function rows( string $table, int $booking ): int {
        if ( $booking < 1 ) { return 0;
        }
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE booking_id=%d", $booking ) );
    }

    public static function run( array $input = array() ): array {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'permission_required' );
        }
        if ( true !== ( $input['confirm_isolated_test'] ?? false ) ) {
            return array( 'success' => false, 'error' => 'explicit_test_confirmation_required' );
        }
        $key = 'booking.declined';
        if ( empty( BookingMail::settings()['declined'] ) ) {
            return array( 'success' => false, 'error' => 'declined_notice_disabled' );
        }
        if ( ! EmailNativeNonFinancialDesign::approved( $key ) ) {
            return array( 'success' => false, 'error' => 'declined_design_not_published' );
        }

        global $wpdb, $wp_filter;
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $ref = 'HVACB-DECLINED-QA-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
        $email = 'declined-qa@example.invalid';
        $beforeSmtp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $beforeRegistry = get_option( EmailEnquiryDesign::STATE_OPTION, null );
        $beforeM1 = get_option( EmailDesignBinding::STATE_OPTION, null );
        $beforeM2 = get_option( EmailRequestDesign::STATE_OPTION, null );
        $beforeCampaign = EmailNativeNonFinancialDesign::linked_campaign_id( $key );
        $id = 0; $started = false; $mode = 'fail'; $calls = array(); $checks = array();

        $originalCancelled = $wp_filter['hvacb_booking_cancelled'] ?? null;
        $originalEvent = $wp_filter['hvacb_booking_event'] ?? null;
        $originalPreMail = $wp_filter['pre_wp_mail'] ?? null;
        $originalMailer = $wp_filter['phpmailer_init'] ?? null;
        $originalCreated = $wp_filter['hvacb_booking_created'] ?? null;
        $native = null; $priority = 50; $accepted = 1;
        if ( $originalCancelled instanceof \WP_Hook ) {
            foreach ( $originalCancelled->callbacks as $p => $entries ) {
                foreach ( $entries as $entry ) {
                    $fn = $entry['function'] ?? null;
                    if ( ! $fn instanceof \Closure || (int) $p !== 50 ) { continue;
                    }
                    $filepath = str_replace( '\\', '/', (string) ( new \ReflectionFunction( $fn ) )->getFileName() );
                    if ( ! str_ends_with( $filepath, '/src/Notifications/BookingMail.php' ) ) { continue;
                    }
                    if ( $native ) { return array( 'success' => false, 'error' => 'ambiguous_native_cancelled_listener' );
                    }
                    $native = $fn; $priority = (int) $p;
                    $accepted = (int) ( $entry['accepted_args'] ?? 1 );
                }
            }
        }
        if ( ! $native ) { return array( 'success' => false, 'error' => 'missing_native_cancelled_listener' );
        }
        $checks['native_cancelled_listener_identified'] = true;
        $intercept = static function ( $previous, array $args ) use ( &$calls, &$mode ): bool {
            $calls[] = array(
                'mode' => $mode, 'to' => (string) ( $args['to'] ?? '' ),
                'subject' => (string) ( $args['subject'] ?? '' ),
                'html' => (string) ( $args['message'] ?? '' ),
            );
            return $mode === 'success'; // pre_wp_mail non-null return prevents PHPMailer/provider send.
        };

        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                throw new \RuntimeException( 'sql_transaction_failed' );
            }
            $started = true;
            $now = gmdate( 'Y-m-d H:i:s' );
            $start = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
            $end = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
            $inserted = $wpdb->insert( $bookings, array(
                'booking_id' => $ref, 'status' => 'success', 'booking_mode' => 'immediate',
                'source' => 'regression', 'is_test' => 0, 'is_enquiry' => 1,
                'marketing_opt_in' => 0,
                'customer_name' => 'Sample <b>Customer</b> & Co', 'customer_email' => $email,
                'customer_phone' => '+10000000000', 'email_verified' => 0,
                'crm_sync_status' => 'pending', 'service_location' => 'business',
                'starts_at_utc' => $start, 'ends_at_utc' => $end, 'currency' => 'INR',
                'subtotal_minor' => 0, 'total_minor' => 0, 'paid_minor' => 0,
                'payment_state' => 'unpaid', 'confirmation_status' => 'declined',
                'fulfilment_status' => 'not_started', 'created_at' => $now,
                'updated_at' => $now,
            ) );
            if ( 1 !== $inserted || (int) $wpdb->insert_id < 1 ) {
                throw new \RuntimeException( 'synthetic_declined_booking_insert_failed' );
            }
            $id = (int) $wpdb->insert_id;
            if ( 1 !== $wpdb->insert( $items, array(
                'booking_id' => $id, 'product_id' => 0, 'variant_id' => null,
                'product_name' => 'Synthetic declined service request', 'quantity' => 1,
                'duration_minutes' => 60, 'unit_minor' => 0, 'line_minor' => 0,
                'pricing_mode' => 'fixed', 'created_at' => $now,
            ) ) ) { throw new \RuntimeException( 'synthetic_line_insert_failed' );
            }
            $booking = ( new \HVACB\Booking\BookingRepository() )->find( $id );
            if ( ! is_array( $booking ) || (string) ( $booking['confirmation_status'] ?? '' ) !== 'declined'
                || (string) ( $booking['booking_id'] ?? '' ) !== $ref
                || empty( $booking['is_enquiry'] ) ) {
                throw new \RuntimeException( 'synthetic_declined_readback_failed' );
            }

            $wp_filter['hvacb_booking_cancelled'] = new \WP_Hook();
            add_action( 'hvacb_booking_cancelled', $native, $priority, $accepted );
            $wp_filter['hvacb_booking_created'] = new \WP_Hook();
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter( 'pre_wp_mail', $intercept, -999999, 2 );

            do_action( 'hvacb_booking_cancelled', $booking );
            $checks['first_failed_delivery_intercepted'] = count( $calls ) === 1
                && $calls[0]['mode'] === 'fail' && $calls[0]['to'] === $email;
            $checks['failed_claim_removed'] = self::rows( $notices, $id ) === 0;

            $mode = 'success';
            do_action( 'hvacb_booking_cancelled', $booking );
            $checks['retry_intercepted_successfully'] = count( $calls ) === 2;
            $checks['success_claim_retained'] = self::rows( $notices, $id ) === 1;
            do_action( 'hvacb_booking_cancelled', $booking );
            $checks['duplicate_event_does_not_send_again'] = count( $calls ) === 2
                && self::rows( $notices, $id ) === 1;

            $m = $calls[1] ?? array();
            $subject = (string) ( $m['subject'] ?? '' );
            $html = (string) ( $m['html'] ?? '' );
            $checks['declined_subject_uses_real_reference'] = str_contains( $subject, $ref )
                && str_contains( strtolower( $subject ), 'declined' );
            $checks['declined_html_has_escaped_customer'] = str_contains( $html,
                'Sample &lt;b&gt;Customer&lt;/b&gt; &amp; Co' )
                && ! str_contains( $html, '<b>Customer</b>' );
            $checks['declined_email_has_no_merge_tokens'] = ! str_contains( $html, '[[HVACB:' )
                && ! str_contains( $subject, '[[HVACB:' );
            $checks['declined_html_uses_reference'] = str_contains( $html, $ref );
            $checks['declined_message_does_not_promise_service_or_payment'] =
                ! preg_match( '/\b(?:confirmed|completed|paid|refunded|charged|approved)\b/i',
                    wp_strip_all_tags( $html ) );
            $checks['all_recipients_are_nonreal'] = ! array_filter( $calls,
                static fn( array $c ): bool => (string) ( $c['to'] ?? '' ) !== $email );

            if ( 1 !== $wpdb->delete( $notices,
                array( 'booking_id' => $id, 'kind' => 'declined' ), array( '%d', '%s' ) ) ) {
                throw new \RuntimeException( 'test_notice_clear_failed' );
            }
            $off = static function () { return array( 'declined' => 0 ); };
            add_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            try {
                do_action( 'hvacb_booking_cancelled', $booking );
                $checks['owner_disabled_declined_notification_blocked'] = count( $calls ) === 2
                    && self::rows( $notices, $id ) === 0;
            } finally {
                remove_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            }
            $testBooking = $booking;
            $testBooking['is_test'] = 1;
            do_action( 'hvacb_booking_cancelled', $testBooking );
            $checks['test_booking_does_not_send'] = count( $calls ) === 2
                && self::rows( $notices, $id ) === 0;

            $nativeMail = array( 'subject' => 'Native', 'html' => '<body>Native</body>' );
            $checks['enquiry_received_kind_unaffected'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'enquiry_received', $booking, array() );
            $checks['confirmed_kind_unaffected'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'confirmed', $booking, array() );
            $checks['request_received_kind_unaffected'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'request_received', $booking, array() );
            $notDeclined = $booking; $notDeclined['confirmation_status'] = 'cancelled';
            $checks['nondeclined_cancel_never_uses_declined_design'] = $nativeMail ===
                EmailNativeNonFinancialDesign::filter_booking( $nativeMail, 'declined', $notDeclined, array() );
            $checks['stable_editor_binding_preserved'] =
                $beforeCampaign === EmailNativeNonFinancialDesign::linked_campaign_id( $key );

        } catch ( \Throwable $e ) {
            $checks['regression_exception'] = false;
            $checks['error_detail'] = substr( $e->getMessage(), 0, 180 );
        } finally {
            if ( $originalCancelled instanceof \WP_Hook ) { $wp_filter['hvacb_booking_cancelled'] = $originalCancelled;
            } else { unset( $wp_filter['hvacb_booking_cancelled'] );
            }
            if ( $originalCreated instanceof \WP_Hook ) { $wp_filter['hvacb_booking_created'] = $originalCreated;
            } else { unset( $wp_filter['hvacb_booking_created'] );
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
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
        $remaining = array(
            'bookings' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE booking_id=%s", $ref ) ),
            'items' => self::rows( $items, $id ),
            'notices' => self::rows( $notices, $id ),
        );
        $checks['synthetic_rows_all_rolled_back'] = array_sum( $remaining ) === 0;
        $checks['smtp_logs_unchanged'] = $beforeSmtp === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $checks['shared_declined_and_enquiry_state_unchanged'] =
            $beforeRegistry === get_option( EmailEnquiryDesign::STATE_OPTION, null );
        $checks['confirmed_binding_unchanged'] = $beforeM1 === get_option( EmailDesignBinding::STATE_OPTION, null );
        $checks['request_binding_unchanged'] = $beforeM2 === get_option( EmailRequestDesign::STATE_OPTION, null );
        $failed = array_keys( array_filter( $checks, static fn( $v ) => false === $v ) );
        return array(
            'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'intercepted_email_attempts' => count( $calls ),
            'remaining_fixture_rows' => $remaining, 'no_external_mail_sent' => true,
        );
    }
}
