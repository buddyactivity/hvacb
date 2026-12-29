<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;
use HVACB\Growth\ReferralAttribution;
use HVACB\Growth\RedemptionStore;
use HVACB\Growth\RewardIssuer;
use HVACB\Growth\RewardsService;
use HVACB\Storefront\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One integration contract for Loyalty, referrals, Win-Back, notifications
 * and MailerPress. No competing reward ledger, no second email sender.
 *
 * Source writes -> customer snapshot refresh -> private notification journal
 * (existing) -> optional, explicitly owner-approved MailerPress automation.
 * All marketing activation remains controlled by MarketingPrograms::link()
 * and MailerPress's verified ENABLED workflow state.
 */
final class EngagementCoordinator {
    const VERSION = 1;
    const REFERRAL_HOOK = 'mailerpress_custom_hvacb_referral_qualified';
    const WINBACK_HOOK = 'mailerpress_custom_hvacb_winback_ready';

    public static function register(): void {
        // These are confirmed authoritative domain events, not estimated leads.
        add_action( 'hvacb_referral_qualified', array( __CLASS__, 'on_referral_qualified' ), 65, 3 );
        foreach ( array( 'hvacb_reward_issued', 'hvacb_reward_used', 'hvacb_reward_rejected' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'on_reward' ), 65, 1 );
        }
        add_action( 'hvacb_reward_points_returned', array( __CLASS__, 'on_points' ), 65, 1 );
        // Refund decisions may revoke referral qualifications and release used
        // reward vouchers; refresh both the booking customer and referrer.
        add_action( 'hvacb_order_refunded', array( __CLASS__, 'on_order_refunded' ), 135, 1 );
        foreach ( array( 'hvacb_points_posted', 'hvacb_account_points_posted', 'hvacb_loyalty_points_reversed' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'on_points' ), 65, 1 );
        }
    }

    public static function on_points( $user_id ): void {
        $user = get_userdata( (int) $user_id );
        if ( $user && is_email( (string) $user->user_email ) ) {
            MarketingSync::schedule( (string) $user->user_email );
        }
    }

    public static function on_reward( $reward_id ): void {
        $row = ( new RedemptionStore() )->find( (int) $reward_id );
        if ( ! $row || (int) $row['business_id'] !== (int) BusinessContext::business_id() ) { return;
        }
        self::on_points( (int) $row['wp_user_id'] );
        // Reward lifecycle and operational notices stay with HVACB's existing
        // private Inbox / transactional routes. Do not send another email here.
    }

    public static function on_order_refunded( $booking_id ): void {
        $booking_id = (int) $booking_id;
        if ( $booking_id < 1 ) { return;
        }
        $booking = ( new \HVACB\Booking\BookingRepository() )->find( $booking_id );
        if ( $booking && (int) ( $booking['business_id'] ?? 0 ) === (int) BusinessContext::business_id() ) {
            MarketingSync::schedule( (string) ( $booking['customer_email'] ?? '' ) );
        }
        global $wpdb;
        $referrer_uid = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT referrer_user_id FROM {$wpdb->prefix}hvacb_referral_attributions
             WHERE business_id=%d AND booking_id=%d ORDER BY id DESC LIMIT 1",
            (int) BusinessContext::business_id(), $booking_id
        ) );
        if ( $referrer_uid ) { self::on_points( $referrer_uid );
        }
    }

    /** An immutable referral transition emits the event once, after reward writes. */
    public static function on_referral_qualified( $user_id, $booking_id, $referral_id ): void {
        $user_id = (int) $user_id;
        $referral_id = (int) $referral_id;
        $user = $user_id > 0 ? get_userdata( $user_id ) : null;
        if ( ! $user || ! is_email( (string) $user->user_email ) || $referral_id < 1 ) { return;
        }
        global $wpdb;
        $valid = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_referral_attributions
             WHERE id=%d AND business_id=%d AND referrer_user_id=%d AND booking_id=%d AND status='qualified'",
            $referral_id, (int) BusinessContext::business_id(), $user_id, (int) $booking_id
        ) );
        if ( ! $valid ) { return;
        }
        $email = strtolower( (string) $user->user_email );
        MarketingSync::schedule( $email ); // Scheduled even when no campaign exists.
        $ready = self::signal_readiness( 'referrals', self::REFERRAL_HOOK );
        if ( ! $ready['ready'] ) { return;
        }

        // Refresh before firing so MailerPress sees qualified_referrals and
        // person-specific share URL, not stale audience data from a prior visit.
        MarketingSync::refresh( $email );
        $contact = MarketingSync::state_for( $email );
        if ( empty( $contact['subscribed'] ) || empty( $contact['verified'] ) ) { return;
        }
        if ( self::marketing_recovery_pause( $email ) ) { return;
        }
        // No automatic campaigns or template creation. A listener exists only
        // for an authorized, separately enabled MailerPress workflow.
        if ( ! self::listener_attached( self::REFERRAL_HOOK ) ) { return;
        }
        do_action( self::REFERRAL_HOOK, $email );
    }

    private static function listener_attached( string $hook ): bool {
        return class_exists( '\MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger' )
            && false !== has_action( $hook, array(
                \MailerPress\Actions\Workflows\MailerPress\Triggers\CustomTrigger::class, 'handleCustomHook',
            ) );
    }

    /** Customer-facing marketing stops while a service complaint remains open. */
    public static function marketing_recovery_pause( string $email ): bool {
        $settings = \HVACB\Notifications\NotificationSettings::get();
        if ( empty( $settings['pause_engagement_for_open_cases'] ) ) { return false;
        }
        global $wpdb;
        $n = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_feedback f
             JOIN {$wpdb->prefix}hvacb_bookings b ON b.crm_contact_id=f.contact_id AND f.contact_id>0
             WHERE b.business_id=%d AND b.customer_email=%s
             AND f.status IN ('new','open','in_progress')",
            (int) BusinessContext::business_id(), $email
        ) );
        return $n > 0;
    }

    /**
     * Only an event -> live subscribed check -> single send sequence can
     * receive a reward signal. Delays or branching can allow a contact to
     * unsubscribe before delivery, so they need separate reviewed logic.
     * Pure and testable without activating a workflow.
     */
    public static function safe_mailerpress_path( array $steps, string $hook, string $campaign_step ): bool {
        if ( count( $steps ) !== 3 || '' === $hook || '' === $campaign_step ) { return false;
        }
        $by_type = array();
        foreach ( $steps as $row ) {
            if ( ! is_array( $row ) || empty( $row['step_id'] ) ) { return false;
            }
            $type = (string) ( $row['type'] ?? '' );
            if ( isset( $by_type[ $type ] ) ) { return false;
            }
            $by_type[ $type ] = $row;
        }
        if ( ! isset( $by_type['TRIGGER'], $by_type['CONDITION'], $by_type['ACTION'] ) ) { return false;
        }
        $trigger = $by_type['TRIGGER'];
        $condition = $by_type['CONDITION'];
        $action = $by_type['ACTION'];
        if ( (string) ( $trigger['key'] ?? '' ) !== 'custom_trigger' ||
            (string) ( $condition['key'] ?? '' ) !== 'condition' ||
            (string) ( $action['key'] ?? '' ) !== 'send_email' ) { return false;
        }
        if ( (string) ( $trigger['next_step_id'] ?? '' ) !== (string) $condition['step_id'] ||
            (string) ( $condition['next_step_id'] ?? '' ) !== (string) $action['step_id'] ||
            (string) $action['step_id'] !== $campaign_step ||
            ! empty( $action['next_step_id'] ) ||
            ! empty( $trigger['alternative_step_id'] ) ||
            ! empty( $condition['alternative_step_id'] ) ) { return false;
        }
        $t = json_decode( (string) ( $trigger['settings'] ?? '' ), true );
        $c = json_decode( (string) ( $condition['settings'] ?? '' ), true );
        if ( ! is_array( $t ) || ! is_array( $c ) ||
            (string) ( $t['hook_name'] ?? '' ) !== $hook ||
            (string) ( $t['parameter_1_type'] ?? '' ) !== 'email' ||
            (string) ( $c['condition']['logic'] ?? '' ) !== 'AND' ) { return false;
        }
        foreach ( (array) ( $c['condition']['rules'] ?? array() ) as $rule ) {
            if ( is_array( $rule ) &&
                (string) ( $rule['field'] ?? '' ) === 'mp_subscription_status' &&
                (string) ( $rule['operator'] ?? '' ) === '==' &&
                (string) ( $rule['value'] ?? '' ) === 'subscribed' ) { return true;
            }
        }
        return false;
    }

    /**
     * No customer PII, no side effects. DB status is authoritative;
     * merely saving a marketing request never makes a workflow ready to send.
     */
    public static function signal_readiness( string $program, string $hook ): array {
        $failure = static function ( string $reason, int $workflow = 0 ): array {
            return array( 'ready' => false, 'reason' => $reason, 'workflow_id' => $workflow );
        };
        $required = array( 'winback' => self::WINBACK_HOOK, 'referrals' => self::REFERRAL_HOOK );
        if ( ! isset( $required[ $program ] ) || $required[ $program ] !== $hook ) { return $failure( 'unsupported_event' );
        }
        if ( ! MarketingSync::active() ) { return $failure( 'mailerpress_contact_sync_disabled' );
        }
        if ( ! MarketingPrograms::requested( $program ) ) { return $failure( 'marketing_program_not_requested' );
        }
        if ( ! RewardsService::enabled() ) { return $failure( 'loyalty_disabled' );
        }
        $growth = ReferralAttribution::settings();
        $flag = 'winback' === $program ? 'winback_enabled' : 'referral_enabled';
        if ( empty( $growth[ $flag ] ) ) { return $failure( 'reward_program_disabled' );
        }
        $state = MarketingPrograms::status( $program );
        $wid = (int) ( $state['workflow_id'] ?? 0 );
        if ( $wid < 1 || 'active' !== (string) $state['state'] ) { return $failure( 'linked_workflow_not_active', $wid );
        }
        global $wpdb;
        $cid = (int) ( $state['campaign_id'] ?? 0 );
        $wired = $cid > 0 ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_campaigns c
             JOIN {$wpdb->prefix}mailerpress_automations_steps s
             ON s.automation_id=c.automation_id AND s.step_id=c.step_id
             WHERE c.campaign_id=%d AND c.automation_id=%d
             AND c.campaign_type='automated'
             AND s.type='ACTION' AND s.`key`='send_email'",
            $cid, $wid
        ) ) : 0;
        if ( 1 !== $wired ) { return $failure( 'linked_campaign_send_step_missing', $wid );
        }
        $send_step = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT step_id FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d AND automation_id=%d",
            $cid, $wid
        ) );
        $path = $wpdb->get_results( $wpdb->prepare(
            "SELECT step_id,next_step_id,alternative_step_id,type,`key` AS `key`,settings
             FROM {$wpdb->prefix}mailerpress_automations_steps WHERE automation_id=%d",
            $wid
        ), ARRAY_A ) ?: array();
        if ( ! self::safe_mailerpress_path( $path, $hook, $send_step ) ) {
            return $failure( 'unsafe_workflow_path_or_missing_subscriber_check', $wid );
        }

        $steps = $wpdb->get_results( $wpdb->prepare(
            "SELECT s.automation_id,s.settings FROM {$wpdb->prefix}mailerpress_automations_steps s
             JOIN {$wpdb->prefix}mailerpress_automations a ON a.id=s.automation_id AND a.status='ENABLED'
             WHERE s.type='TRIGGER' AND s.`key`='custom_trigger'
             AND s.settings LIKE %s",
            '%' . $wpdb->esc_like( $hook ) . '%'
        ), ARRAY_A ) ?: array();
        $matched = array();
        foreach ( $steps as $step ) {
            $cfg = json_decode( (string) $step['settings'], true );
            if ( is_array( $cfg ) && $hook === (string) ( $cfg['hook_name'] ?? '' ) ) {
                $matched[ (int) $step['automation_id'] ] = true;
            }
        }
        // A second enabled listener on the same custom hook can duplicate email.
        if ( count( $matched ) !== 1 || ! isset( $matched[ $wid ] ) ) {
            return $failure( 'missing_or_duplicate_enabled_mailerpress_trigger', $wid );
        }
        return array( 'ready' => true, 'reason' => 'linked_and_owner_approved', 'workflow_id' => $wid );
    }

    /**
     * Fresh-install-safe MailerPress customer fields. No reward codes,
     * voucher details, friend PII or cross-customer links are exported.
     */
    public static function customer_fields( string $email ): array {
        $empty = array(
            'hvacb_referral_eligible' => 'no',
            'hvacb_referral_share_url' => '',
            'hvacb_usable_rewards' => 0,
            'hvacb_next_reward_expiry' => '',
        );
        $user = get_user_by( 'email', $email );
        if ( ! $user || ! is_email( $email ) ) { return $empty;
        }
        $uid = (int) $user->ID;
        global $wpdb;
        $bid = (int) BusinessContext::business_id();
        if ( ReferralAttribution::settings()['referral_enabled'] && RewardsService::enabled() ) {
            $qualifying = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings
                 WHERE business_id=%d AND customer_email=%s AND is_test=0 AND email_verified=1
                 AND status='success' AND fulfilment_status='completed'
                 AND payment_state='paid' AND paid_minor>0 LIMIT 1",
                $bid, strtolower( $email )
            ) );
            if ( $qualifying ) {
                $empty['hvacb_referral_eligible'] = 'yes';
                $base = Settings::page_url( 'home' ) ?: home_url( '/' );
                $url = add_query_arg( 'referral', rawurlencode( ReferralAttribution::code_for_user( $uid ) ), $base );
                if ( 0 === strpos( $url, 'https://' ) ) { $empty['hvacb_referral_share_url'] = $url;
                }
            }
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT data FROM {$wpdb->prefix}hvacb_growth_redemptions
             WHERE business_id=%d AND wp_user_id=%d AND status='issued' AND booking_id IS NULL",
            $bid, $uid
        ), ARRAY_A ) ?: array();
        $expiry = '';
        foreach ( $rows as $row ) {
            $data = json_decode( (string) ( $row['data'] ?? '' ), true );
            if ( ! is_array( $data ) || RewardIssuer::expired( $data ) ) { continue;
            }
            $empty['hvacb_usable_rewards']++;
            $date = substr( (string) ( $data['expires_at'] ?? '' ), 0, 10 );
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) &&
                ( '' === $expiry || $date < $expiry ) ) { $expiry = $date;
            }
        }
        $empty['hvacb_next_reward_expiry'] = $expiry;
        return $empty;
    }

    /** Verified owner-configured rewards only; no individual voucher codes. */
    public static function reward_catalogue(): array {
        $items = array();
        foreach ( RewardsService::rewards() as $r ) {
            $type = (string) ( $r['type'] ?? '' );
            $items[] = array(
                'id' => (string) ( $r['id'] ?? '' ),
                'label' => (string) ( $r['label'] ?? '' ),
                'description' => (string) ( $r['description'] ?? '' ),
                'type' => $type,
                'active' => true,
                'claimable_with_points' => ! empty( $r['claimable'] ),
                'points_cost' => max( 0, (int) ( $r['cost'] ?? 0 ) ),
                'valid_days' => max( 0, (int) ( $r['valid_days'] ?? 0 ) ),
                'fixed_discount' => 'fixed_discount' === $type ? (float) ( $r['value'] ?? 0 ) : null,
                'percent_discount' => 'percentage_discount' === $type ? (float) ( $r['percent'] ?? 0 ) : null,
                'maximum_discount' => 'percentage_discount' === $type ? (float) ( $r['max_discount'] ?? 0 ) : null,
                'free_service_variation_id' => 'free_addon' === $type ? (int) ( $r['variation_id'] ?? 0 ) : null,
                'use' => 'Configuration only. Actual customer eligibility, expiry, current product availability and remaining quantity must be checked before promising this benefit.',
            );
        }
        return $items;
    }

    /**
     * Non-mutating release diagnostic. Safe on fresh installations with zero
     * customers; never fires a domain event or creates a test subscriber.
     */
    public static function self_check(): array {
        $checks = array();
        $test = static function ( string $name, bool $ok, string $note = '' ) use ( &$checks ): void {
            $checks[] = array( 'name' => $name, 'pass' => $ok, 'note' => $note );
        };
        global $wpdb;
        $campaigns_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_campaigns" );
        $segments_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_segments" );
        $test( 'domain_classes_loaded',
            class_exists( '\HVACB\Growth\ReferralAttribution' ) &&
            class_exists( '\HVACB\Growth\RewardIssuer' ) &&
            class_exists( '\HVACB\Notifications\DomainNotificationJournal' ) );
        $test( 'referral_qualified_marketing_listener',
            false !== has_action( 'hvacb_referral_qualified', array( __CLASS__, 'on_referral_qualified' ) ) );
        $test( 'referral_qualified_private_inbox_listener',
            false !== has_action( 'hvacb_referral_qualified',
                array( \HVACB\Notifications\DomainNotificationAdapters::class, 'referral_qualified' ) ) );
        $test( 'referral_private_inbox_contract',
            (string) ( \HVACB\Notifications\EventRegistry::contract( 'referral.qualified' )['source'] ?? '' ) === 'hvacb_referral' );

        $test( 'referral_history_has_clear_customer_title',
            '' !== (string) \HVACB\Notifications\DomainNotificationComposer::history_title( 'referral.qualified' ) );
        $test( 'referral_notification_uses_one_private_thread',
            'referral:17' === \HVACB\Notifications\DomainAttentionPlanner::group( 'referral', 17, 4 ) );
        $test( 'referral_notification_rejects_unknown_customer',
            ! \HVACB\Notifications\DomainNotificationJournal::authorized( 0, 'referral', 0 ) );
        $test( 'referral_inbox_cannot_open_unknown_thread',
            null === \HVACB\Notifications\NotificationThreads::detail_for( 0, 0 ) );
        $test( 'reward_issued_updates_customer_fields',
            false !== has_action( 'hvacb_reward_issued', array( __CLASS__, 'on_reward' ) ) );
        $test( 'reward_redeemed_updates_customer_fields',
            false !== has_action( 'hvacb_reward_used', array( __CLASS__, 'on_reward' ) ) );
        $test( 'reward_rejected_updates_customer_fields',
            false !== has_action( 'hvacb_reward_rejected', array( __CLASS__, 'on_reward' ) ) );
        $test( 'refunded_points_update_customer_fields',
            false !== has_action( 'hvacb_loyalty_points_reversed', array( __CLASS__, 'on_points' ) ) );
        $test( 'booking_updates_shared_segment',
            false !== has_action( 'hvacb_booking_completed', array( MarketingSync::class, 'on_booking' ) ) );
        $test( 'plan_updates_shared_segment',
            false !== has_action( 'hvacb_plan_granted', array( MarketingSync::class, 'on_plan' ) ) );
        $test( 'refunded_referral_and_reward_refresh',
            false !== has_action( 'hvacb_order_refunded', array( __CLASS__, 'on_order_refunded' ) ) );
        $test( 'reward_fields_defined',
            isset( MarketingRules::FIELDS['hvacb_referral_share_url'],
                MarketingRules::FIELDS['hvacb_referral_eligible'],
                MarketingRules::FIELDS['hvacb_usable_rewards'],
                MarketingRules::FIELDS['hvacb_next_reward_expiry'] ) );
        $test( 'only_supported_marketing_signal_types',
            count( array( self::WINBACK_HOOK, self::REFERRAL_HOOK ) ) === 2 );
        $test( 'no_unrequested_winback_send',
            MarketingPrograms::requested( 'winback' ) ||
            ! self::signal_readiness( 'winback', self::WINBACK_HOOK )['ready'] );
        $test( 'no_unrequested_referral_send',
            MarketingPrograms::requested( 'referrals' ) ||
            ! self::signal_readiness( 'referrals', self::REFERRAL_HOOK )['ready'] );
        $legacy = \HVACB\Marketing\CampaignBuilder::status( 'winback' );
        $test( 'unrequested_legacy_winback_is_not_active',
            MarketingPrograms::requested( 'winback' ) || empty( $legacy['enabled'] ),
            empty( $legacy['enabled'] ) ? 'paused' : 'requires workflow review' );
        $non_customer = self::customer_fields( 'hvacb-engagement-no-such-user@example.invalid' );
        $test( 'new_customer_empty_fields_safe',
            'no' === (string) ( $non_customer['hvacb_referral_eligible'] ?? '' ) &&
            0 === (int) ( $non_customer['hvacb_usable_rewards'] ?? -1 ) &&
            '' === (string) ( $non_customer['hvacb_referral_share_url'] ?? 'wrong' ) );
        $drafts = $wpdb->get_results(
            "SELECT step_id,next_step_id,alternative_step_id,type,`key` AS `key`,settings
             FROM {$wpdb->prefix}mailerpress_automations_steps WHERE automation_id=1",
            ARRAY_A
        ) ?: array();
        $legacy_send = (string) $wpdb->get_var(
            "SELECT step_id FROM {$wpdb->prefix}mailerpress_campaigns WHERE automation_id=1 ORDER BY campaign_id LIMIT 1"
        );
        if ( $drafts && $legacy_send ) {
            $test( 'native_sample_subscriber_check_before_send',
                self::safe_mailerpress_path( $drafts, self::WINBACK_HOOK, $legacy_send ) );
            $missing_consent = $drafts;
            foreach ( $missing_consent as &$row ) {
                if ( 'CONDITION' === $row['type'] ) { $row['settings'] = '{"condition":{"logic":"AND","rules":[]}}';
                }
            }
            unset( $row );
            $test( 'reject_workflow_without_subscribed_gate',
                ! self::safe_mailerpress_path( $missing_consent, self::WINBACK_HOOK, $legacy_send ) );
        }
        // Pure customer eligibility matrix, without inserting a subscriber,
        // issuing a reward or triggering a MailerPress automation.
        $winback_date = '2026-11-07';
        $base_facts = array(
            'verified' => true, 'subscribed' => true,
            'future_booking' => false, 'open_case' => false,
            'plan_active' => false, 'already_rewarded' => false,
            'last_completed_paid_date' => '2026-07-01',
        );
        $scenarios = array(
            'eligible_after_real_inactivity' => array( array(), 'eligible' ),
            'deny_unverified' => array( array( 'verified' => false ), 'unverified' ),
            'deny_unsubscribed' => array( array( 'subscribed' => false ), 'marketing_consent_required' ),
            'deny_upcoming_booking' => array( array( 'future_booking' => true ), 'upcoming_booking' ),
            'deny_open_complaint' => array( array( 'open_case' => true ), 'unresolved_case' ),
            'deny_active_service_plan' => array( array( 'plan_active' => true ), 'active_service_plan' ),
            'deny_already_rewarded' => array( array( 'already_rewarded' => true ), 'already_rewarded' ),
            'deny_too_recent_service' => array( array( 'last_completed_paid_date' => '2026-10-27' ), 'not_yet_inactive' ),
            'deny_missing_paid_service' => array( array( 'last_completed_paid_date' => '' ), 'no_completed_paid_service' ),
            'deny_future_service_date' => array( array( 'last_completed_paid_date' => '2026-12-01' ), 'invalid_date' ),
        );
        foreach ( $scenarios as $name => $scenario ) {
            $facts = array_merge( $base_facts, $scenario[0] );
            $decision = \HVACB\Growth\WinBackEligibility::decide( $facts, $winback_date, 90 );
            $test( 'winback_' . $name, (string) ( $decision['reason'] ?? '' ) === $scenario[1] );
        }
        $test( 'two_marketing_goals_wiring_is_optional',
            isset( MarketingPrograms::definitions()['referrals'], MarketingPrograms::definitions()['winback'] ) );
        if ( current_user_can( 'hvacb_manage_rewards' ) ) {
            ob_start();
            try {
                \HVACB\Admin\GrowthAddonsPage::render();
                $ui = (string) ob_get_clean();
                $test( 'loyalty_growth_screen_renders', '' !== $ui && false !== strpos( $ui, 'Connected marketing' ) );
                $test( 'loyalty_has_no_duplicate_mail_campaign_builder',
                    false === strpos( $ui, 'growth_winback_prepare_draft' ) &&
                    false === strpos( $ui, 'Send test to my email' ) );
                $test( 'loyalty_links_to_unified_marketing', false !== strpos( $ui, 'hvacb-marketing' ) );
            } catch ( \Throwable $e ) {
                ob_end_clean();
                $test( 'loyalty_growth_screen_renders', false, 'Read-only render failed.' );
            }
        }
        if ( current_user_can( 'hvacb_manage_campaigns' ) ) {
            ob_start();
            try {
                \HVACB\Admin\ProgramsPage::programs();
                $ui = (string) ob_get_clean();
                $test( 'owner_marketing_screen_renders', '' !== $ui && false !== strpos( $ui, 'Connected loyalty, rewards &amp; communication systems' ) );
                $test( 'owner_marketing_requires_setup',
                    false !== strpos( $ui, 'Save my marketing choices' ) &&
                    false !== strpos( $ui, 'Saving is not activation.' ) );
                $test( 'owner_has_prerequisite_activation_ui',
                    false !== strpos( $ui, 'Setup &amp; activation' ) &&
                    false !== strpos( $ui, 'Activate campaign' ) &&
                    false !== strpos( $ui, 'prerequisites complete' ) );
                // When no program is ready, no live activation form should be
                // exposed. It appears only after verified setup and review.
                $any_actionable = false;
                foreach ( array_keys( MarketingPrograms::definitions() ) as $k ) {
                    $s = MarketingPrograms::status( $k );
                    $ready = \HVACB\Marketing\ActivationReadiness::marketing( $k );
                    if ( $s['requested'] && ( $ready['ready'] || 'active' === $ready['state'] ) ) { $any_actionable = true;
                    }
                }
                $test( 'owner_activation_is_separate_form',
                    false !== strpos( $ui, 'hvacb_marketing_programs_save' ) &&
                    ( $any_actionable ? false !== strpos( $ui, 'hvacb_marketing_activation' )
                        : false === strpos( $ui, 'name="command" value="activate"' ) ) );
            } catch ( \Throwable $e ) {
                ob_end_clean();
                $test( 'owner_marketing_screen_renders', false, 'Read-only render failed.' );
            }
        }
        $test( 'no_campaigns_created_by_diagnostic',
            $campaigns_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_campaigns" ) );
        $test( 'no_segments_created_by_diagnostic',
            $segments_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_segments" ) );
        $failed = array_values( array_filter( $checks, static function ( array $x ) { return ! $x['pass']; } ) );
        return array(
            'total' => count( $checks ),
            'passed' => count( $checks ) - count( $failed ),
            'checks' => $checks,
            'failures' => $failed,
            'note' => 'Pure readiness/hook QA. Real customer delivery, test email, rendering, identity, concurrency and end-to-end referral qualification require separate authorized integration testing.',
        );
    }

    /** CRM / AI explanation, not another configuration panel or mailer. */
    public static function report(): array {
        $growth = ReferralAttribution::settings();
        $reward = RewardsService::enabled();
        $programs = array();
        foreach ( MarketingPrograms::definitions() as $key => $meta ) {
            $state = MarketingPrograms::status( $key );
            $programs[ $key ] = array(
                'requested' => $state['requested'],
                'workflow_state' => $state['state'],
                'workflow_id' => (int) $state['workflow_id'],
                'native_source' => $meta['source'],
                'needs_mailerpress_setup' => $state['requested'] && 'active' !== $state['state'],
                'activation_is_separate_from_earning' => true,
            );
        }
        return array(
            'version' => self::VERSION,
            'loyalty_enabled' => $reward,
            'native_referral_rewards_enabled' => $reward && ! empty( $growth['referral_enabled'] ),
            'native_winback_rewards_enabled' => $reward && ! empty( $growth['winback_enabled'] ),
            'mailerpress_contact_sync_enabled' => MarketingSync::active(),
            'actual_rewards_catalogue' => self::reward_catalogue(),
            'referral_benefits' => array(
                'referrer' => $growth['referrer_benefit'],
                'friend' => $growth['friend_benefit'],
                'confirmed_customer_eligibility_is_required' => true,
            ),
            'winback_reward_id' => (string) $growth['winback_reward_id'],
            'reward_terms_are_configured_not_automatically_promised' => true,
            'programs' => $programs,
            'event_channels' => array(
                'booking_and_payment' => array( 'owner' => 'Bookings and orders', 'delivery' => 'HVACB transactional messages and inbox; no duplicate Marketing transactional workflows' ),
                'loyalty_points_and_rewards' => array( 'owner' => 'Rewards and points', 'delivery' => 'HVACB private inbox and existing operational messages; synchronized to marketing customer fields' ),
                'referral_qualified' => array( 'owner' => 'HVACB referral attribution', 'delivery' => 'HVACB private inbox and marketing trigger only if separately requested, linked, subscribed and enabled', 'hook' => self::REFERRAL_HOOK ),
                'winback_reward_ready' => array( 'owner' => 'HVACB Win-Back eligibility and reward issuer', 'delivery' => 'Marketing trigger only after native voucher exists and owner-approved workflow is enabled', 'hook' => self::WINBACK_HOOK ),
                'service_plans' => array( 'owner' => 'HVACB plans', 'delivery' => 'HVACB customer notifications plus marketing segmentation fields; separate approved marketing when relevant' ),
                'reviews' => array( 'owner' => 'HVACB Reputation', 'delivery' => 'Use existing reputation feedback process, not a second automatic review request' ),
            ),
            'triggers' => array(
                'winback' => self::signal_readiness( 'winback', self::WINBACK_HOOK ),
                'referrals' => self::signal_readiness( 'referrals', self::REFERRAL_HOOK ),
            ),
            'mailerpress_customer_fields' => array(
                'hvacb_customer', 'loyalty_points_balance', 'qualified_referrals',
                'plan_name', 'plan_units_left', 'plan_renewal',
                'hvacb_referral_eligible', 'hvacb_referral_share_url',
                'hvacb_usable_rewards', 'hvacb_next_reward_expiry',
            ),
            'policies' => array(
                'no_auto_campaigns_on_install' => true,
                'no_second_rewards_ledger' => true,
                'owner_goal_request_is_not_activation' => true,
                'mailerpress_marketing_requires_opt_in' => true,
                'never_duplicate_transactional_email_for_marketing' => true,
                'verified_benefits_and_customer_specific_links_only' => true,
                'customer_private_inbox_is_not_a_marketing_send' => true,
                'no_unapproved_followup_campaigns' => true,
            ),
        );
    }
}
