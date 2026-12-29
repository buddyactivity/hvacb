<?php
/**
 * Isolated enquiry mail regression: real native event, synthetic booking, intercepted
 * wp_mail, rollback. No actual customers, orders, payments, CRM or provider delivery.
 */
namespace HVACB\QA;

use HVACB\Notifications\BookingMail;
use HVACB\Notifications\EmailEnquiryDesign;
use HVACB\Notifications\EmailDesignBinding;
use HVACB\Notifications\EmailRequestDesign;

defined( 'ABSPATH' ) || exit;

final class EmailEnquiryNativeRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
    }

    public static function register_ability(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-enquiry-native-regression', array(
            'label' => 'Intercept native enquiry email, retry, duplicate and owner-disabled cases',
            'description' => 'Controlled synthetic native booking-created enquiry email, no external delivery; SQL transaction rollback and no permanent customer records.',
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
            return array( 'success' => false, 'error' => 'administrator_permissions_required' );
        }
        if ( true !== ( $input['confirm_isolated_test'] ?? false ) ) {
            return array( 'success' => false, 'error' => 'explicit_isolated_test_confirmation_required' );
        }
        if ( empty( BookingMail::settings()['enquiry_received'] ) ) {
            return array( 'success' => false, 'error' => 'enquiry_notification_is_owner_disabled' );
        }
        if ( ! is_array( EmailEnquiryDesign::approved() ) ) {
            return array( 'success' => false, 'error' => 'enquiry_immutable_snapshot_not_yet_active' );
        }

        global $wpdb, $wp_filter;
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $reference = 'HVACB-ENQUIRY-QA-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
        $email = 'enquiry-qa@example.invalid';
        $beforeSmtp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $beforeState = get_option( EmailEnquiryDesign::STATE_OPTION, null );
        $beforeM1 = get_option( EmailDesignBinding::STATE_OPTION, null );
        $beforeM2 = get_option( EmailRequestDesign::STATE_OPTION, null );
        $beforeLink = EmailEnquiryDesign::linked_campaign_id();
        $id = 0;
        $transaction = false;
        $mode = 'fail';
        $calls = array();
        $checks = array();

        $createdHook = $wp_filter['hvacb_booking_created'] ?? null;
        $eventHook = $wp_filter['hvacb_booking_event'] ?? null;
        $preMailHook = $wp_filter['pre_wp_mail'] ?? null;
        $smtpHook = $wp_filter['phpmailer_init'] ?? null;
        $listener = null;
        $listenerPriority = 50;
        $listenerArgs = 1;
        if ( $createdHook instanceof \WP_Hook ) {
            foreach ( $createdHook->callbacks as $priority => $entries ) {
                foreach ( $entries as $entry ) {
                    $fn = $entry['function'] ?? null;
                    if ( ! $fn instanceof \Closure || (int) $priority !== 50 ) { continue;
                    }
                    $file = str_replace( '\\', '/', (string) ( new \ReflectionFunction( $fn ) )->getFileName() );
                    if ( ! str_ends_with( $file, '/src/Notifications/BookingMail.php' ) ) { continue;
                    }
                    if ( null !== $listener ) {
                        return array( 'success' => false, 'error' => 'ambiguous_native_booking_created_listener' );
                    }
                    $listener = $fn;
                    $listenerPriority = (int) $priority;
                    $listenerArgs = (int) ( $entry['accepted_args'] ?? 1 );
                }
            }
        }
        if ( null === $listener ) { return array( 'success' => false, 'error' => 'missing_native_booking_created_listener' );
        }
        $checks['unique_native_created_listener'] = true;
        $mailIntercept = static function ( $previous, array $args ) use ( &$calls, &$mode ): bool {
            $calls[] = array( 'mode' => $mode, 'to' => (string) ( $args['to'] ?? '' ),
                'subject' => (string) ( $args['subject'] ?? '' ),
                'html' => (string) ( $args['message'] ?? '' ) );
            return $mode === 'success'; // A non-null pre_wp_mail result NEVER invokes PHPMailer.
        };

        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                throw new \RuntimeException( 'transaction_start_failed' );
            }
            $transaction = true;
            $now = gmdate( 'Y-m-d H:i:s' );
            $start = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
            $end = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
            $ok = $wpdb->insert( $bookings, array(
                'booking_id' => $reference, 'status' => 'success', 'booking_mode' => 'immediate',
                'source' => 'regression', 'is_test' => 0, 'is_enquiry' => 1,
                'marketing_opt_in' => 0, 'customer_name' => 'Sample <b>Customer</b> & Co',
                'customer_email' => $email, 'customer_phone' => '+10000000000',
                'email_verified' => 0, 'crm_sync_status' => 'pending',
                'service_location' => 'business', 'starts_at_utc' => $start,
                'ends_at_utc' => $end, 'currency' => 'INR',
                'subtotal_minor' => 0, 'total_minor' => 0, 'paid_minor' => 0,
                'payment_state' => 'unpaid', 'confirmation_status' => 'requested',
                'fulfilment_status' => 'not_started', 'created_at' => $now,
                'updated_at' => $now,
            ) );
            if ( 1 !== $ok || (int) $wpdb->insert_id < 1 ) {
                throw new \RuntimeException( 'synthetic_enquiry_insert_failed' );
            }
            $id = (int) $wpdb->insert_id;
            $ok = $wpdb->insert( $items, array(
                'booking_id' => $id, 'product_id' => 0, 'variant_id' => null,
                'product_name' => 'Synthetic enquiry test service', 'quantity' => 1,
                'duration_minutes' => 60, 'unit_minor' => 0, 'line_minor' => 0,
                'pricing_mode' => 'fixed', 'created_at' => $now,
            ) );
            if ( 1 !== $ok ) { throw new \RuntimeException( 'synthetic_item_insert_failed' );
            }
            $booking = ( new \HVACB\Booking\BookingRepository() )->find( $id );
            if ( ! is_array( $booking ) || empty( $booking['is_enquiry'] )
                || (string) ( $booking['booking_id'] ?? '' ) !== $reference ) {
                throw new \RuntimeException( 'synthetic_enquiry_readback_failed' );
            }

            // Isolate only the existing native booking-created listener, with all outbound email intercepted.
            $wp_filter['hvacb_booking_created'] = new \WP_Hook();
            add_action( 'hvacb_booking_created', $listener, $listenerPriority, $listenerArgs );
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter( 'pre_wp_mail', $mailIntercept, -999999, 2 );
            do_action( 'hvacb_booking_created', $booking );
            $checks['failed_send_was_intercepted'] = count( $calls ) === 1 && $calls[0]['mode'] === 'fail';
            $checks['failed_claim_released_for_retry'] = self::rows( $notices, $id ) === 0;
            $checks['recipient_is_synthetic_only'] = count( $calls ) === 1 && $calls[0]['to'] === $email;

            $mode = 'success';
            do_action( 'hvacb_booking_created', $booking );
            $checks['retry_attempt_intercepted'] = count( $calls ) === 2;
            $checks['successful_notice_claim_retained'] = self::rows( $notices, $id ) === 1;
            do_action( 'hvacb_booking_created', $booking );
            $checks['duplicate_suppressed'] = count( $calls ) === 2 && self::rows( $notices, $id ) === 1;

            $sent = $calls[1] ?? array();
            $html = (string) ( $sent['html'] ?? '' );
            $subject = (string) ( $sent['subject'] ?? '' );
            $checks['immutable_design_reference_inserted'] = str_contains( $subject, $reference )
                && str_contains( $html, $reference ) && str_contains( $subject, 'received' );
            $checks['customer_text_escaped'] = str_contains( $html, 'Sample &lt;b&gt;Customer&lt;/b&gt; &amp; Co' )
                && ! str_contains( $html, '<b>Customer</b>' );
            $checks['enquiry_service_not_price_confirmation'] = ! str_contains( $html, '[[HVACB:' )
                && ! preg_match( '/\b(?:confirmed|completed|paid|refunded|charged)\b/i', wp_strip_all_tags( $html ) )
                && str_contains( $html, 'Synthetic enquiry test service' ) === false;
            $checks['no_real_customer_recipient'] = ! array_filter( $calls, static function ( array $c ) use ( $email ): bool {
                return (string) ( $c['to'] ?? '' ) !== $email;
            } );

            if ( 1 !== $wpdb->delete( $notices,
                array( 'booking_id' => $id, 'kind' => 'enquiry_received' ), array( '%d', '%s' ) ) ) {
                throw new \RuntimeException( 'claim_cleanup_failed' );
            }
            $off = static function () { return array( 'enquiry_received' => 0 ); };
            add_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            try {
                do_action( 'hvacb_booking_created', $booking );
                $checks['native_owner_off_setting_blocks_send'] = count( $calls ) === 2
                    && self::rows( $notices, $id ) === 0;
            } finally {
                remove_filter( 'pre_option_hvacb_booking_emails', $off, -999999 );
            }
            $testBooking = $booking;
            $testBooking['is_test'] = 1;
            do_action( 'hvacb_booking_created', $testBooking );
            $checks['native_test_booking_guard_blocks_send'] = count( $calls ) === 2
                && self::rows( $notices, $id ) === 0;
            $native = array( 'subject' => 'native subject', 'html' => '<body>native body</body>' );
            $checks['confirmed_kind_untouched'] = $native === EmailEnquiryDesign::filter_booking( $native, 'confirmed', array(), array() );
            $checks['request_kind_untouched'] = $native === EmailEnquiryDesign::filter_booking( $native, 'request_received', array(), array() );
            $checks['draft_mapping_preserved'] = $beforeLink === EmailEnquiryDesign::linked_campaign_id();

        } catch ( \Throwable $e ) {
            $checks['no_regression_exception'] = false;
            $checks['error_detail'] = substr( $e->getMessage(), 0, 160 );
        } finally {
            if ( $createdHook instanceof \WP_Hook ) { $wp_filter['hvacb_booking_created'] = $createdHook;
            } else { unset( $wp_filter['hvacb_booking_created'] );
            }
            if ( $eventHook instanceof \WP_Hook ) { $wp_filter['hvacb_booking_event'] = $eventHook;
            } else { unset( $wp_filter['hvacb_booking_event'] );
            }
            if ( $preMailHook instanceof \WP_Hook ) { $wp_filter['pre_wp_mail'] = $preMailHook;
            } else { unset( $wp_filter['pre_wp_mail'] );
            }
            if ( $smtpHook instanceof \WP_Hook ) { $wp_filter['phpmailer_init'] = $smtpHook;
            } else { unset( $wp_filter['phpmailer_init'] );
            }
            if ( $transaction ) { $wpdb->query( 'ROLLBACK' );
            }
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }

        $remaining = array(
            'bookings' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE booking_id=%s", $reference ) ),
            'items' => self::rows( $items, $id ),
            'notices' => self::rows( $notices, $id ),
        );
        $checks['all_synthetic_rows_rolled_back'] = 0 === array_sum( $remaining );
        $checks['smtp_delivery_log_unchanged'] = $beforeSmtp === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $checks['enquiry_design_option_preserved'] = $beforeState === get_option( EmailEnquiryDesign::STATE_OPTION, null );
        $checks['confirmed_design_option_preserved'] = $beforeM1 === get_option( EmailDesignBinding::STATE_OPTION, null );
        $checks['request_design_option_preserved'] = $beforeM2 === get_option( EmailRequestDesign::STATE_OPTION, null );
        $failed = array_keys( array_filter( $checks, static fn( $v ) => false === $v ) );
        return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'intercepted_email_attempts' => count( $calls ),
            'remaining_fixture_rows' => $remaining,
            'no_external_mail_sent' => true );
    }
}
