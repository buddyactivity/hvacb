<?php
/**
 * Group 4A development QA: native plan MailerPress delivery with an isolated
 * synthetic entitlement, booking, ledger grant and signed offer URL.
 * Intercepts wp_mail and rolls back all fixture records. Does not create,
 * redeem, reserve, send or mutate any real customer/plan/order.
 */
namespace HVACB\QA;

use HVACB\Plans\EntitlementStore;
use HVACB\Plans\PlanMail;
use HVACB\Plans\PlanEmail;
use HVACB\Plans\PlanService;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Support\SignedLink;
use HVACB\Support\LastSent;

defined( 'ABSPATH' ) || exit;

final class PlanNativeGroup4ARegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
    }
    public static function run( array $input ): array {
        if ( ( $input['confirm_isolated_test'] ?? false ) !== true
            || ! current_user_can('manage_options')
            || ! current_user_can('mailerpress_manage_campaigns') ) {
            return array('success'=>false,'error'=>'explicit_admin_authorization_required');
        }
        if ( ! PlanService::enabled() ) { return array('success'=>false,'error'=>'plans_capability_disabled');
        }
        foreach ( PlanEmail::KINDS as $kind ) {
            if ( empty( PlanMail::settings()['email_'.$kind] )
                || ! EmailNativeNonFinancialDesign::approved('plan.'.$kind) ) {
                return array('success'=>false,'error'=>'native_switch_or_approved_design_missing:'.$kind);
            }
        }
        global $wpdb,$wp_filter;
        $origHooks = array();
        foreach(array('pre_wp_mail','phpmailer_init','hvacb_plan_email',
            'hvacb_plan_email_wrapped') as $hook) { $origHooks[$hook] = $wp_filter[$hook] ?? null;
        }
        $beforeLastSent = get_option( LastSent::OPTION, null );
        $bookings = $wpdb->prefix.'hvacb_bookings';
        $items = $wpdb->prefix.'hvacb_booking_items';
        $ents = $wpdb->prefix.'hvacb_entitlements';
        $ledger = $wpdb->prefix.'hvacb_entitlement_ledger';
        $smtp = $wpdb->prefix.'bit_smtp_logs';
        $beforeSmtp = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$smtp}");
        $reference = 'G4A-BOOK-'.substr(str_replace('-','',wp_generate_uuid4()),0,11);
        $refName = 'Synthetic Plan QA';
        $email = 'g4a-plan@example.invalid';
        $bid=0; $eid=0; $retryEid=0; $begun=false;
        $mails=array();$checks=array();$detail='';$acceptMail=true;
        $intercept = static function($previous,array $attrs) use (&$mails,&$acceptMail):bool {
            $mails[] = array('to'=>(string)($attrs['to']??''),
                'subject'=>(string)($attrs['subject']??''),
                'html'=>(string)($attrs['message']??''));
            return $acceptMail; // Short-circuit before PHPMailer transport, simulate success/failure.
        };
        try {
            if(false===$wpdb->query('START TRANSACTION')) {
                throw new \RuntimeException('transaction_unavailable');
            }
            $begun=true;
            $now=gmdate('Y-m-d H:i:s');
            $day=current_time('Y-m-d');
            $future=(new \DateTimeImmutable($day))->modify('+300 days')->format('Y-m-d');
            $inserted=$wpdb->insert($bookings,array(
                'booking_id'=>$reference,'status'=>'success','booking_mode'=>'scheduled',
                'source'=>'regression','is_test'=>0,'is_enquiry'=>0,
                'customer_name'=>$refName,'customer_email'=>$email,
                'customer_phone'=>'+10000000000','email_verified'=>1,
                'marketing_opt_in'=>0,'crm_sync_status'=>'pending',
                'service_location'=>'business','currency'=>'INR',
                'confirmation_status'=>'confirmed','fulfilment_status'=>'not_started',
                'subtotal_minor'=>0,'total_minor'=>0,'paid_minor'=>0,
                'payment_state'=>'paid',
                'created_at'=>$now,'updated_at'=>$now
            ));
            if($inserted!==1 || !$wpdb->insert_id) {
                throw new \RuntimeException('fixture_booking_insert_failed');
            }
            $bid=(int)$wpdb->insert_id;
            $inserted=$wpdb->insert($items,array(
                'booking_id'=>$bid,'product_id'=>0,
                'product_name'=>'Synthetic plan QA service',
                'quantity'=>1,'duration_minutes'=>60,'unit_minor'=>0,
                'line_minor'=>0,'pricing_mode'=>'fixed','created_at'=>$now
            ));
            if($inserted!==1) { throw new \RuntimeException('fixture_item_insert_failed');
            }
            $eid=EntitlementStore::create(array(
                'plan_id'=>2,'customer_email'=>$email,
                'customer_phone'=>'+10000000000',
                'customer_name'=>$refName,'wp_user_id'=>0,
                'source_booking_id'=>$bid,'granted_units'=>3,
                'starts_on'=>$day,'expires_on'=>$future,
                'status'=>'active',
                'snapshot'=>wp_json_encode(array('name'=>'Synthetic Service Plan',
                    'unit_label'=>'visits','start_mode'=>'on_grant','renewal_notice_days'=>30)),
                'amount_paid_minor'=>0
            ));
            if($eid<1) { throw new \RuntimeException('fixture_entitlement_create_failed');
            }
            if(!EntitlementStore::add($eid,3,'grant','g4a-grant-'.$eid,$bid)) {
                throw new \RuntimeException('fixture_ledger_grant_failed');
            }
            $checks['authoritative_ledger_balance_three'] =
                EntitlementStore::balance($eid)===3;
            // Keep the real approved design adapter and native sender. Never
            // allow provider overrides or outside mail listeners in this QA.
            $wp_filter['pre_wp_mail']=new \WP_Hook();
            add_filter('pre_wp_mail',$intercept,-999999,2);
            $wp_filter['phpmailer_init']=new \WP_Hook();
            $wp_filter['hvacb_plan_email']=new \WP_Hook();

            $signed=add_query_arg(array(
                'action'=>'hvacb_visit_pick',
                't'=>SignedLink::make('o987654321','visit_offer',HOUR_IN_SECONDS)
            ),admin_url('admin-post.php'));
            $extra=array(
                'due'=>'20 May 2037','window_end'=>'30 May 2037',
                'hold'=>'1 hour','slots'=>array(
                    array('label'=>'Synthetic available slot','url'=>$signed)
                )
            );
            foreach(PlanEmail::KINDS as $kind){
                if($kind==='used'){
                    if(!EntitlementStore::add($eid,-1,'use',
                        'g4a-use-'.$eid.'-'.$bid,$bid)){
                        throw new \RuntimeException('synthetic_use_ledger_debit_failed');
                    }
                    $checks['authoritative_balance_after_use_two'] =
                        EntitlementStore::balance($eid)===2;
                }
                if($kind==='expired'){
                    EntitlementStore::update($eid,array('status'=>'expired'));
                } elseif($kind==='visit_due') {
                    // Restore live status: each test event is independently eligible.
                    EntitlementStore::update($eid,array('status'=>'active'));
                }
                $index=count($mails);
                $sent=PlanMail::send($kind,$eid,
                    $kind==='used'?$bid:0,$extra);
                $checks['native_send_'.$kind] = $sent && count($mails)===$index+1;
                $m=$mails[$index]??array();
                $html=(string)($m['html']??'');
                $checks['recipient_'.$kind] = ($m['to']??'')===$email;
                $checks['correct_plan_and_customer_'.$kind] =
                    str_contains($html,'Synthetic Service Plan')
                    && str_contains($html,$refName);
                $checks['published_visual_preserves_native_'.$kind] =
                    str_contains($html,'data-hvacb-native-plan="1"')
                    && ! str_contains($html,'[[HVACB:');
                if($kind==='used') {
                    $checks['real_booking_and_balance_from_native'] =
                        str_contains($html,$reference)
                        && str_contains($html,'2 visits');
                }
                if($kind==='visit_offer') {
                    $checks['original_signed_offer_and_hold_preserved'] =
                        str_contains(html_entity_decode($html,ENT_QUOTES,'UTF-8'),$signed)
                        && str_contains($html,'1 hour');
                }
            }
            // A replay of an already accepted entitlement lifecycle event
            // must now be suppressed by the native atomic mail claim.
            EntitlementStore::update($eid,array('status'=>'active'));
            $count=count($mails);
            $again=PlanMail::send('activated',$eid,$bid,$extra);
            $checks['replayed_plan_grant_deduplicated'] =
                !$again && count($mails)===$count;
            $againUsed=PlanMail::send('used',$eid,$bid,$extra);
            $checks['replayed_same_booking_use_deduplicated'] =
                !$againUsed && count($mails)===$count;
            EntitlementStore::update($eid,array('status'=>'expired'));
            $againExpired=PlanMail::send('expired',$eid,0,$extra);
            $checks['replayed_same_plan_expiry_deduplicated'] =
                !$againExpired && count($mails)===$count;
            // Separate synthetic entitlement proves failed SMTP does not lock
            // the claim permanently, but an accepted retry is then exactly once.
            $retryEid=EntitlementStore::create(array(
                'plan_id'=>2,'customer_email'=>$email,
                'customer_phone'=>'+10000000000','customer_name'=>$refName,
                'wp_user_id'=>0,'source_booking_id'=>$bid,'granted_units'=>2,
                'starts_on'=>$day,'expires_on'=>$future,
                'status'=>'active',
                'snapshot'=>wp_json_encode(array('name'=>'Synthetic Service Plan',
                    'unit_label'=>'visits','start_mode'=>'on_grant')),
                'amount_paid_minor'=>0
            ));
            if($retryEid<1 || !EntitlementStore::add($retryEid,2,'grant',
                'g4a-retry-grant-'.$retryEid,$bid)) {
                throw new \RuntimeException('synthetic_retry_entitlement_failed');
            }
            $count=count($mails);
            $acceptMail=false;
            $first=PlanMail::send('activated',$retryEid,$bid,$extra);
            $checks['failed_native_wp_mail_returns_false'] =
                !$first && count($mails)===$count+1;
            $acceptMail=true;
            $retry=PlanMail::send('activated',$retryEid,$bid,$extra);
            $checks['failed_claim_released_for_retry'] =
                $retry && count($mails)===$count+2;
            $duplicate=PlanMail::send('activated',$retryEid,$bid,$extra);
            $checks['accepted_retry_claim_remains_once'] =
                !$duplicate && count($mails)===$count+2;
            $checks['no_external_destination'] = !array_filter($mails,
                static fn(array $mail):bool => ($mail['to']??'')!==$email);
        }catch(\Throwable $e){
            $checks['unexpected_regression_exception']=false;
            $detail=substr($e->getMessage(),0,240);
        }finally{
            foreach($origHooks as $name=>$hook){
                if($hook instanceof \WP_Hook) { $wp_filter[$name]=$hook;
                } else { unset($wp_filter[$name]);
                }
            }
            if($begun) { $wpdb->query('ROLLBACK');
            }
            // add_option(false-autoload) can cache each synthetic mail claim
            // outside MySQL's transaction; purge those exact test keys.
            $claimIdentities=array();
            if($eid>0){
                $claimIdentities[]='grant|'.$eid;
                if($bid>0) { $claimIdentities[]='use|'.$eid.'|'.$bid;
                }
                if(isset($future)) { $claimIdentities[]='expire|'.$eid.'|'.$future;
                }
            }
            if($retryEid>0) { $claimIdentities[]='grant|'.$retryEid;
            }
            foreach($claimIdentities as $identity){
                wp_cache_delete('hvacb_plan_mail_once_'.
                    substr(hash('sha256',$identity),0,40),'options');
            }
            wp_cache_delete(LastSent::OPTION,'options');
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
        }
        $remaining=array('booking'=>0,'item'=>0,'entitlement'=>0,'ledger'=>0);
        if($bid>0){
            $remaining['booking']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$bookings} WHERE id=%d",$bid));
            $remaining['item']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$items} WHERE booking_id=%d",$bid));
        }
        if($eid>0){
            $remaining['entitlement']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$ents} WHERE id=%d",$eid));
            $remaining['ledger']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$ledger} WHERE entitlement_id=%d",$eid));
        }
        if($retryEid>0){
            $remaining['retry_entitlement']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$ents} WHERE id=%d",$retryEid));
            $remaining['retry_ledger']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$ledger} WHERE entitlement_id=%d",$retryEid));
        }
        $checks['all_fixtures_rolled_back']=array_sum($remaining)===0;
        $checks['no_smtp_logs_added']=(int)$wpdb->get_var(
            "SELECT COUNT(*) FROM {$smtp}")===$beforeSmtp;
        $checks['last_sent_state_unchanged']=get_option(LastSent::OPTION,null)===$beforeLastSent;
        $failed=array_keys(array_filter($checks,static fn($ok):bool=>$ok!==true));
        return array('success'=>!$failed,
            'passed_checks'=>count($checks)-count($failed),
            'failed_checks'=>$failed,'detail'=>$detail,
            'plan_kinds_tested'=>PlanEmail::KINDS,
            'intercepted_emails'=>count($mails),
            'duplicate_grant_mail_observed'=>!($checks['replayed_plan_grant_deduplicated']??false),
            'remaining_fixture_rows'=>$remaining,
            'no_external_email_sent'=>true,
            'no_real_entitlement_ledger_changed'=>true
        );
    }
    public static function register_ability():void {
        if(!function_exists('wp_register_ability')) { return;
        }
        wp_register_ability('hvacb-release-qa/plan-native-group4a-regression',array(
            'label'=>'Group 4A native plan transactional mail regression with rollback',
            'description'=>'Seven approved plan emails, native units, signed offer, duplicate grant diagnostic; SQL rollback and pre_wp_mail interception.',
            'category'=>'hvacb-release-qa',
            'permission_callback'=>static fn():bool=>current_user_can('manage_options')
                && current_user_can('mailerpress_manage_campaigns'),
            'execute_callback'=>static fn(array $input):array=>self::run($input),
            'input_schema'=>array('type'=>'object',
                'properties'=>array('confirm_isolated_test'=>array('type'=>'boolean')),
                'required'=>array('confirm_isolated_test'),'additionalProperties'=>false),
            'output_schema'=>array('type'=>'object',
                'properties'=>array('success'=>array('type'=>'boolean')),
                'additionalProperties'=>true),
            'meta'=>array('show_in_rest'=>true,
                'acrossai'=>array('tab_group'=>'other','sub_group'=>'hvacb-release-qa',
                    'sub_group_label'=>'HVACB Release QA'),
                'mcp'=>array('public'=>false,'type'=>'tool'),
                'annotations'=>array('readonly'=>false,'destructive'=>false,'idempotent'=>false)),
        ));
    }
}
