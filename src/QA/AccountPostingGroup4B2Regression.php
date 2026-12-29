<?php
/**
 * Group 4B2: true CRM-contact -> GrowthEngine -> native myCred -> AccountMail.
 *
 * Inserts synthetic contacts and WP users under one InnoDB transaction. Calls
 * the installed GrowthEngine service and actual MyCredLedger, not a stub.
 * No real customer, CRM contact, order, invoice, points or mail are changed.
 * Every wp_mail attempt is intercepted before provider transport.
 */
namespace HVACB\QA;

use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\GrowthEventRepository;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\Services;
use HVACB\Notifications\AccountMail;
use HVACB\Support\LastSent;

defined( 'ABSPATH' ) || exit;

final class AccountPostingGroup4B2Regression {
    public static function register(): void {
        add_action('wp_abilities_api_init',array(__CLASS__,'register_ability'),10);
    }

    private static function fake_contact(string $email,array &$contacts):int {
        global $wpdb;
        $uuid = hex2bin(str_replace('-','',wp_generate_uuid4()));
        if(!is_string($uuid) || strlen($uuid)!==16) {
            throw new \RuntimeException('invalid_contact_uuid');
        }
        $ok=$wpdb->insert($wpdb->prefix.'bit_crm_contacts',array(
            'first_name'=>'Synthetic','last_name'=>'G4B2 Contact',
            'email'=>$email,'status'=>1,'is_trash'=>0,
            'reference_uuid'=>$uuid, 'created_from'=>'hvacb-regression',
            'created_at'=>gmdate('Y-m-d H:i:s'),
            'updated_at'=>gmdate('Y-m-d H:i:s')
        ));
        if($ok!==1 || (int)$wpdb->insert_id<1) {
            throw new \RuntimeException('synthetic_crm_contact_insert_failed');
        }
        $id=(int)$wpdb->insert_id;
        $contacts[]=$id;
        return $id;
    }

    private static function fake_user(string $email,array &$users,bool $profile_complete=true):int {
        global $wpdb;
        $login='g4b2-'.substr(str_replace('-','',wp_generate_uuid4()),0,14);
        $ok=$wpdb->insert($wpdb->users,array(
            'user_login'=>$login,
            'user_pass'=>'!SYNTHETIC-NO-LOGIN-'.wp_generate_password(22,true,true),
            'user_nicename'=>$login,
            'user_email'=>$email,
            'user_registered'=>gmdate('Y-m-d H:i:s'),
            'display_name'=>'Synthetic Rewards Member',
            'user_activation_key'=>'',
            'user_status'=>0,
        ));
        if($ok!==1 || (int)$wpdb->insert_id<1) {
            throw new \RuntimeException('synthetic_wp_user_insert_failed');
        }
        $id=(int)$wpdb->insert_id;
        $users[]=$id;
        if($profile_complete){
            update_user_meta($id,'first_name','Synthetic');
            update_user_meta($id,'last_name','Member');
        }
        clean_user_cache($id);
        if(!get_userdata($id)) {
            throw new \RuntimeException('synthetic_wp_user_unreadable');
        }
        return $id;
    }

    private static function claim_for(int $uid,string $kind):string {
        return 'hvacb_account_mail_once_'.substr(
            hash('sha256',get_current_blog_id().'|'.$uid.'|'.$kind),0,40);
    }

    public static function run(array $in):array {
        if(($in['confirm_isolated_test']??false)!==true
            ||!current_user_can('manage_options')
            ||!current_user_can('mailerpress_manage_campaigns')) {
            return array('success'=>false,'error'=>'explicit_admin_test_permission_required');
        }
        if(!RewardsService::enabled() || !\HVACB\Loyalty\MyCredLedger::available()
            || !\HVACB\Loyalty\MyCredLedger::history_available()) {
            return array('success'=>false,'error'=>'native_rewards_mycred_unavailable');
        }
        if(empty(AccountMail::settings()['welcome'])
            ||empty(AccountMail::settings()['profile_bonus'])) {
            return array('success'=>false,'error'=>'native_account_email_switch_off');
        }
        global $wpdb,$wp_filter;
        $tableContacts=$wpdb->prefix.'bit_crm_contacts';
        $tableEvents=$wpdb->prefix.'hvacb_growth_events';
        $tableCred=$wpdb->prefix.'myCRED_log';
        $tableSMTP=$wpdb->prefix.'bit_smtp_logs';
        $settings=get_option(RewardsService::OPTION,array());
        $settings=is_array($settings)?$settings:array();
        $beforeCounts=array(
            'contacts'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableContacts}"),
            'users'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"),
            'events'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableEvents}"),
            'mycred'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableCred}"),
            'smtp'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableSMTP}"),
        );
        $beforeLastSent=get_option(LastSent::OPTION,null);
        $original=array();
        foreach(array('pre_wp_mail','phpmailer_init',
            'pre_option_hvacb_rewards_settings') as $hook) {
            $original[$hook]=$wp_filter[$hook]??null;
        }
        $contacts=array();$users=array();$eventKeys=array();
        $messages=array();$checks=array();$detail='';$started=false;$transportAccepted=true;
        $intercept=static function($pre,array $atts)use(&$messages,&$transportAccepted):bool{
            $messages[]=array(
                'to'=>(string)($atts['to']??''),
                'subject'=>(string)($atts['subject']??''),
                'html'=>(string)($atts['message']??''),
                'accepted'=>$transportAccepted
            );
            return $transportAccepted; // Always prevent actual SMTP.
        };
        try{
            if(false===$wpdb->query('START TRANSACTION')) {
                throw new \RuntimeException('transaction_unavailable');
            }
            $started=true;
            $wp_filter['pre_wp_mail']=new \WP_Hook();
            add_filter('pre_wp_mail',$intercept,-999999,2);
            $wp_filter['phpmailer_init']=new \WP_Hook();
            $wp_filter['pre_option_hvacb_rewards_settings']=new \WP_Hook();
            $testSettings=$settings;
            $testSettings['enabled']=true;
            // Process-local only. DO NOT enable account reward earnings for
            // existing site users or save owner settings.
            $testSettings['earning_events']=array(
                array('key'=>'account_created','points'=>100,'label'=>'Synthetic welcome'),
                array('key'=>'profile_completed','points'=>50,'label'=>'Synthetic profile')
            );
            add_filter('pre_option_hvacb_rewards_settings',
                static fn()=>$testSettings,-999999,1);
            $checks['sandbox_award_values_active_only_in_request'] =
                RewardsService::earning_event_points('account_created')===100
                && RewardsService::earning_event_points('profile_completed')===50;
            $engine=Services::engine();
            $directory=new CustomerDirectory();
            $repo=new GrowthEventRepository();
            $ledger=Services::ledger();
            $email='g4b2-'.substr(str_replace('-','',wp_generate_uuid4()),0,13).'@example.invalid';
            $cid=self::fake_contact($email,$contacts);
            $uid=self::fake_user($email,$users);
            $checks['crm_contact_user_email_mapping_live'] =
                $directory->contact_id_for_user($uid)===$cid
                && $directory->user_id_for_email($email)===$uid
                && $directory->contact_email($cid)===$email;
            $checks['native_ledger_initially_zero'] = $ledger->balance($uid)===0;
            $engine->on_portal_access_granted((object)array('id'=>$cid,'email'=>$email),$email);
            $welcome=$repo->find_by_key('account_created_'.$uid);
            $profile=$repo->find_by_key('profile_completed_'.$uid);
            $eventKeys[]='account_created_'.$uid;
            $eventKeys[]='profile_completed_'.$uid;
            $checks['native_welcome_growth_event_processed'] =
                is_array($welcome)&&$welcome['event_type']==='account_created'
                &&$welcome['status']==='processed'
                &&(int)$welcome['wp_user_id']===$uid
                &&(int)$welcome['customer_id']===$cid
                &&(int)$welcome['points']===100;
            $checks['native_profile_growth_event_processed'] =
                is_array($profile)&&$profile['event_type']==='profile_completed'
                &&$profile['status']==='processed'
                &&(int)$profile['wp_user_id']===$uid
                &&(int)$profile['customer_id']===$cid
                &&(int)$profile['points']===50;
            $checks['real_mycred_welcome_credit_exists_once'] =
                is_array($welcome) && $ledger->has_entry($uid,'hvacb_account_created',(int)$welcome['id'])
                &&(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tableCred}
                       WHERE user_id=%d AND ref=%s AND ref_id=%d",
                    $uid,'hvacb_account_created',(int)$welcome['id']))===1;
            $checks['real_mycred_profile_credit_exists_once'] =
                is_array($profile) && $ledger->has_entry($uid,'hvacb_profile_completed',(int)$profile['id'])
                &&(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tableCred}
                       WHERE user_id=%d AND ref=%s AND ref_id=%d",
                    $uid,'hvacb_profile_completed',(int)$profile['id']))===1;
            $checks['actual_mycred_ledger_balance_150'] =
                $ledger->balance($uid)===150;
            $checks['native_account_emails_once_each'] =
                count($messages)===2
                &&$messages[0]['to']===$email
                &&$messages[1]['to']===$email
                &&str_contains($messages[0]['html'],'100')
                &&str_contains($messages[1]['html'],'50')
                &&str_contains($messages[1]['html'],'150');
            $checks['current_approved_account_designs_preserve_source'] =
                count($messages)===2
                &&str_contains($messages[0]['html'],'data-hvacb-native-rewards="1"')
                &&str_contains($messages[1]['html'],'data-hvacb-native-rewards="1"')
                &&!str_contains($messages[0]['html'],'[[HVACB:')
                &&!str_contains($messages[1]['html'],'[[HVACB:');
            $checks['accepted_account_email_meta_claims'] =
                (bool)get_user_meta($uid,'hvacb_acct_mail_welcome',true)
                &&(bool)get_user_meta($uid,'hvacb_acct_mail_profile_bonus',true);
            $engine->on_portal_access_granted($cid,$email);
            $engine->on_profile_updated($uid);
            $checks['repeated_portal_profile_hooks_do_not_credit_twice'] =
                $ledger->balance($uid)===150
                &&count($messages)===2
                &&(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tableEvents} WHERE event_key IN (%s,%s)",
                    'account_created_'.$uid,'profile_completed_'.$uid))===2;
            $checks['native_welcome_profile_persisted_meta_once'] =
                (int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->usermeta}
                       WHERE user_id=%d AND meta_key IN ('hvacb_acct_mail_welcome','hvacb_acct_mail_profile_bonus')",
                    $uid))===2;

            // A contact can receive a pending award before a portal account
            // exists. When an account later appears, its real myCred entry
            // and native welcome email should appear exactly once.
            $laterEmail='g4b2-later-'.substr(str_replace('-','',wp_generate_uuid4()),0,10).'@example.invalid';
            $laterContact=self::fake_contact($laterEmail,$contacts);
            $lateKey='g4b2_pending_'.$laterContact;
            $eventKeys[]=$lateKey;
            $beforePending=$engine->award($laterContact,$lateKey,'account_created',
                $laterContact,100,'account_created',array('source'=>'synthetic_pending'));
            $pending=$repo->find_by_key($lateKey);
            $checks['account_without_portal_waits_uncredited'] =
                !$beforePending &&is_array($pending)
                &&$pending['status']==='pending_user'
                &&(int)$pending['wp_user_id']===0;
            $laterUid=self::fake_user($laterEmail,$users);
            $processed=$engine->process_pending_for_contact($laterContact);
            $done=$repo->find_by_key($lateKey);
            $checks['pending_award_posts_to_real_mycred_once'] =
                $processed===1 &&is_array($done)
                &&$done['status']==='processed'
                &&(int)$done['wp_user_id']===$laterUid
                &&$ledger->has_entry($laterUid,'hvacb_account_created',(int)$done['id'])
                &&$ledger->balance($laterUid)===100;
            $checks['pending_welcome_email_emitted_once'] =
                count($messages)===3
                &&$messages[2]['to']===$laterEmail
                &&(bool)get_user_meta($laterUid,'hvacb_acct_mail_welcome',true);
            $checks['pending_replay_cannot_credit_or_mail_again'] =
                $engine->process_pending_for_contact($laterContact)===0
                &&$ledger->balance($laterUid)===100
                &&count($messages)===3;

            // A true processed GrowthEngine award emits its welcome only once.
            // If provider acceptance fails, that event cannot re-emit; verify
            // the new bounded WP-Cron retry rechecks the myCred credit.
            $failedEmail='g4b2-retry-'.substr(str_replace('-','',wp_generate_uuid4()),0,10)
                .'@example.invalid';
            $failedContact=self::fake_contact($failedEmail,$contacts);
            $failedUid=self::fake_user($failedEmail,$users,false);
            $transportAccepted=false;
            $beforeFailed=count($messages);
            $engine->on_portal_access_granted($failedContact,$failedEmail);
            $failedEventKey='account_created_'.$failedUid;
            $eventKeys[]=$failedEventKey;
            $failedEvent=$repo->find_by_key($failedEventKey);
            $retryArgs=is_array($failedEvent)
                ?array($failedUid,100,'account_created',(int)$failedEvent['id'],1)
                :array();
            $checks['actual_award_processed_despite_first_transport_failure'] =
                is_array($failedEvent)
                &&$failedEvent['status']==='processed'
                &&$ledger->balance($failedUid)===100
                &&$ledger->has_entry($failedUid,'hvacb_account_created',
                    (int)$failedEvent['id'])
                &&count($messages)===$beforeFailed+1
                &&!$messages[$beforeFailed]['accepted'];
            $checks['failed_account_email_claim_released'] =
                !get_user_meta($failedUid,'hvacb_acct_mail_welcome',true)
                &&!get_option(self::claim_for($failedUid,'welcome'),false);
            $checks['verified_failed_email_has_bounded_scheduled_retry'] =
                !empty($retryArgs)
                &&(bool)wp_next_scheduled('hvacb_account_reward_email_retry_v1',$retryArgs);
            $transportAccepted=true;
            if($retryArgs){
                \HVACB\Notifications\AccountMail::retry(
                    $retryArgs[0],$retryArgs[1],$retryArgs[2],$retryArgs[3],$retryArgs[4]);
            }
            $checks['verified_account_email_retry_accepted_once'] =
                count($messages)===$beforeFailed+2
                &&$messages[$beforeFailed+1]['accepted']
                &&(bool)get_user_meta($failedUid,'hvacb_acct_mail_welcome',true);
            if($retryArgs){
                \HVACB\Notifications\AccountMail::retry(
                    $retryArgs[0],$retryArgs[1],$retryArgs[2],$retryArgs[3],$retryArgs[4]);
                wp_clear_scheduled_hook('hvacb_account_reward_email_retry_v1',$retryArgs);
            }
            $checks['retry_does_not_double_award_or_resend'] =
                $ledger->balance($failedUid)===100
                &&count($messages)===$beforeFailed+2
                &&(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tableCred}
                     WHERE user_id=%d AND ref='hvacb_account_created'",
                     $failedUid))===1;
            $checks['no_outbound_test_mail'] = !array_filter($messages,
                static fn($m):bool=>!str_ends_with((string)$m['to'],'@example.invalid'));
        }catch(\Throwable $e){
            $checks['unexpected_real_award_test_exception']=false;
            $detail=substr($e->getMessage(),0,260);
        }finally{
            foreach($original as $name=>$hook){
                if($hook instanceof \WP_Hook) { $wp_filter[$name]=$hook;
                } else { unset($wp_filter[$name]);
                }
            }
            if($started) { $wpdb->query('ROLLBACK');
            }
            foreach($users as $uid){
                clean_user_cache($uid);
                wp_cache_delete($uid,'user_meta');
                foreach(array('welcome','profile_bonus') as $kind) {
                    wp_cache_delete(self::claim_for($uid,$kind),'options');
                }
            }
            wp_cache_delete(LastSent::OPTION,'options');
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
            wp_cache_delete('cron','options');
        }
        $left=array('contacts'=>0,'users'=>0,'meta'=>0,'growth'=>0,'mycred'=>0,'claims'=>0);
        foreach($contacts as $cid){
            $left['contacts']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$tableContacts} WHERE id=%d",$cid));
        }
        foreach($users as $uid){
            $left['users']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->users} WHERE ID=%d",$uid));
            $left['meta']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id=%d",$uid));
            $left['mycred']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$tableCred} WHERE user_id=%d",$uid));
            foreach(array('welcome','profile_bonus') as $kind) {
                $left['claims']+=(int)$wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name=%s",
                    self::claim_for($uid,$kind)));
            }
        }
        foreach($eventKeys as $key) {
            $left['growth']+=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$tableEvents} WHERE event_key=%s",$key));
        }
        $checks['all_live_award_test_records_rolled_back'] = array_sum($left)===0;
        $afterCounts=array(
            'contacts'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableContacts}"),
            'users'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"),
            'events'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableEvents}"),
            'mycred'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableCred}"),
            'smtp'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$tableSMTP}"),
        );
        $checks['core_table_baseline_counts_unchanged'] =
            $afterCounts===$beforeCounts;
        $checks['last_sent_option_unchanged'] =
            get_option(LastSent::OPTION,null)===$beforeLastSent;
        $failed=array_keys(array_filter($checks,static fn($v):bool=>$v!==true));
        return array('success'=>!$failed,
            'passed_checks'=>count($checks)-count($failed),
            'failed_checks'=>$failed,
            'detail'=>$detail,
            'tested_award_points'=>array('welcome'=>100,'profile'=>50),
            'persistent_earning_settings_unchanged'=>get_option(RewardsService::OPTION,array())===$settings,
            'intercepted_email_attempts'=>count($messages),
            'synthetic_contacts'=>count($contacts),
            'synthetic_users'=>count($users),
            'remaining_fixture_rows'=>$left,
            'baseline'=>$beforeCounts,
            'post'=>$afterCounts,
            'no_external_mail_sent'=>true,
        );
    }
    public static function register_ability():void {
        if(!function_exists('wp_register_ability')) { return;
        }
        wp_register_ability('hvacb-release-qa/account-posting-group4b2-regression',array(
            'label'=>'Group4B2 real GrowthEngine CRM-to-myCred awards and account email rollback test',
            'description'=>'Live native myCred credits and CRM contact mapping on synthetic INNODB-transaction fixture; 100/50 process-local awards, pending account replay, intercepted SMTP; rollback all.',
            'category'=>'hvacb-release-qa',
            'permission_callback'=>static fn():bool => current_user_can('manage_options')
                &&current_user_can('mailerpress_manage_campaigns'),
            'execute_callback'=>static fn(array $args):array=>self::run($args),
            'input_schema'=>array('type'=>'object','properties'=>array(
                'confirm_isolated_test'=>array('type'=>'boolean')),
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
