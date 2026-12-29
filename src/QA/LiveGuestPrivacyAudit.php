<?php
/**
 * Administrator-only, production-safe negative REST privilege tests.
 * Routes are invoked only as a synthetic unauthenticated visitor; no OTP-send,
 * real booking, real customer lookup, refunds, CRM or payment actions.
 * Short-lived public rate-limiter counters MAY increment.
 */
namespace HVACB\QA;

defined( 'ABSPATH' ) || exit;

final class LiveGuestPrivacyAudit {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'ability' ), 10 );
    }
    public static function ability(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/guest-privacy-boundaries', array(
            'label' => 'Verify live guest access restrictions without modifying customer records',
            'description' => 'Admin-only negative tests: private member, CRM match, plans, rewards, inbox, saved address, staff spoof and checkout token. Uses a synthetic invalid-domain address. No OTP, email, booking or payment; public rate-limiter counters can increment.',
            'category' => 'hvacb-release-qa',
            'execute_callback' => static function ( array $input = array() ): array { return self::run(); },
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'hvacb_manage_bookings' );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array(
                'type' => 'object',
                'properties' => array( 'success' => array( 'type' => 'boolean' ) ),
                'additionalProperties' => true,
            ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other',
                    'sub_group' => 'hvacb-release-qa', 'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
            ),
        ) );
    }
    private static function counts(): array {
        global $wpdb;
        $tables = array(
            'bookings' => 'hvacb_bookings', 'orders' => 'fct_orders',
            'contacts' => 'bit_crm_contacts', 'deals' => 'bit_crm_deals',
            'points' => 'hvacb_growth_events', 'emails' => 'bit_smtp_logs',
        );
        $out = array();
        foreach ( $tables as $key => $table ) {
            $out[ $key ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . $table );
        }
        return $out;
    }
    private static function call( string $method, string $route, array $body = array() ): array {
        $request = new \WP_REST_Request( $method, '/hvacb/v1/' . $route );
        if ( $method === 'POST' ) {
            $request->set_header( 'Content-Type', 'application/json' );
            $request->set_body( wp_json_encode( $body ) );
        }
        $response = rest_do_request( $request );
        if ( is_wp_error( $response ) ) {
            return array( 'status' => (int) ( $response->get_error_data()['status'] ?? 500 ),
                'code' => (string) $response->get_error_code(), 'data' => array() );
        }
        $data = (array) $response->get_data();
        return array( 'status' => (int) $response->get_status(),
            'code' => (string) ( $data['code'] ?? '' ),
            'data' => $data );
    }
    public static function run(): array {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'hvacb_manage_bookings' ) ) {
            return array( 'success' => false, 'error' => 'admin_only' );
        }
        if ( ! function_exists( 'rest_do_request' ) || ! class_exists( '\WP_REST_Request' ) ) {
            return array( 'success' => false, 'error' => 'rest_runtime_not_ready' );
        }

        $priorUser = get_current_user_id();
        $before = self::counts();
        $checks = array();
        $statuses = array();
        $interceptedMails = 0;
        $mailBlock = static function ( $previous ) use ( &$interceptedMails ) {
            ++$interceptedMails;
            return false; // block even accidental wp_mail from these negative requests
        };
        add_filter( 'pre_wp_mail', $mailBlock, -999999, 1 );
        $dummy = 'qa-privacy-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 ) . '@example.invalid';
        $private = array(
            array( 'GET', 'storefront/me' ),
            array( 'GET', 'plans/mine' ),
            array( 'GET', 'rewards/mine' ),
            array( 'GET', 'inbox' ),
            array( 'GET', 'inbox/threads/1/timeline' ),
            array( 'POST', 'inbox/read-all' ),
            array( 'POST', 'inbox/cases/1/status' ),
            array( 'POST', 'rewards/scratch/1/reveal' ),
            array( 'POST', 'customers/match' ),
        );
        try {
            wp_set_current_user( 0 );
            foreach ( $private as $pair ) {
                $key = strtolower( $pair[0] ) . '_' . str_replace( '/', '_', $pair[1] );
                $r = self::call( $pair[0], $pair[1], array( 'email' => $dummy,
                    'phone' => '+10000000000', 'status' => 'closed' ) );
                $checks[ $key ] = in_array( $r['status'], array( 401, 403 ), true )
                    && 'rest_no_route' !== $r['code'];
                $statuses[ $key ] = $r['status'];
            }

            $address = self::call( 'POST', 'booking-address-prefill', array( 'email' => $dummy ) );
            $checks['anonymous_address_prefill_denied'] = $address['status'] === 403
                && $address['code'] === 'verification_required';
            $statuses['anonymous_address_prefill_denied'] = $address['status'];

            $plans = self::call( 'POST', 'plans/options', array(
                'email' => $dummy, 'phone' => '+10000000000', 'staff_entry' => true,
                'items' => array(),
            ) );
            $checks['guest_cannot_spoof_staff_plan_lookup'] =
                $plans['status'] === 200 && empty( $plans['data']['verified'] )
                && empty( $plans['data']['plans'] );
            $statuses['guest_cannot_spoof_staff_plan_lookup'] = $plans['status'];

            $rewards = self::call( 'POST', 'rewards/verified', array( 'email' => $dummy ) );
            $checks['guest_cannot_read_rewards_without_otp'] =
                $rewards['status'] === 403 && $rewards['code'] === 'verification_required';
            $statuses['guest_cannot_read_rewards_without_otp'] = $rewards['status'];

            $booking = self::call( 'POST', 'bookings', array(
                'customer_email' => $dummy, 'staff_entry' => true, 'entry_state' => 'done',
                'payment_received' => 'full', 'customer_phone' => '+10000000000',
                'customer_name' => 'Synthetic security test',
            ) );
            $checks['guest_cannot_spoof_staff_booking_or_payment'] =
                $booking['status'] === 403 && $booking['code'] === 'email_not_verified';
            $statuses['guest_cannot_spoof_staff_booking_or_payment'] = $booking['status'];

            $handoff = self::call( 'POST', 'payments/online-handoff', array(
                'reference' => 'QA-NO-REAL-BOOKING', 'token' => 'invalid-qa-token',
            ) );
            $checks['invalid_checkout_token_hides_booking'] =
                $handoff['status'] === 404 && $handoff['code'] === 'not_found';
            $statuses['invalid_checkout_token_hides_booking'] = $handoff['status'];
        } catch ( \Throwable $e ) {
            $checks['unexpected_error'] = false;
            $statuses['unexpected_error'] = 'negative_test_exception';
        } finally {
            wp_set_current_user( $priorUser );
            remove_filter( 'pre_wp_mail', $mailBlock, -999999 );
        }
        $after = self::counts();
        $checks['no_booking_order_crm_points_or_email_written'] = $before === $after;
        $checks['no_mail_send_attempt'] = $interceptedMails === 0;
        $checks['admin_identity_restored'] = get_current_user_id() === $priorUser;
        $failed = array_keys( array_filter( $checks, static fn ( $passed ): bool => !$passed ) );
        return array(
            'success' => count( $failed ) === 0,
            'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed,
            'http_statuses' => $statuses,
            'no_persistent_business_records_changed' => $before === $after,
            'email_attempts_intercepted' => $interceptedMails,
            'notes' => 'Guest-only synthetic negative probes. Rate limiter counter table/transients may change. No OTP send or customer-identifying responses exposed.',
        );
    }
}
