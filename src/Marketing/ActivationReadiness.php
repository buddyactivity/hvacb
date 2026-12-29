<?php
namespace HVACB\Marketing;

use HVACB\Admin\GrowthBoosterLifecycle;
use HVACB\Core\BusinessContext;
use HVACB\Growth\ReferralAttribution;
use HVACB\Growth\ReferralBenefitOptions;
use HVACB\Growth\RewardsService;
use HVACB\Growth\WinBackRewardOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Shared setup checklist for Rewards + Marketing.
 * Never changes settings. Zero contacts is NOT an activation blocker.
 * Only verified, applicable technical conditions may be marked complete.
 */
final class ActivationReadiness {
    private static function item( string $id, bool $ok, string $title, string $help, string $url = '' ): array {
        return array(
            'key' => $id, 'ok' => $ok, 'title' => $title,
            'help' => $help, 'url' => $url,
        );
    }

    private static function reward_url(): string {
        return admin_url( 'admin.php?page=hvacb-rewards-settings&tab=growth' );
    }

    private static function marketing_url(): string {
        return admin_url( 'admin.php?page=hvacb-marketing&tab=programs' );
    }

    public static function growth( string $scope ): array {
        if ( ! in_array( $scope, array( 'referral', 'winback' ), true ) ) {
            return array( 'valid' => false, 'ready' => false, 'checks' => array() );
        }
        $url = self::reward_url();
        $settings = ReferralAttribution::settings();
        $checks = array();
        foreach ( GrowthBoosterLifecycle::checks( $scope ) as $i => $check ) {
            $checks[] = self::item( 'native_' . $i, (bool) $check[0], (string) $check[1], 'Configure or restore the listed native dependency before activating.', $url );
        }
        if ( 'referral' === $scope ) {
            $checks[] = self::item( 'referral_threshold', (int) $settings['referral_min_minor'] > 0,
                'Minimum qualifying booking configured', 'Set a genuine positive qualifying booking amount.', $url );
            foreach ( array( 'referrer', 'friend' ) as $side ) {
                $b = (array) ( $settings[ $side . '_benefit' ] ?? array() );
                $checks[] = self::item( $side . '_benefit',
                    ReferralBenefitOptions::valid( $b ), ucfirst( $side ) . ' benefit configured',
                    'Choose a usable points reward, discount or existing service.', $url );
            }
            $checks[] = self::item( 'secure_referral_codes',
                function_exists( 'hash_hmac' ) && '' !== (string) wp_salt( 'auth' ),
                'Secure referral codes available', 'WordPress authentication salts must be configured.', $url );
        } else {
            $reward = WinBackRewardOptions::current();
            $checks[] = self::item( 'active_native_reward',
                is_array( $reward ) && ! empty( $reward['active'] ) &&
                WinBackRewardOptions::valid( $reward ) &&
                (string) $settings['winback_reward_id'] === WinBackRewardOptions::ID,
                'Active Win-Back reward configured',
                'Save an active, valid Win-Back reward and its redemption terms.', $url );
            $checks[] = self::item( 'inactivity_interval',
                (int) $settings['winback_days'] >= 30 && (int) $settings['winback_days'] <= 730,
                'Inactivity period configured', 'Choose how long a customer must be inactive.', $url );
            $checks[] = self::item( 'cooldown',
                (int) $settings['winback_cooldown'] >= 30 && (int) $settings['winback_cooldown'] <= 3650,
                'Reward frequency configured', 'Choose how long to wait before issuing another Win-Back reward.', $url );
        }
        $blocked = array_values( array_filter( $checks, static function ( array $c ) { return ! $c['ok']; } ) );
        return array(
            'valid' => true, 'feature' => $scope, 'ready' => ! $blocked, 'checks' => $checks,
            'missing' => array_column( $blocked, 'key' ),
            'status' => ! $blocked ? 'ready_to_activate' : 'needs_setup',
            'zero_customers_is_valid' => true,
            'note' => 'Reward setup and marketing emails are different authorizations. Customer eligibility is evaluated at the qualifying event.',
        );
    }

    /** Verify one MailerPress workflow is structurally able to send safely. */
    private static function workflow( string $program, int $workflow, int $campaign ): array {
        $result = array( 'linked' => false, 'safe_path' => false, 'no_other_enabled_listener' => true,
            'editor_blocks' => false, 'compiled_html_ready' => false, 'compiled_html' => '',
            'author_authorized' => false, 'subject' => '', 'fingerprint' => '' );
        if ( $workflow < 1 || $campaign < 1 ) { return $result;
        }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT campaign_id, automation_id, step_id, campaign_type, status, subject, content_html, config
             FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d AND automation_id=%d",
            $campaign, $workflow
        ), ARRAY_A );
        if ( ! $row || 'automated' !== (string) $row['campaign_type'] ) { return $result;
        }
        $result['linked'] = true;
        // MailerPress's custom-hook listener checks the AUTOMATION AUTHOR,
        // not the current business owner. Without this capability its hook
        // is never registered, even when workflow.status is ENABLED.
        $author_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT author FROM {$wpdb->prefix}mailerpress_automations WHERE id=%d",
            $workflow
        ) );
        $result['author_authorized'] = $author_id > 0 && user_can( $author_id, 'manage_options' );
        $editor = json_decode( (string) $row['content_html'], true );
        // MailerPress's campaign table stores the Gutenberg block tree,
        // NOT the compiled sendable HTML. The latter is stored separately by
        // CampaignHtmlOptionStorage and read by its own email-sending workers.
        $result['editor_blocks'] = is_array( $editor ) &&
            'page' === (string) ( $editor['type'] ?? '' ) &&
            ! empty( $editor['children'] );
        $html_option = class_exists( '\\MailerPress\\Services\\CampaignHtmlOptionStorage' )
            ? \MailerPress\Services\CampaignHtmlOptionStorage::getOptionKey( $campaign )
            : 'mailerpress_batch_' . $campaign . '_html';
        $compiled = get_option( $html_option, '' );
        $result['compiled_html'] = is_string( $compiled ) ? $compiled : '';
        $result['subject'] = (string) $row['subject'];
        $html = $result['compiled_html'];
        $result['compiled_html_ready'] = '' !== trim( $html ) &&
            strlen( $html ) <= 1048576 &&
            (bool) preg_match( '/<\\s*(?:html|body|table|div|p|section)\\b/i', $html ) &&
            ! ( is_array( json_decode( $html, true ) ) ) ;
        $steps = $wpdb->get_results( $wpdb->prepare(
            "SELECT step_id,next_step_id,alternative_step_id,type,`key` AS `key`,settings
             FROM {$wpdb->prefix}mailerpress_automations_steps WHERE automation_id=%d",
            $workflow
        ), ARRAY_A ) ?: array();
        // Win-Back, Referrals, VIP recognition and Promotions use verified event hooks and
        // one subscription check immediately before the send. Unknown triggers
        // are not enabled until a separately reviewed native adapter exists.
        $events = array(
            'winback' => EngagementCoordinator::WINBACK_HOOK,
            'referrals' => EngagementCoordinator::REFERRAL_HOOK,
            'vip' => VipRecognition::HOOK,
            'promotions' => PromotionOffer::HOOK,
        );
        // The four lifecycle cards use the registry hooks, fired by LifecycleEmails.
        foreach ( LifecycleRules::PROGRAMS as $lifecycle ) {
            $events[ $lifecycle ] = EngagementTriggers::hook( $lifecycle );
        }
        $hook = (string) ( $events[ $program ] ?? '' );
        $result['safe_path'] = '' !== $hook &&
            EngagementCoordinator::safe_mailerpress_path( $steps, $hook, (string) $row['step_id'] );
        if ( '' !== $hook ) {
            $enabled = $wpdb->get_results(
                "SELECT a.id,s.settings FROM {$wpdb->prefix}mailerpress_automations a
                 INNER JOIN {$wpdb->prefix}mailerpress_automations_steps s ON s.automation_id=a.id
                 WHERE a.status='ENABLED' AND s.type='TRIGGER' AND s.`key`='custom_trigger'",
                ARRAY_A
            ) ?: array();
            $other = 0;
            foreach ( $enabled as $step ) {
                $config = json_decode( (string) $step['settings'], true );
                if ( (string) ( $config['hook_name'] ?? '' ) === $hook && (int) $step['id'] !== $workflow ) { $other++;
                }
            }
            $result['no_other_enabled_listener'] = 0 === $other;
        }
        $result['fingerprint'] = hash( 'sha256', wp_json_encode( array(
            (int) $workflow, (int) $campaign,
            (string) $row['subject'], (string) $row['content_html'],
            (string) $result['compiled_html'], (string) $row['config'], $steps,
            (int) $author_id, (bool) $result['author_authorized'],
        ) ) );
        return $result;
    }

    public static function marketing( string $key ): array {
        if ( ! isset( MarketingPrograms::definitions()[ $key ] ) ) {
            return array( 'valid' => false, 'ready' => false, 'checks' => array(), 'missing' => array( 'invalid_program' ) );
        }
        $status = MarketingPrograms::status( $key );
        $guide = CampaignFoundation::readiness( $key );
        $checks = array();
        $marketing_url = self::marketing_url();
        $reward_url = self::reward_url();
        $mailer_campaigns_url = admin_url( 'admin.php?page=mailerpress%2Fcampaigns.php&path=%2Fhome%2Fcampaigns' );
        $mailer_workflows_url = admin_url( 'admin.php?page=mailerpress%2Fcampaigns.php&path=%2Fhome%2Fworkflow' );
        $mailer_settings_url = admin_url( 'admin.php?page=mailerpress%2Fcampaigns.php&path=%2Fhome%2Fsettings' );
        $checks[] = self::item( 'requested', (bool) $status['requested'], 'Program selected',
            'Select this goal and save your marketing choices.', $marketing_url );
        if ( 'referrals' === $key || 'winback' === $key ) {
            $scope = 'referrals' === $key ? 'referral' : 'winback';
            $g = self::growth( $scope );
            $settings = ReferralAttribution::settings();
            $enabled = 'winback' === $scope ? $settings['winback_enabled'] : $settings['referral_enabled'];
            $checks[] = self::item( 'reward_program_ready', (bool) $g['ready'] && RewardsService::enabled() && (bool) $enabled,
                'Related reward program active', 'Complete and activate the related Loyalty & Growth program first.', $reward_url );
        }
        foreach ( (array) ( $guide['requirements'] ?? array() ) as $item ) {
            $id = (string) ( $item['key'] ?? '' );
            if ( 'owner_requested' === $id ) { continue;
            }
            $where = $marketing_url;
            if ( 'service_cycles' === $id ) { $where = admin_url( 'admin.php?page=hvacb-marketing&tab=intelligence' );
            }
            if ( 'sender_from' === $id || 'mailerpress' === $id ) { $where = $mailer_settings_url;
            }
            if ( in_array( $id, array( 'contact_address', 'business_name' ), true ) ) { $where = admin_url( 'admin.php?page=fluent-cart#/settings/store' );
            }
            $checks[] = self::item( $id, ! empty( $item['ok'] ), self::title( $id ), (string) ( $item['message'] ?? '' ), $where );
        }
        $linked = (int) $status['workflow_id'] > 0 && (int) $status['campaign_id'] > 0;
        $checks[] = self::item( 'linked', $linked,
            'Email draft linked', 'Prepare the specific campaign using your connected AI assistant or the email designer, then link its matching workflow and campaign.', $mailer_campaigns_url );
        $flow = $linked ? self::workflow( $key, (int) $status['workflow_id'], (int) $status['campaign_id'] ) : array();
        $checks[] = self::item( 'matching_campaign', ! empty( $flow['linked'] ),
            'Campaign belongs to this workflow', 'The linked campaign must be an automated email attached to this exact workflow.', $mailer_campaigns_url );
        if ( in_array( $key, array_merge( array( 'winback', 'referrals', 'vip', 'promotions' ), LifecycleRules::PROGRAMS ), true ) ) {
            $checks[] = self::item( 'authorized_hook_owner', ! empty( $flow['author_authorized'] ),
                'Custom-trigger workflow is authorized',
                'The email workflow must have an author with administrator permissions; otherwise its custom event listener cannot run.',
                $mailer_workflows_url );
        }
        $checks[] = self::item( 'consent_safe_workflow', ! empty( $flow['safe_path'] ),
            'Audience and consent protection verified',
            in_array( $key, array_merge( array( 'referrals', 'winback', 'vip', 'promotions' ), LifecycleRules::PROGRAMS ), true )
                ? 'Use one verified HVACB event trigger, one current subscribed-contact condition and one email send step without unsafe branches.'
                : 'A verified event adapter and subscription-safe workflow are required for this campaign. The generic trigger has not yet been approved.',
            $mailer_workflows_url );
        $checks[] = self::item( 'no_duplicate_trigger', ! empty( $flow['no_other_enabled_listener'] ),
            'No competing active trigger', 'Pause any other enabled workflow listening to the same event.', $mailer_workflows_url );
        $html = (string) ( $flow['compiled_html'] ?? '' );
        $creative = ! empty( $flow['editor_blocks'] ) && ! empty( $flow['compiled_html_ready'] )
            ? CampaignFoundation::validate_draft( $key, (string) ( $flow['subject'] ?? '' ), $html )
            : array( 'content_checks_passed' => false, 'blocking_issues' => array() );
        $checks[] = self::item( 'compiled_html', ! empty( $creative['content_checks_passed'] ),
            'Email design and compiled HTML validated',
            'Save the Gutenberg block editor and its compiled HTML in the email designer. Verify the rendered email, footer, unsubscribe and actual call-to-action.', $mailer_campaigns_url );
        // Approval binds to actual campaign markup, the source reward or
        // service rules, and business identity. Changing any verified claim
        // invalidates the earlier approval at the next request.
        $brand = CampaignFoundation::brand();
        $business_stamp = array(
            'name' => $brand['name'], 'address' => $brand['address'],
            'sender' => $brand['sender'], 'palette' => $brand['palette'],
        );
        $value_source = array();
        if ( 'winback' === $key ) {
            $value_source = array( ReferralAttribution::settings(), WinBackRewardOptions::current() );
        } elseif ( 'referrals' === $key ) {
            $value_source = ReferralAttribution::settings();
        } elseif ( 'repeat_bookings' === $key ) {
            $value_source = AudienceEngine::config()['cycles'];
        } elseif ( 'vip' === $key ) {
            $value_source = array( AudienceEngine::config(), RewardsService::rewards() );
        } elseif ( 'reviews' === $key ) {
            $value_source = $brand['review_url'];
        } elseif ( 'promotions' === $key ) {
            $value_source = AudienceEngine::products();
        }
        $approval_fingerprint = ! empty( $flow['fingerprint'] )
            ? hash( 'sha256', wp_json_encode( array(
                $flow['fingerprint'], $business_stamp, $value_source,
            ) ) ) : '';
        $blocks = array_values( array_filter( $checks, static function ( array $c ) { return ! $c['ok']; } ) );
        return array(
            'valid' => true, 'program' => $key, 'ready' => ! $blocks,
            'state' => ! $status['requested'] ? 'not_requested' :
                ( 'active' === $status['state'] && ! $blocks ? 'active' :
                ( ! $blocks && MarketingActivation::paused( $key ) ? 'paused' :
                ( ! $blocks ? 'ready_to_activate' : 'needs_setup' ) ) ),
            'checks' => $checks, 'missing' => array_column( $blocks, 'key' ),
            'fingerprint' => $approval_fingerprint,
            'content_problems' => array_column( (array) ( $creative['blocking_issues'] ?? array() ), 'key' ),
            'manual_approval_required' => array(
                'owner_reviewed_email_and_offer',
                'owner_tested_actual_mailerpress_email_rendering',
                'owner_verified_sender_domain_and_compliance',
            ),
            'zero_customers_is_valid' => true,
            'recipient_count' => (int) ( $guide['subscribed_contacts_now'] ?? 0 ),
            'note' => 'Zero subscribers is normal for new installations. An owner request alone does not create or activate a campaign.',
        );
    }

    private static function title( string $key ): string {
        return (array(
            'mailerpress' => 'Marketing connected',
            'business_name' => 'Business identity configured',
            'contact_address' => 'Business postal address present',
            'sender_from' => 'Valid marketing sender configured',
            'published_services' => 'Published services available',
            'service_cycles' => 'Service return intervals configured',
            'review_destination' => 'Review destination configured',
        ))[ $key ] ?? ucwords( str_replace( '_', ' ', $key ) );
    }

    /** Only read-only QA, including a zero-customer installation. */
    public static function smoke_test(): array {
        $out = array();
        foreach ( array( 'referral', 'winback' ) as $key ) {
            $r = self::growth( $key );
            $out[ 'reward_' . $key ] = $r['valid'] && count( $r['checks'] ) >= 4;
        }
        foreach ( array_keys( MarketingPrograms::definitions() ) as $key ) {
            $m = self::marketing( $key );
            $out[ 'marketing_' . $key ] = $m['valid'] && count( $m['checks'] ) >= 6 &&
                $m['zero_customers_is_valid'] &&
                ( ! $m['ready'] || '' !== $m['fingerprint'] );
        }
        $out['unrequested_winback_not_ready'] = MarketingPrograms::requested( 'winback' ) ||
            ! self::marketing( 'winback' )['ready'];
        $out['unrequested_referral_not_ready'] = MarketingPrograms::requested( 'referrals' ) ||
            ! self::marketing( 'referrals' )['ready'];

        // Exercise a real saved MailerPress workflow graph without linking,
        // enabling or sending it. Fresh installs with zero campaigns simply
        // have no sample to inspect, which is valid.
        global $wpdb;
        $sample = $wpdb->get_row(
            "SELECT c.campaign_id,c.automation_id
             FROM {$wpdb->prefix}mailerpress_campaigns c
             JOIN {$wpdb->prefix}mailerpress_automations_steps s
               ON s.automation_id=c.automation_id
             WHERE s.type='TRIGGER' AND s.`key`='custom_trigger'
               AND s.settings LIKE '%mailerpress_custom_hvacb_winback_ready%'
             ORDER BY c.campaign_id LIMIT 1",
            ARRAY_A
        );
        if ( is_array( $sample ) ) {
            $flow = self::workflow( 'winback', (int) $sample['automation_id'], (int) $sample['campaign_id'] );
            $out['native_mailerpress_draft_graph_readable'] = ! empty( $flow['linked'] ) &&
                ! empty( $flow['safe_path'] ) &&
                strlen( (string) ( $flow['fingerprint'] ?? '' ) ) === 64;
            $out['native_workflow_author_can_register_hook'] = ! empty( $flow['author_authorized'] );
            $out['native_editor_blocks_are_valid'] = ! empty( $flow['editor_blocks'] );
            $out['compiled_html_candidate_is_html'] = ! empty( $flow['compiled_html_ready'] );
        }

        return array(
            'total' => count( $out ),
            'passed' => count( array_filter( $out ) ),
            'checks' => $out, 'no_data_modified' => true,
        );
    }
}
