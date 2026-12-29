<?php
/** Admin-only, rollback-only Request received email integration regression.
 * Never approves a MailerPress design, sends a customer email, or retains a booking.
 */
namespace HVACB\QA;

use HVACB\Notifications\BookingMail;
use HVACB\Notifications\EmailRequestDesign;
use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EmailRequestNativeRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'ability' ), 10 );
    }
    public static function ability(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-request-native-regression', array(
            'label' => 'Test request-received native mail with intercept and rollback',
            'description' => 'Admin-only explicit QA: transactionally insert an artificial booking, intercept all wp_mail, simulate fail/retry/dedupe, and temporarily inject the compiled draft as a nonpersistent approved-option override. Never approves or sends.',
            'category' => 'hvacb-release-qa',
            'execute_callback' => static function ( array $input ): array { return self::run( $input ); },
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(
                'confirm_isolated_test' => array( 'type' => 'boolean' ) ),
                'required' => array( 'confirm_isolated_test' ), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
            ),
        ) );
    }
    private static function count_rows( string $table, int $id ): int {
        if ( $id < 1 ) { return 0;
        }
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE booking_id=%d", $id ) );
    }
    public static function run( array $input = array() ): array {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'admin_permission_required' );
        }
        if ( true !== ( $input['confirm_isolated_test'] ?? false ) ) {
            return array( 'success' => false, 'error' => 'explicit_test_confirmation_required' );
        }
        if ( empty( BookingMail::settings()['request_received'] ) ) {
            return array( 'success' => false, 'error' => 'request_received_owner_disabled' );
        }
        if ( EmailRequestDesign::approved() ) {
            return array( 'success' => false, 'error' => 'already_approved_do_not_override' );
        }
        $state = EmailRequestDesign::state();
        $draftId = (int) ( $state['draft_campaign_id'] ?? 0 );
        $draft = EmailRequestDesign::read_draft( $draftId );
        if ( ! $draft ) { return array( 'success' => false, 'error' => 'linked_compiled_draft_invalid' );
        }
        $config = BusinessConfiguration::get();
        $industry = sanitize_key( (string) ( $config['industry'] ?? BusinessContext::type() ) );
        $hash = hash( 'sha256', EmailRequestDesign::KEY . "\0" . $industry . "\0"
            . $draft['subject'] . "\0" . $draft['html'] );
        if ( $hash !== $draft['hash'] ) {
            return array( 'success' => false, 'error' => 'compiled_revision_changed' );
        }
        $optionName = EmailRequestDesign::SNAP_PREFIX . $hash;
        $snapshot = array( 'version' => 2, 'key' => EmailRequestDesign::KEY,
            'industry' => $industry, 'campaign_id' => $draftId,
            'editor_hash' => $draft['editor_hash'], 'subject' => $draft['subject'],
            'html' => $draft['html'], 'hash' => $hash,
            'approved_at' => gmdate( 'Y-m-d H:i:s' ), 'approved_by' => get_current_user_id() );
        global $wpdb, $wp_filter;
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $reference = 'HVACB-REQUEST-QA-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
        $id = 0; $started = false; $mode = 'fail';
        $calls = array();
        $beforeSmtp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $beforeApproval = get_option( EmailRequestDesign::STATE_OPTION, null );
        $beforeM1 = get_option( \HVACB\Notifications\EmailDesignBinding::STATE_OPTION, array() );

        $originalCreated = $wp_filter['hvacb_booking_created'] ?? null;
        $originalEvent = $wp_filter['hvacb_booking_event'] ?? null;
        $originalPreMail = $wp_filter['pre_wp_mail'] ?? null;
        $originalMailer = $wp_filter['phpmailer_init'] ?? null;
        $callback = null; $priority = 50; $accepted = 1;
        if ( $originalCreated instanceof \WP_Hook ) {
            foreach ( $originalCreated->callbacks as $p => $entries ) {
                foreach ( $entries as $entry ) {
                    $fn = $entry['function'] ?? null;
                    if ( ! $fn instanceof \Closure || (int) $p !== 50 ) { continue;
                    }
                    $reflection = new \ReflectionFunction( $fn );
                    $file = str_replace( '\\', '/', (string) $reflection->getFileName() );
                    if ( str_ends_with( $file, '/src/Notifications/BookingMail.php' ) ) {
                        if ( $callback ) { return array( 'success' => false, 'error' => 'ambiguous_native_listener' );
                        }
                        $callback = $fn;
                        $priority = (int) $p;
                        $accepted = (int) ( $entry['accepted_args'] ?? 1 );
                    }
                }
            }
        }
        if ( ! $callback ) { return array( 'success' => false, 'error' => 'native_listener_missing' );
        }

        $mailIntercept = static function ( $previous, array $args ) use ( &$calls, &$mode ) {
            $calls[] = array( 'mode' => $mode, 'to' => (string) ( $args['to'] ?? '' ),
                'subject' => (string) ( $args['subject'] ?? '' ),
                'html' => (string) ( $args['message'] ?? '' ) );
            return $mode === 'success'; // Non-null prevents any PHPMailer/provider delivery.
        };
        $fakeApprovedState = static function () use ( $state, $hash, $optionName ) {
            return array( EmailRequestDesign::KEY => array_merge( $state, array(
                'approved_hash' => $hash, 'approved_option' => $optionName ) ) );
        };
        $fakeSnapshot = static function () use ( $snapshot ) { return $snapshot; };
        $checks = array( 'native_created_listener_found' => true );
        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                throw new \RuntimeException( 'start_transaction_failed' );
            }
            $started = true;
            $now = gmdate( 'Y-m-d H:i:s' );
            $start = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
            $end = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
            $insert = $wpdb->insert( $bookings, array(
                'booking_id' => $reference, 'status' => 'success', 'booking_mode' => 'immediate',
                'source' => 'regression', 'is_test' => 0, 'is_enquiry' => 0,
                'marketing_opt_in' => 0, 'customer_name' => 'Sample <b>Customer</b> & Co',
                'customer_email' => 'request-qa@example.invalid', 'customer_phone' => '+10000000000',
                'email_verified' => 0, 'crm_sync_status' => 'pending',
                'service_location' => 'business', 'starts_at_utc' => $start,
                'ends_at_utc' => $end, 'currency' => 'INR',
                'subtotal_minor' => 0, 'total_minor' => 0, 'paid_minor' => 0,
                'payment_state' => 'unpaid', 'confirmation_status' => 'requested',
                'fulfilment_status' => 'not_started', 'created_at' => $now,
                'updated_at' => $now,
            ) );
            if ( $insert !== 1 || (int) $wpdb->insert_id < 1 ) {
                throw new \RuntimeException( 'synthetic_booking_insert_failed' );
            }
            $id = (int) $wpdb->insert_id;
            $insert = $wpdb->insert( $items, array(
                'booking_id' => $id, 'product_id' => 0, 'variant_id' => null,
                'product_name' => 'Synthetic service request QA', 'quantity' => 1,
                'duration_minutes' => 60, 'unit_minor' => 0, 'line_minor' => 0,
                'pricing_mode' => 'fixed', 'created_at' => $now,
            ) );
            if ( $insert !== 1 ) { throw new \RuntimeException( 'synthetic_service_insert_failed' );
            }
            $b = ( new \HVACB\Booking\BookingRepository() )->find( $id );
            if ( ! is_array( $b ) || (string) $b['booking_id'] !== $reference
                || (string) $b['confirmation_status'] !== 'requested' ) {
                throw new \RuntimeException( 'synthetic_booking_readback_failed' );
            }

            // Replace global event listeners only during this current request.
            $wp_filter['hvacb_booking_created'] = new \WP_Hook();
            add_action( 'hvacb_booking_created', $callback, $priority, $accepted );
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter( 'pre_wp_mail', $mailIntercept, -999999, 2 );

            do_action( 'hvacb_booking_created', $b ); // first attempt, intercepted failure
            $checks['first_mail_intercepted_failure'] = count( $calls ) === 1
                && $calls[0]['mode'] === 'fail';
            $checks['failed_notice_claim_released'] = self::count_rows( $notices, $id ) === 0;
            $checks['native_subject_used_before_approval'] = str_contains(
                (string) ( $calls[0]['subject'] ?? '' ), $reference )
                && str_contains( (string) ( $calls[0]['subject'] ?? '' ), 'received' );

            $mode = 'success';
            do_action( 'hvacb_booking_created', $b ); // accepted without actual delivery
            $checks['retry_success_intercepted'] = count( $calls ) === 2;
            $checks['successful_notice_claim_retained'] = self::count_rows( $notices, $id ) === 1;
            do_action( 'hvacb_booking_created', $b );
            $checks['duplicate_event_does_not_send'] = count( $calls ) === 2
                && self::count_rows( $notices, $id ) === 1;
            $cleared = $wpdb->delete( $notices, array( 'booking_id' => $id,
                'kind' => 'request_received' ), array( '%d', '%s' ) );
            if ( $cleared !== 1 ) { throw new \RuntimeException( 'synthetic_claim_clear_failed' );
            }

            // An approved snapshot is simulated in read-only option filters and
            // never written to wp_options. Tests the actual live native mail hook.
            add_filter( 'pre_option_' . EmailRequestDesign::STATE_OPTION, $fakeApprovedState, -999999 );
            add_filter( 'pre_option_' . $optionName, $fakeSnapshot, -999999 );
            try {
                $checks['in_memory_approved_snapshot_valid'] =
                    is_array( EmailRequestDesign::approved() );
                do_action( 'hvacb_booking_created', $b );
                $approved = $calls[2] ?? array();
                $html = (string) ( $approved['html'] ?? '' );
                $checks['approved_request_subject_from_draft'] = count( $calls ) === 3
                    && (string) ( $approved['subject'] ?? '' ) !== (string) ( $calls[1]['subject'] ?? '' )
                    && str_contains( (string) ( $approved['subject'] ?? '' ), $reference );
                $checks['approved_body_escapes_customer'] = str_contains(
                    $html, 'Sample &lt;b&gt;Customer&lt;/b&gt; &amp; Co' )
                    && ! str_contains( $html, '<b>Customer</b>' );
                $checks['approved_body_has_service_and_no_unresolved_tokens'] = str_contains(
                    $html, 'Synthetic service request QA' )
                    && ! str_contains( $html, '[[HVACB:' );
                $checks['approved_send_once_with_claim'] = self::count_rows( $notices, $id ) === 1;
                do_action( 'hvacb_booking_created', $b );
                $checks['approved_duplicate_suppressed'] = count( $calls ) === 3;
            } finally {
                remove_filter( 'pre_option_' . $optionName, $fakeSnapshot, -999999 );
                remove_filter( 'pre_option_' . EmailRequestDesign::STATE_OPTION, $fakeApprovedState, -999999 );
            }
            $wpdb->delete( $notices, array( 'booking_id' => $id,
                'kind' => 'request_received' ), array( '%d', '%s' ) );
            $settingOff = static function () { return array( 'request_received' => 0 ); };
            add_filter( 'pre_option_hvacb_booking_emails', $settingOff, -999999 );
            try {
                do_action( 'hvacb_booking_created', $b );
                $checks['owner_disabled_setting_blocks_send'] = count( $calls ) === 3
                    && self::count_rows( $notices, $id ) === 0;
            } finally {
                remove_filter( 'pre_option_hvacb_booking_emails', $settingOff, -999999 );
            }
            $blocked = $b;
            $blocked['is_test'] = 1;
            do_action( 'hvacb_booking_created', $blocked );
            $checks['test_booking_blocks_send'] = count( $calls ) === 3
                && self::count_rows( $notices, $id ) === 0;
            $checks['recipient_is_synthetic_only'] = count( $calls ) === 3
                && count( array_filter( $calls, static fn( array $c ): bool =>
                    (string) ( $c['to'] ?? '' ) !== 'request-qa@example.invalid' ) ) === 0;
            $checks['m1_event_unaffected'] = array( 'subject' => 'native' ) ===
                EmailRequestDesign::filter_booking( array( 'subject' => 'native' ),
                    'confirmed', array(), array() );
        } catch ( \Throwable $e ) {
            $checks['unexpected_error'] = false;
            $checks['error_detail'] = substr( $e->getMessage(), 0, 190 );
        } finally {
            // No global mutations survive this REST request. No customer or contact
            // source is queried, and no external email is attempted.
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
            remove_filter( 'pre_option_' . EmailRequestDesign::STATE_OPTION, $fakeApprovedState, -999999 );
            remove_filter( 'pre_option_' . $optionName, $fakeSnapshot, -999999 );
            if ( $started ) { $wpdb->query( 'ROLLBACK' );
            }
            wp_cache_delete( 'hvacb_email_last_sent', 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
        $remaining = array(
            'bookings' => (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE booking_id=%s", $reference ) ),
            'items' => self::count_rows( $items, $id ),
            'notices' => self::count_rows( $notices, $id ),
        );
        $checks['temporary_fixture_rolled_back'] = array_sum( $remaining ) === 0;
        $checks['smtp_logs_unchanged'] = $beforeSmtp === (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$smtp}" );
        $checks['m2_store_unapproved_and_unchanged'] =
            $beforeApproval === get_option( EmailRequestDesign::STATE_OPTION, null )
            && null === EmailRequestDesign::approved();
        $checks['m1_approval_state_unchanged'] =
            $beforeM1 === get_option( \HVACB\Notifications\EmailDesignBinding::STATE_OPTION, array() );
        $failed = array_keys( array_filter( $checks, static fn( $v ) => $v === false ) );
        return array( 'success' => count( $failed ) === 0,
            'passed_checks' => count( array_filter( $checks, static fn( $v ) => $v === true ) ),
            'failed_checks' => $failed,
            'checks' => $checks,
            'intercepted_email_attempts' => count( $calls ),
            'remaining_fixture_rows' => $remaining,
            'no_external_mail_sent' => true );
    }
}
