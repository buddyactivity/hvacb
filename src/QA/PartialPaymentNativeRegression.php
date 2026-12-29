<?php
/**
 * Group 2: rollback-only native partial receipt regression.
 *
 * Inserts a synthetic .invalid booking, intercepts wp_mail, checks the REAL
 * BookingPartialPaymentReceipt -> BookingMail -> approved visual adapter path,
 * then SQL ROLLBACKs all fixture bookings/items/notices. No payment/order is
 * written and no external email is dispatched.
 */
namespace HVACB\QA;

use HVACB\Booking\BookingRepository;
use HVACB\Notifications\BookingMail;
use HVACB\Notifications\BookingPartialPaymentReceipt;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class PartialPaymentNativeRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
    }

    public static function run( array $input ): array {
        if ( true !== ( $input['confirm_isolated_test'] ?? false )
            || ! current_user_can( 'manage_options' )
            || ! current_user_can( 'mailerpress_manage_campaigns' ) ) {
            return array( 'success' => false, 'error' => 'explicit_isolated_test_authorization_required' );
        }
        if ( empty( BookingMail::settings()['payment_received'] )
            || ! EmailNativeNonFinancialDesign::approved( 'booking.payment_received' ) ) {
            return array( 'success' => false, 'error' => 'native_receipt_or_design_inactive' );
        }

        global $wpdb, $wp_filter;
        $table = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $ref = 'HVACB-PARTIAL-QA-' . substr( str_replace('-', '', wp_generate_uuid4()), 0, 10 );
        $email = 'partial-qa@example.invalid';
        $id = 0; $started = false; $calls = array(); $checks = array();
        $beforeLogs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$smtp}" );
        $originalPartial = $wp_filter['hvacb_booking_partial_payment_recorded'] ?? null;
        $originalEvent = $wp_filter['hvacb_booking_event'] ?? null;
        $originalPreMail = $wp_filter['pre_wp_mail'] ?? null;
        $originalMailer = $wp_filter['phpmailer_init'] ?? null;
        $intercept = static function ( $value, array $attrs ) use ( &$calls ): bool {
            $calls[] = array(
                'to' => (string) ( $attrs['to'] ?? '' ),
                'subject' => (string) ( $attrs['subject'] ?? '' ),
                'html' => (string) ( $attrs['message'] ?? '' ),
            );
            return true; // non-null short-circuits native SMTP before sending.
        };
        try {
            if ( false === $wpdb->query('START TRANSACTION') ) {
                throw new \RuntimeException('mysql_transaction_unavailable');
            }
            $started = true;
            $now = gmdate('Y-m-d H:i:s');
            $future = gmdate('Y-m-d H:i:s',time() + 10 * DAY_IN_SECONDS);
            $inserted = $wpdb->insert( $table, array(
                'booking_id' => $ref, 'status' => 'success',
                'booking_mode' => 'scheduled', 'source' => 'regression',
                'confirmation_status' => 'confirmed',
                'fulfilment_status' => 'not_started',
                'is_test' => 0, 'is_enquiry' => 0,
                'marketing_opt_in' => 0,
                'customer_name' => 'Synthetic Partial Guest',
                'customer_email' => $email, 'customer_phone' => '+10000000000',
                'email_verified' => 1, 'service_location' => 'business',
                'starts_at_utc' => $future, 'ends_at_utc' => $future,
                'currency' => 'INR', 'subtotal_minor' => 50000,
                'total_minor' => 50000, 'paid_minor' => 10000,
                'payment_state' => 'partial',
                'payment_evidence_status' => 'accepted',
                'crm_sync_status' => 'pending',
                'created_at' => $now, 'updated_at' => $now,
            ) );
            if ( 1 !== $inserted || (int) $wpdb->insert_id < 1 ) {
                throw new \RuntimeException('synthetic_booking_insert_failed');
            }
            $id = (int) $wpdb->insert_id;
            if ( 1 !== $wpdb->insert( $items, array(
                'booking_id' => $id,
                'product_id' => 0, 'variant_id' => null,
                'product_name' => 'Synthetic partial payment service',
                'quantity' => 1, 'duration_minutes' => 60,
                'unit_minor' => 50000, 'line_minor' => 50000,
                'pricing_mode' => 'fixed', 'created_at' => $now,
            ) ) ) { throw new \RuntimeException('synthetic_item_insert_failed');
            }
            $repo = new BookingRepository();
            $b = $repo->find($id);
            if ( ! is_array($b) || (int) $b['paid_minor'] !== 10000 ) {
                throw new \RuntimeException('synthetic_booking_readback_failed');
            }

            // Whitelist our one receipt listener; no other event/CRM/marketing
            // integration may observe this transient fixture.
            $wp_filter['hvacb_booking_partial_payment_recorded'] = new \WP_Hook();
            add_action( 'hvacb_booking_partial_payment_recorded',
                array( BookingPartialPaymentReceipt::class, 'on_payment' ), 50, 2 );
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter( 'pre_wp_mail', $intercept, -999999, 2 );

            do_action( 'hvacb_booking_partial_payment_recorded', $b, 10000 );
            $checks['first_positive_partial_emails_once'] = count($calls)===1;
            $checks['native_partial_email_uses_invalid_address'] =
                (string)($calls[0]['to']??'') === $email;
            $checks['native_partial_receipt_visual_introduction'] =
                str_contains((string)($calls[0]['html']??''), 'data-hvacb-native-financial="1"');
            $checks['paid_cumulative_is_native'] =
                str_contains((string)($calls[0]['html']??''), Currency::format(10000, 'INR'));
            $checks['due_balance_is_native'] =
                str_contains((string)($calls[0]['html']??''), Currency::format(40000, 'INR'));
            $checks['no_unresolved_template_tokens'] =
                ! str_contains((string)($calls[0]['html']??''),'[[HVACB:');
            $read = static function (int $bookingId) use($wpdb,$notices):array {
                return (array)$wpdb->get_col($wpdb->prepare(
                    "SELECT kind FROM {$notices} WHERE booking_id=%d ORDER BY kind",$bookingId));
            };
            $checks['first_cumulative_claim_saved'] =
                $read($id) === array('payment_received:partial:10000');
            do_action( 'hvacb_booking_partial_payment_recorded', $b, 10000 );
            $checks['repeat_same_partial_deduplicated'] =
                count($calls) === 1 && count($read($id)) === 1;
            $reported = $b; $reported['payment_evidence_status']='reported';
            do_action( 'hvacb_booking_partial_payment_recorded', $reported, 10000 );
            $checks['unverified_claim_not_emailed'] = count($calls)===1;

            if ( false === $wpdb->update($table,array(
                'paid_minor'=>20000,'updated_at'=>gmdate('Y-m-d H:i:s')
            ),array('id'=>$id),array('%d','%s'),array('%d'))) {
                throw new \RuntimeException('synthetic_second_payment_failed');
            }
            $b = $repo->find($id);
            do_action( 'hvacb_booking_partial_payment_recorded', $b, 20000 );
            $checks['new_paid_balance_creates_new_receipt'] = count($calls)===2
                && str_contains((string)($calls[1]['html']??''),Currency::format(30000,'INR'));
            $checks['two_versions_independent_claims'] =
                $read($id) === array('payment_received:partial:10000','payment_received:partial:20000');

            if ( false === $wpdb->update($table,array(
                'paid_minor'=>50000,'payment_state'=>'paid',
                'updated_at'=>gmdate('Y-m-d H:i:s')
            ),array('id'=>$id),array('%d','%s','%s'),array('%d'))) {
                throw new \RuntimeException('synthetic_full_payment_failed');
            }
            $b = $repo->find($id);
            do_action( 'hvacb_booking_partial_payment_recorded', $b, 50000 );
            $checks['fully_paid_does_not_trigger_partial'] = count($calls)===2;
            $sentFinal = BookingMail::send( 'payment_received', $b );
            $checks['existing_final_settlement_sender_works'] = $sentFinal && count($calls)===3;
            $checks['final_and_partial_claims_are_distinct'] =
                $read($id) === array(
                    'payment_received','payment_received:partial:10000',
                    'payment_received:partial:20000');
            $repeatFinal = BookingMail::send('payment_received',$b);
            $checks['final_receipt_deduplicated'] = !$repeatFinal && count($calls)===3;
            $checks['no_external_email_recipient'] = ! array_filter($calls,
                static fn(array $m):bool => ($m['to']??'')!==$email);

        } catch(\Throwable $e) {
            $checks['native_regression_exception'] = false;
            $checks['error_detail'] = substr($e->getMessage(),0,240);
        } finally {
            foreach ( array(
                'hvacb_booking_partial_payment_recorded'=>$originalPartial,
                'hvacb_booking_event'=>$originalEvent,
                'pre_wp_mail'=>$originalPreMail,
                'phpmailer_init'=>$originalMailer
            ) as $name=>$original ) {
                if($original instanceof \WP_Hook) { $wp_filter[$name]=$original;
                } else { unset($wp_filter[$name]);
                }
            }
            if ($started) { $wpdb->query('ROLLBACK');
            }
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
        }
        $remaining = array(
            'bookings'=>(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE booking_id=%s",$ref)),
            'items'=>$id>0?(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$items} WHERE booking_id=%d",$id)):0,
            'notices'=>$id>0?(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$notices} WHERE booking_id=%d",$id)):0,
        );
        $checks['all_fixtures_rolled_back'] = array_sum($remaining)===0;
        $checks['bit_smtp_log_unchanged'] = $beforeLogs===(int)$wpdb->get_var(
            "SELECT COUNT(*) FROM {$smtp}");
        $failed = array_keys(array_filter($checks,static fn($ok)=>!$ok));
        return array(
            'success'=>!$failed, 'passed_checks'=>count($checks)-count($failed),
            'failed_checks'=>$failed, 'checks'=>$checks,
            'fixture_rows_remaining'=>$remaining,
            'wp_mail_attempts_intercepted'=>count($calls),
            'no_external_mail_sent'=>true,
            'no_payment_or_fluentcart_order_created'=>true,
        );
    }

    public static function register_abilities():void {
        if(!function_exists('wp_register_ability')) { return;
        }
        wp_register_ability('hvacb-release-qa/partial-payment-native-regression',array(
            'label'=>'Rollback-only native partial vs final payment receipts, notices and SMTP interception',
            'description'=>'Synthetic .invalid booking; tests real MailerPress design + BookingMail, cumulative claims and final paid event; database rollback, no real email or payment.',
            'category'=>'hvacb-release-qa',
            'permission_callback'=>static fn():bool=>current_user_can('manage_options') &&
                current_user_can('mailerpress_manage_campaigns'),
            'execute_callback'=>static fn(array $input):array=>self::run($input),
            'input_schema'=>array('type'=>'object','properties'=>array(
                'confirm_isolated_test'=>array('type'=>'boolean')
            ),'required'=>array('confirm_isolated_test'),'additionalProperties'=>false),
            'output_schema'=>array('type'=>'object','properties'=>array(
                'success'=>array('type'=>'boolean')),'additionalProperties'=>true),
            'meta'=>array('show_in_rest'=>true,
                'acrossai'=>array('tab_group'=>'other',
                    'sub_group'=>'hvacb-release-qa',
                    'sub_group_label'=>'HVACB Release QA'),
                'mcp'=>array('public'=>false,'type'=>'tool'),
                'annotations'=>array('readonly'=>false,'destructive'=>false,'idempotent'=>false)),
        ));
    }
}
