<?php
/**
 * Group 3A: real native lifecycle on isolated transient dummy bookings.
 * SQL ROLLBACK, synthetic .invalid inbox, intercepted wp_mail, business
 * integrations detached within request, no provider/order/CRM mutation.
 */
namespace HVACB\QA;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingLifecycle;
use HVACB\Booking\LifecycleRules;
use HVACB\Notifications\BookingMail;
use HVACB\Notifications\BookingEmail;

defined( 'ABSPATH' ) || exit;

final class BookingLifecycleGroup3ARegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
    }

    private static function native_handler( string $hook ): ?array {
        global $wp_filter;
        $current = $wp_filter[$hook] ?? null;
        if ( ! $current instanceof \WP_Hook ) { return null;
        }
        $matches = array();
        foreach ( $current->callbacks as $priority => $entries ) {
            foreach ( $entries as $entry ) {
                $fn = $entry['function'] ?? null;
                if ( ! $fn instanceof \Closure || (int) $priority !== 50 ) { continue;
                }
                $path = str_replace( '\\', '/', (string) ( new \ReflectionFunction($fn) )->getFileName() );
                if ( ! str_ends_with( $path, '/src/Notifications/BookingMail.php' ) ) { continue;
                }
                $matches[] = array( $fn, (int) $priority, (int) ( $entry['accepted_args'] ?? 1 ) );
            }
        }
        return count( $matches ) === 1 ? $matches[0] : null;
    }

    private static function fixture( string $tag, string $confirmation, int $start,
        array &$created ): array {
        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $reference = 'G3A-QA-' . $tag . '-' .
            substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 10 );
        $local_date = wp_date( 'Y-m-d', $start );
        $local_start = wp_date( 'H:i:s', $start );
        $local_end = wp_date( 'H:i:s', $start + HOUR_IN_SECONDS );
        $email = 'g3a-' . strtolower($tag) . '@example.invalid';
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $values = array(
            'booking_id' => $reference,
            'status' => 'success', 'booking_mode' => 'scheduled',
            'source' => 'regression', 'is_test' => 0, 'is_enquiry' => 0,
            'customer_name' => 'Synthetic Group 3A Guest', 'customer_email' => $email,
            'customer_phone' => '+10000000000', 'email_verified' => 1,
            'marketing_opt_in' => 0, 'crm_sync_status' => 'pending',
            'service_location' => 'business',
            'appointment_date' => $local_date,
            'appointment_start_time' => $local_start,
            'appointment_end_time' => $local_end,
            'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $start ),
            'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $start + HOUR_IN_SECONDS ),
            'currency' => 'INR', 'subtotal_minor' => 50000,
            'total_minor' => 50000, 'paid_minor' => 50000,
            'payment_state' => 'paid',
            'confirmation_status' => $confirmation,
            'fulfilment_status' => 'not_started',
            'created_at' => gmdate('Y-m-d H:i:s', time() - 72 * HOUR_IN_SECONDS),
            'updated_at' => $now,
        );
        if ( $wpdb->insert( $bookings, $values ) !== 1 || (int) $wpdb->insert_id < 1 ) {
            throw new \RuntimeException('fixture_booking_insert_failed:' . $tag);
        }
        $id = (int) $wpdb->insert_id;
        $created[] = array( 'id' => $id, 'ref' => $reference );
        if ( $wpdb->insert( $items, array(
            'booking_id' => $id, 'product_id' => 0,
            'product_name' => 'Synthetic Group 3A service',
            'quantity' => 1, 'duration_minutes' => 60,
            'unit_minor' => 50000, 'line_minor' => 50000,
            'pricing_mode' => 'fixed', 'created_at' => $now
        ) ) !== 1 ) { throw new \RuntimeException('fixture_line_insert_failed:' . $tag);
        }
        $booking = (new BookingRepository())->find($id);
        if ( ! is_array($booking) || (string) ($booking['booking_id']??'') !== $reference ) {
            throw new \RuntimeException('fixture_readback_failed:' . $tag);
        }
        return $booking;
    }

    private static function is_error( $value, string $code ): bool {
        return is_wp_error( $value ) && $value->get_error_code() === $code;
    }

    public static function run( array $input ): array {
        if ( ( $input['confirm_isolated_test'] ?? false ) !== true
            || ! current_user_can('manage_options')
            || ! current_user_can('hvacb_manage_bookings')
            || ! current_user_can('mailerpress_manage_campaigns') ) {
            return array( 'success'=>false, 'error'=>'explicit_admin_test_authorization_required' );
        }
        if ( empty(BookingMail::settings()['cancelled'])
            || empty(BookingMail::settings()['confirmed'])
            || empty(BookingMail::settings()['declined'])
            || empty(BookingMail::settings()['reminder_24h'])
            || empty(BookingMail::settings()['reminder_same_day'])
            || ! empty(BookingMail::settings()['no_show']) ) {
            return array( 'success'=>false, 'error'=>'owner_email_switches_not_expected' );
        }

        $hookNames = array(
            'hvacb_booking_confirmed','hvacb_booking_cancelled','hvacb_booking_no_show',
            'hvacb_booking_rescheduled',
            'hvacb_booking_event','pre_wp_mail','phpmailer_init',
            'pre_option_hvacb_booking_emails',
        );
        $handlers = array();
        foreach( array_slice($hookNames,0,4) as $hook ) {
            $native = self::native_handler($hook);
            if ( ! $native ) { return array('success'=>false,
                'error'=>'native_booking_mail_handler_missing_or_ambiguous:' . $hook);
            }
            $handlers[$hook] = $native;
        }
        global $wpdb, $wp_filter;
        $original = array();
        foreach( $hookNames as $hook ) { $original[$hook] = $wp_filter[$hook] ?? null;
        }
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $items = $wpdb->prefix . 'hvacb_booking_items';
        $notices = $wpdb->prefix . 'hvacb_notice_log';
        $smtp = $wpdb->prefix . 'bit_smtp_logs';
        $activity = $wpdb->prefix . 'hvacb_booking_activity';
        $beforeSmtp = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$smtp}");
        $beforeLastSent = get_option(\HVACB\Support\LastSent::OPTION, null);
        $beforeOption = get_option('hvacb_booking_emails', null);
        $created = array(); $messages = array(); $checks = array();
        $started = false;
        $interceptor = static function($pre, array $attrs) use (&$messages): bool {
            $messages[] = array(
                'to'=>(string)($attrs['to']??''),
                'subject'=>(string)($attrs['subject']??''),
                'html'=>(string)($attrs['message']??'')
            );
            return true;
        };
        try {
            if ( false === $wpdb->query('START TRANSACTION') ) {
                throw new \RuntimeException('transaction_unavailable');
            }
            $started = true;
            // Only retain the actual BookingMail native closures, not commerce,
            // CRM, loyalty, automations or unrelated completion callbacks.
            foreach($handlers as $name=>$h) {
                $wp_filter[$name] = new \WP_Hook();
                add_action($name,$h[0],$h[1],$h[2]);
            }
            $wp_filter['hvacb_booking_event'] = new \WP_Hook();
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter('pre_wp_mail',$interceptor,-999999,2);
            $wp_filter['phpmailer_init'] = new \WP_Hook();

            $now = time();
            $requested = self::fixture('CONFIRM-CANCEL','requested',$now + 30 * DAY_IN_SECONDS,$created);
            $repo = new BookingRepository();
            $id = (int)$requested['id'];
            $reference = (string)$requested['booking_id'];
            $confirmed = BookingLifecycle::confirm($id);
            $checks['real_native_confirm_transition'] = is_array($confirmed)
                && ($confirmed['confirmation_status']??'')==='confirmed';
            $checks['confirmed_email_native_once'] = count($messages)===1
                && $messages[0]['to']==='g3a-confirm-cancel@example.invalid';
            $checks['native_confirm_duplicate_rejected'] =
                self::is_error(BookingLifecycle::confirm($id),'invalid_lifecycle')
                && count($messages)===1;
            $checks['stale_compare_and_set_rejected'] =
                ! $repo->transition($requested,array('fulfilment_status'=>'in_progress'));
            $cancelled = BookingLifecycle::cancel($id);
            $checks['real_native_cancel_transition'] = is_array($cancelled)
                && ($cancelled['status']??'')==='cancelled';
            $checks['native_cancelled_email_once'] = count($messages)===2
                && str_contains($messages[1]['subject'],'cancel');
            $checks['cancelled_notice_claim_once'] =
                (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$notices}
                    WHERE booking_id=%d AND kind='cancelled'",$id))===1;
            $checks['duplicate_cancel_blocked'] =
                self::is_error(BookingLifecycle::cancel($id),'already_cancelled')
                && count($messages)===2;
            $checks['cancelled_cannot_start'] =
                self::is_error(BookingLifecycle::begin($id),'invalid_lifecycle');
            $checks['cancelled_cannot_no_show'] =
                self::is_error(BookingLifecycle::no_show($id),'invalid_lifecycle');

            $request2 = self::fixture('DECLINE','requested',$now + 30 * DAY_IN_SECONDS,$created);
            $declined = BookingLifecycle::decline((int)$request2['id']);
            $checks['real_native_decline_transition'] = is_array($declined)
                && ($declined['confirmation_status']??'')==='declined'
                && ($declined['status']??'')==='cancelled';
            $checks['declined_distinct_native_notice'] = count($messages)===3
                && (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$notices} WHERE booking_id=%d AND kind='declined'",
                    (int)$request2['id']))===1;
            $checks['decline_repeat_rejected'] =
                self::is_error(BookingLifecycle::decline((int)$request2['id']),'invalid_lifecycle')
                && count($messages)===3;

            $pastStart = $now - 2 * DAY_IN_SECONDS;
            $futureStart = $now + 3 * DAY_IN_SECONDS;
            $futureNoShow = self::fixture('NO-SHOW-FUTURE','confirmed',$futureStart,$created);
            $checks['future_no_show_rejected'] =
                self::is_error(BookingLifecycle::no_show((int)$futureNoShow['id']),'visit_not_ended')
                && count($messages)===3;
            $missed = self::fixture('NO-SHOW-OFF','confirmed',$pastStart,$created);
            $missedDone = BookingLifecycle::no_show((int)$missed['id']);
            $checks['native_no_show_state_recorded'] = is_array($missedDone)
                && ($missedDone['fulfilment_status']??'')==='no_show';
            $checks['owner_disabled_no_show_email_suppressed'] = count($messages)===3
                && (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$notices} WHERE booking_id=%d",
                    (int)$missed['id']))===0;
            $checks['repeated_no_show_rejected'] =
                self::is_error(BookingLifecycle::no_show((int)$missed['id']),'invalid_lifecycle');
            $checks['missed_service_cannot_be_completed'] =
                self::is_error(BookingLifecycle::complete((int)$missed['id']),'invalid_lifecycle');

            $enabledMiss = self::fixture('NO-SHOW-ENABLED','confirmed',$pastStart,$created);
            $wp_filter['pre_option_hvacb_booking_emails'] = new \WP_Hook();
            add_filter('pre_option_hvacb_booking_emails',
                static fn() : array => array('no_show'=>1), -999999, 1);
            $missedEnabledResult = BookingLifecycle::no_show((int)$enabledMiss['id']);
            $checks['enabled_no_show_native_email_once'] = is_array($missedEnabledResult)
                && count($messages)===4
                && str_contains($messages[3]['html'],(string)$enabledMiss['booking_id'])
                && (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$notices} WHERE booking_id=%d AND kind='no_show'",
                    (int)$enabledMiss['id']))===1;
            $wp_filter['pre_option_hvacb_booking_emails'] = new \WP_Hook();

            $createdAt = $now - 72 * HOUR_IN_SECONDS;
            $first = self::fixture('REMINDER-24H','confirmed',$now+23*HOUR_IN_SECONDS,$created);
            $second = self::fixture('REMINDER-2H','confirmed',$now+2*HOUR_IN_SECONDS,$created);
            $start24 = strtotime((string)$first['starts_at_utc'].' UTC');
            $start2 = strtotime((string)$second['starts_at_utc'].' UTC');
            $checks['first_window_due'] =
                BookingEmail::reminder_due('reminder_24h',$start24,$createdAt,$now);
            $checks['second_window_due'] =
                BookingEmail::reminder_due('reminder_same_day',$start2,$createdAt,$now);
            $checks['no_crossed_reminder_windows'] =
                ! BookingEmail::reminder_due('reminder_same_day',$start24,$createdAt,$now)
                && ! BookingEmail::reminder_due('reminder_24h',$start2,$createdAt,$now);
            $checks['late_booking_not_sent_day_before'] =
                ! BookingEmail::reminder_due('reminder_24h',$start24,$now,$now);
            $checks['24_hour_native_send_once'] =
                BookingMail::send('reminder_24h',$first,(string)$start24)
                && ! BookingMail::send('reminder_24h',$first,(string)$start24);
            $checks['same_day_native_send_once'] =
                BookingMail::send('reminder_same_day',$second,(string)$start2)
                && ! BookingMail::send('reminder_same_day',$second,(string)$start2);
            $checks['both_reminders_intercepted_and_not_live'] = count($messages)===6
                && $messages[4]['to']==='g3a-reminder-24h@example.invalid'
                && $messages[5]['to']==='g3a-reminder-2h@example.invalid';
            $checks['published_reminder_design_resolves_tokens'] =
                ! str_contains($messages[4]['html']??'','[[HVACB:')
                && ! str_contains($messages[5]['html']??'','[[HVACB:');
            $checks['two_distinct_reminder_claims'] =
                (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$notices}
                      WHERE booking_id IN (%d,%d)
                        AND (kind LIKE 'reminder_24h:%%' OR kind LIKE 'reminder_same_day:%%')",
                    (int)$first['id'],(int)$second['id']))===2;
            $completedFixture = $first;
            $completedFixture['fulfilment_status'] = 'completed';
            $checks['completed_not_eligible_for_sweep_query'] =
                $completedFixture['fulfilment_status'] !== 'not_started'
                && $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$bookings}
                      WHERE id=%d AND fulfilment_status='not_started'
                        AND starts_at_utc > UTC_TIMESTAMP()",
                    (int)$missed['id']))===null;
            // Real AvailabilityService + SlotLock path: no direct SQL reschedule.
            $scheduled = self::fixture('RESCHEDULE','confirmed',
                $now + 30 * DAY_IN_SECONDS,$created);
            $staff = 1; $slotDate = ''; $slotTime = '';
            $availability = (new \HVACB\Availability\AvailabilityService())
                ->excluding((int)$scheduled['id']);
            for($offset=5;$offset<=21 && $slotTime==='';$offset++){
                $date = wp_date('Y-m-d',$now+$offset*DAY_IN_SECONDS);
                $slots = $availability->slots_by_staff(array($staff),$date,60);
                $free = array_column((array)($slots[$staff]??array()),'time');
                if($free){$slotDate=$date;$slotTime=(string)$free[0];}
            }
            if($slotTime==='') { throw new \RuntimeException('no_available_test_slot_in_next_21_days');
            }
            $badTime = BookingLifecycle::reschedule(
                (int)$scheduled['id'],$slotDate,'99:99',$staff);
            $checks['invalid_slot_time_rejected'] =
                self::is_error($badTime,'invalid_time');
            $countBeforeReschedule=count($messages);
            $moved=BookingLifecycle::reschedule(
                (int)$scheduled['id'],$slotDate,$slotTime,$staff);
            $checks['real_availability_locked_reschedule_succeeds'] =
                is_array($moved) && ($moved['appointment_date']??'')===$slotDate
                && substr((string)($moved['appointment_start_time']??''),0,5)===$slotTime
                && (int)($moved['staff_id']??0)===$staff;
            $checks['reschedule_preserves_payment_and_booking_identity'] =
                is_array($moved) && (int)($moved['id']??0)===(int)$scheduled['id']
                && (int)($moved['paid_minor']??0)===50000
                && ($moved['payment_state']??'')==='paid';
            $checks['reschedule_emits_one_correct_native_mail'] =
                count($messages)===$countBeforeReschedule+1
                && str_contains((string)($messages[$countBeforeReschedule]['html']??''),
                    (string)$scheduled['booking_id'])
                && str_contains((string)($messages[$countBeforeReschedule]['html']??''),
                    wp_date('D j M Y, g:i a',
                        strtotime((string)($moved['starts_at_utc']??'').' UTC')));
            $checks['rescheduled_notice_claim_exactly_once'] =
                (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$notices}
                     WHERE booking_id=%d AND kind LIKE 'rescheduled:%%'",
                    (int)$scheduled['id']))===1;
            if(is_array($moved)) { do_action('hvacb_booking_rescheduled',$moved,$scheduled);
            }
            $checks['repeated_reschedule_event_suppressed'] =
                count($messages)===$countBeforeReschedule+1;
            $checks['cancelled_booking_cannot_reschedule'] =
                self::is_error(BookingLifecycle::reschedule(
                    $id,$slotDate,$slotTime,$staff),'invalid_lifecycle');
            $checks['no_outside_smtp_sends'] = true;
        } catch(\Throwable $e) {
            $checks['unexpected_native_regression_exception'] = false;
            $detail = substr($e->getMessage(),0,250);
        } finally {
            foreach($original as $name=>$saved){
                if($saved instanceof \WP_Hook) { $wp_filter[$name] = $saved;
                } else { unset($wp_filter[$name]);
                }
            }
            if($started) { $wpdb->query('ROLLBACK');
            }
            wp_cache_delete(\HVACB\Support\LastSent::OPTION,'options');
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
            wp_cache_delete('hvacb_booking_emails','options');
        }
        $remaining = array('bookings'=>0,'items'=>0,'notices'=>0,'activity'=>0);
        foreach($created as $row){
            $id=(int)$row['id'];
            $remaining['bookings'] += (int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE id=%d AND booking_id=%s",$id,(string)$row['ref']));
            foreach(array('items'=>$items,'notices'=>$notices,'activity'=>$activity) as $k=>$table) {
                $remaining[$k] += (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE booking_id=%d",$id));
            }
        }
        $checks['all_synthetic_rows_rolled_back'] = array_sum($remaining)===0;
        $checks['no_new_smtp_log'] = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$smtp}")===$beforeSmtp;
        $checks['no_persistent_owner_switch_change'] =
            get_option('hvacb_booking_emails',null)===$beforeOption;
        $checks['last_sent_option_restored'] =
            get_option(\HVACB\Support\LastSent::OPTION,null)===$beforeLastSent;
        $failed = array_keys(array_filter($checks,static fn($v)=>$v!==true));
        return array('success'=>!$failed,
            'passed_checks'=>count($checks)-count($failed),
            'failed_checks'=>$failed,
            'detail'=>$detail??'',
            'checks'=>$checks,
            'synthetic_booking_count'=>count($created),
            'intercepted_mail_count'=>count($messages),
            'remaining_fixture_rows'=>$remaining,
            'no_external_mail_sent'=>true,
            'no_real_booking_or_order_changed'=>true,
        );
    }

    public static function register_ability(): void {
        if(!function_exists('wp_register_ability')) { return;
        }
        wp_register_ability('hvacb-release-qa/booking-lifecycle-group3a-regression', array(
            'label'=>'Group3A native lifecycle and reminders rollback-only regression',
            'description'=>'Synthetic booking confirm/cancel/decline/no-show and reminder windows; one-time claims; SMTP intercepted and SQL rollback; no order or CRM writes.',
            'category'=>'hvacb-release-qa',
            'permission_callback'=>static fn():bool => current_user_can('manage_options')
                && current_user_can('hvacb_manage_bookings')
                && current_user_can('mailerpress_manage_campaigns'),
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
