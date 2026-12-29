<?php
/**
 * Group 4B: isolated native welcome / profile award email and redemption
 * pipeline regression. Synthetic WP users/metadata are created in one
 * rollback-only database transaction; all mail is intercepted.
 */
namespace HVACB\QA;

use HVACB\Notifications\AccountMail;
use HVACB\Notifications\EmailNativeNonFinancialDesign;
use HVACB\Loyalty\Services;
use HVACB\Loyalty\PointsLedger;
use HVACB\Loyalty\RedemptionPipeline;
use HVACB\Support\LastSent;

defined( 'ABSPATH' ) || exit;

final class AccountRewardsGroup4BRegression {
    public static function register(): void {
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ), 10 );
    }

    private static function fake_user( string $suffix, array &$ids ): int {
        global $wpdb;
        $tag = 'hvacb-g4b-' . $suffix . '-' .
            substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 9 );
        $ok = $wpdb->insert( $wpdb->users, array(
            'user_login' => $tag,
            'user_pass' => '!G4B-NO-LOGIN-' . wp_generate_password( 24, true, true ),
            'user_nicename' => $tag,
            'user_email' => $tag . '@example.invalid',
            'user_url' => '',
            'user_registered' => gmdate( 'Y-m-d H:i:s' ),
            'user_activation_key' => '',
            'user_status' => 0,
            'display_name' => 'Synthetic Account Rewards',
        ) );
        if ( $ok !== 1 || (int) $wpdb->insert_id < 1 ) {
            throw new \RuntimeException( 'synthetic_user_insert_failed:' . $suffix );
        }
        $id = (int) $wpdb->insert_id;
        $ids[] = $id;
        // Seed a transaction-local myCred balance. This tests the native
        // reader and email, not a new real GrowthEngine award.
        update_user_meta( $id,
            defined('MYCRED_DEFAULT_TYPE_KEY') ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default',
            150 );
        if ( ! get_userdata($id) ) {
            throw new \RuntimeException('synthetic_user_wp_read_failed');
        }
        return $id;
    }

    private static function claim_key( int $id, string $kind ): string {
        return 'hvacb_account_mail_once_' . substr(
            hash('sha256',get_current_blog_id().'|'.$id.'|'.$kind),0,40);
    }

    public static function run( array $input ): array {
        if ( ($input['confirm_isolated_test']??false)!==true
            || ! current_user_can('manage_options')
            || ! current_user_can('mailerpress_manage_campaigns') ) {
            return array('success'=>false,'error'=>'explicit_admin_rollback_authorization_required');
        }
        foreach(array('welcome','profile_bonus') as $kind){
            if(empty(AccountMail::settings()[$kind])
                || !is_array(EmailNativeNonFinancialDesign::approved('account.'.$kind))) {
                return array('success'=>false,'error'=>'account_email_or_design_disabled:'.$kind);
            }
        }
        if(!function_exists('mycred_get_users_balance')) {
            return array('success'=>false,'error'=>'native_mycred_balance_reader_unavailable');
        }
        global $wpdb,$wp_filter;
        $tableUsers = $wpdb->users;
        $tableMeta = $wpdb->usermeta;
        $tableSMTP = $wpdb->prefix . 'bit_smtp_logs';
        $beforeSMTP = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableSMTP}");
        $beforeLastSent = get_option(LastSent::OPTION, null);
        $hooks = array('pre_wp_mail','phpmailer_init',
            'pre_option_hvacb_account_emails');
        $original = array();
        foreach($hooks as $hook) { $original[$hook] = $wp_filter[$hook] ?? null;
        }
        $users=array();$checks=array();$messages=array();$inTx=false;
        $accepted=true;$detail='';
        $intercept=static function($pre,array $attrs)use(&$messages,&$accepted):bool{
            $messages[]=array(
                'to'=>(string)($attrs['to']??''),
                'subject'=>(string)($attrs['subject']??''),
                'html'=>(string)($attrs['message']??''),
                'accepted'=>$accepted);
            return $accepted; // nonnull; never reaches PHPMailer.
        };
        try {
            if(false===$wpdb->query('START TRANSACTION')) {
                throw new \RuntimeException('transaction_unavailable');
            }
            $inTx=true;
            $wp_filter['pre_wp_mail'] = new \WP_Hook();
            add_filter('pre_wp_mail',$intercept,-999999,2);
            $wp_filter['phpmailer_init'] = new \WP_Hook();
            $uid=self::fake_user('first',$users);
            $checks['native_wp_user_fixture_usable'] =
                get_userdata($uid) instanceof \WP_User;
            $balance=Services::ledger()->balance($uid);
            $checks['native_mycred_reader_sees_synthetic_150'] = $balance===150;
            $checks['actual_account_hook_registered'] =
                false!==has_action('hvacb_account_points_posted',
                    array(AccountMail::class,'send'));

            do_action('hvacb_account_points_posted',$uid,100,'account_created',900001);
            $checks['native_welcome_hook_sends_once'] =
                count($messages)===1 && $messages[0]['accepted'];
            $checks['correct_synthetic_user_inbox'] =
                ($messages[0]['to']??'')===get_userdata($uid)->user_email;
            $checks['welcome_has_real_award_and_balance'] =
                str_contains((string)($messages[0]['html']??''),'100')
                && str_contains((string)($messages[0]['html']??''),'150');
            $checks['welcome_visual_preserves_native_record'] =
                str_contains((string)($messages[0]['html']??''),'data-hvacb-native-rewards="1"')
                && !str_contains((string)($messages[0]['html']??''),'[[HVACB:');
            $checks['welcome_meta_claim_after_acceptance'] =
                (bool)get_user_meta($uid,'hvacb_acct_mail_welcome',true);
            do_action('hvacb_account_points_posted',$uid,100,'account_created',900001);
            $checks['replayed_welcome_hook_suppressed'] = count($messages)===1;
            $checks['zero_bonus_not_emailed'] =
                !AccountMail::send($uid,0,'profile_completed') && count($messages)===1;
            $checks['wrong_event_not_emailed'] =
                !AccountMail::send($uid,40,'review_feedback') && count($messages)===1;

            $accepted=false;
            do_action('hvacb_account_points_posted',$uid,50,'profile_completed',900002);
            $checks['profile_mail_failure_intercepted'] =
                count($messages)===2 && !$messages[1]['accepted'];
            $checks['failed_profile_does_not_claim_user_meta'] =
                !get_user_meta($uid,'hvacb_acct_mail_profile_bonus',true);
            $checks['failed_profile_atomic_claim_released'] =
                !get_option(self::claim_key($uid,'profile_bonus'),false);
            $accepted=true;
            do_action('hvacb_account_points_posted',$uid,50,'profile_completed',900002);
            $checks['profile_retry_accepted_once'] =
                count($messages)===3 && $messages[2]['accepted']
                && (bool)get_user_meta($uid,'hvacb_acct_mail_profile_bonus',true);
            $checks['profile_visual_preserves_real_facts'] =
                str_contains((string)($messages[2]['html']??''),'50')
                && str_contains((string)($messages[2]['html']??''),'150')
                && str_contains((string)($messages[2]['html']??''),'data-hvacb-native-rewards="1"');
            do_action('hvacb_account_points_posted',$uid,50,'profile_completed',900002);
            $checks['profile_replay_suppressed'] = count($messages)===3;

            $uid2=self::fake_user('switch',$users);
            $wp_filter['pre_option_hvacb_account_emails']=new \WP_Hook();
            add_filter('pre_option_hvacb_account_emails',
                static fn():array=>array('welcome'=>0,'profile_bonus'=>1),-999999);
            do_action('hvacb_account_points_posted',$uid2,100,'account_created',900003);
            $checks['owner_off_switch_blocks_welcome'] =
                count($messages)===3
                && !get_user_meta($uid2,'hvacb_acct_mail_welcome',true)
                && !get_option(self::claim_key($uid2,'welcome'),false);
            $wp_filter['pre_option_hvacb_account_emails']=new \WP_Hook();
            do_action('hvacb_account_points_posted',$uid2,100,'account_created',900003);
            $checks['owner_switch_restored_allows_welcome'] =
                count($messages)===4 && $messages[3]['accepted'];

            $q=RedemptionPipeline::quote(80,150,25000,100,20,50);
            $checks['redemption_quote_authoritative_caps'] =
                $q['points']===80 && $q['discount_minor']===8000;
            $checks['redemption_low_balance_rejected'] =
                RedemptionPipeline::quote(80,25,25000,100,20,50)['points']===0;
            $checks['redemption_over_order_capped'] =
                RedemptionPipeline::quote(80,150,3000,100)['points']===30;

            // In-memory PointsLedger stub exercises the native redemption
            // pipeline's lock, debit and compensating credit. Neither a real
            // myCred point nor a FluentCart order is written.
            $ledger=new class implements PointsLedger {
                public int $points=100;
                public int $debits=0;
                public int $credits=0;
                public function balance($uid){return $this->points;}
                public function subtract($uid,$points,$ref,$id,$note){
                    if($points>$this->points) { return false;
                    }
                    $this->points-=$points;$this->debits++;return true;
                }
                public function has_entry($uid,$ref,$id){return false;}
                public function add($uid,$points,$ref,$id,$note){
                    $this->points+=$points;$this->credits++;return true;
                }
            };
            $lockCalls=0;
            $lock=static function($uid,callable $work) use (&$lockCalls){
                $lockCalls++;return $work();
            };
            $pipeline=new RedemptionPipeline($ledger,$lock);
            $res=$pipeline->redeem($uid,900011,40,6000,100,
                static fn(int $minor):int=>$minor);
            $checks['native_redemption_debits_before_create'] =
                $res===4000 && $ledger->points===60
                && $ledger->debits===1 && $ledger->credits===0
                && $lockCalls===1;
            try {
                $pipeline->redeem($uid,900012,30,6000,100,
                    static function(int $minor){throw new \RuntimeException('simulated_order_failure');});
                $thrown=false;
            } catch(\RuntimeException $e) {
                $thrown=$e->getMessage()==='simulated_order_failure';
            }
            $checks['native_redemption_restores_points_on_order_error'] =
                $thrown && $ledger->points===60
                && $ledger->debits===2 && $ledger->credits===1
                && $lockCalls===2;
            $checks['all_test_emails_intercepted_to_invalid_domain'] =
                !array_filter($messages,static function($m):bool{
                    return !str_ends_with((string)($m['to']??''),'@example.invalid');
                });
        }catch(\Throwable $e){
            $checks['unexpected_regression_exception']=false;
            $detail=substr($e->getMessage(),0,300);
        }finally {
            foreach($original as $key=>$hook){
                if($hook instanceof \WP_Hook) { $wp_filter[$key]=$hook;
                } else { unset($wp_filter[$key]);
                }
            }
            if($inTx) { $wpdb->query('ROLLBACK');
            }
            foreach($users as $id) {
                foreach(array('welcome','profile_bonus') as $kind){
                    wp_cache_delete(self::claim_key($id,$kind),'options');
                }
                clean_user_cache($id);
                wp_cache_delete($id,'user_meta');
            }
            wp_cache_delete(LastSent::OPTION,'options');
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
        }
        $left=array('users'=>0,'meta'=>0,'claims'=>0);
        foreach($users as $id){
            $left['users']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$tableUsers} WHERE ID=%d",$id));
            $left['meta']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$tableMeta} WHERE user_id=%d",$id));
            foreach(array('welcome','profile_bonus')as $kind){
                $left['claims']+=(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name=%s",
                    self::claim_key($id,$kind)));
            }
        }
        $checks['all_synthetic_user_meta_claims_rolled_back'] =
            array_sum($left)===0;
        $checks['smtp_log_count_unchanged'] =
            (int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableSMTP}")===$beforeSMTP;
        $checks['last_sent_option_unchanged'] =
            get_option(LastSent::OPTION,null)===$beforeLastSent;
        $failed=array_keys(array_filter($checks,static fn($ok):bool=>$ok!==true));
        return array('success'=>!$failed,
            'passed_checks'=>count($checks)-count($failed),
            'failed_checks'=>$failed,'detail'=>$detail,
            'synthetic_users'=>count($users),
            'intercepted_attempts'=>count($messages),
            'remaining_fixture_rows'=>$left,
            'no_external_mail_sent'=>true,
            'no_real_reward_or_order_written'=>true);
    }

    public static function register_ability():void {
        if(!function_exists('wp_register_ability')) { return;
        }
        wp_register_ability('hvacb-release-qa/account-rewards-group4b-regression',array(
            'label'=>'Group4B native account awards, duplicate mail, retry and redemption rollback test',
            'description'=>'Transaction-only synthetic WordPress users/metadata, native award mail hook and approved immutable designs, failed SMTP recovery and pure redemption pipeline.',
            'category'=>'hvacb-release-qa',
            'permission_callback'=>static fn():bool=>current_user_can('manage_options')
                &&current_user_can('mailerpress_manage_campaigns'),
            'execute_callback'=>static fn(array $args):array=>self::run($args),
            'input_schema'=>array('type'=>'object','properties'=>array(
                'confirm_isolated_test'=>array('type'=>'boolean')),
                'required'=>array('confirm_isolated_test'),'additionalProperties'=>false),
            'output_schema'=>array('type'=>'object',
                'properties'=>array('success'=>array('type'=>'boolean')),
                'additionalProperties'=>true),
            'meta'=>array('show_in_rest'=>true,'acrossai'=>array(
                'tab_group'=>'other','sub_group'=>'hvacb-release-qa',
                'sub_group_label'=>'HVACB Release QA'),
                'mcp'=>array('public'=>false,'type'=>'tool'),
                'annotations'=>array('readonly'=>false,'destructive'=>false,
                    'idempotent'=>false)),
        ));
    }
}
