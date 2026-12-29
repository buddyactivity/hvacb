<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessContext;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Intent and delivery are different states. Nothing here creates campaigns,
 * segments, templates, subscribers or MailerPress workflows.
 *
 * This registry is the canonical owner-approved requirement for an AI assistant
 * or an operator. Never infer permission to send from an owner's request.
 */
final class MarketingPrograms {
    const REQUESTS = 'hvacb_marketing_program_requests_v1';
    const EXECUTIONS = 'hvacb_marketing_program_executions_v1';
    const BRIEF = 'hvacb_marketing_program_brief_v1';
    const NONCE = 'hvacb_marketing_program_request';

    public static function definitions(): array {
        return array(
            'repeat_bookings' => array(
                'name' => 'Get more repeat bookings', 'description' => 'Invite customers back when a previously completed service is due again.',
                'icon' => 'calendar', 'audiences' => array( 'ready_to_rebook', 'overdue_service' ),
                'needs' => array( 'service_cycles' ), 'source' => 'HVACB completed services and upcoming bookings',
            ),
            'winback' => array(
                'name' => 'Bring back old customers', 'description' => 'Reach customers who have not visited for a while.',
                'icon' => 'refresh', 'audiences' => array( 'inactive', 'dormant' ),
                'needs' => array(), 'source' => 'HVACB visit history and configured win-back eligibility',
            ),
            'vip' => array(
                'name' => 'Reward your best customers', 'description' => 'Recognize your most valuable and frequent customers.',
                'icon' => 'heart', 'audiences' => array( 'vip', 'high_value', 'frequent' ),
                'needs' => array(), 'source' => 'HVACB customer value and existing loyalty rules',
            ),
            'reviews' => array(
                'name' => 'Get more customer reviews', 'description' => 'Encourage customers to share feedback after a completed service.',
                'icon' => 'star', 'audiences' => array( 'recent_visit' ),
                'needs' => array( 'review_destination' ), 'source' => 'HVACB Reputation and completed visits',
            ),
            'promotions' => array(
                'name' => 'Promote services and offers', 'description' => 'Introduce relevant services, new products and approved promotions.',
                'icon' => 'megaphone', 'audiences' => array( 'returning', 'online' ),
                'needs' => array( 'service_catalogue' ), 'source' => 'Catalogue and business-approved offers',
            ),
            'referrals' => array(
                'name' => 'Encourage customer referrals', 'description' => 'Invite eligible customers to recommend your business.',
                'icon' => 'share', 'audiences' => array( 'referral_advocates', 'frequent' ),
                'needs' => array(), 'source' => 'HVACB referral and loyalty program',
            ),
            // Customer-lifecycle campaigns. One email each, decided by LifecycleRules and
            // fired by LifecycleEmails. They name no audience group on purpose: who is due
            // depends on each customer's own dates, which a group count cannot show.
            'welcome' => array(
                'name' => 'Welcome new customers', 'description' => 'Say hello to people who have just agreed to hear from you. Sent once, within a week of joining.',
                'icon' => 'smile', 'audiences' => array(),
                'needs' => array(), 'source' => 'HVACB customers who agreed to offers and joined in the last week',
            ),
            'first_thanks' => array(
                'name' => 'Thank customers after their first booking', 'description' => 'A short thank-you the day after a customer\'s first visit. Sent once.',
                'icon' => 'heart', 'audiences' => array(),
                'needs' => array(), 'source' => 'HVACB completed first visits',
            ),
            'second_nudge' => array(
                'name' => 'Invite a second booking', 'description' => 'A friendly reminder a month after a first visit, only if the customer has not booked again.',
                'icon' => 'calendar', 'audiences' => array(),
                'needs' => array(), 'source' => 'HVACB customers with exactly one completed visit and no upcoming booking',
            ),
            'anniversary' => array(
                'name' => 'Celebrate one year as a customer', 'description' => 'A thank-you on the anniversary of a customer\'s first booking. Sent once each year.',
                'icon' => 'star', 'audiences' => array(),
                'needs' => array(), 'source' => 'HVACB first booking dates',
            ),
            // One-off campaigns the owner times by picking a date (OneOffDates). They go once,
            // on that date, to every customer who agreed to offers.
            'service_announcement' => array(
                'name' => 'Announce a new service', 'description' => 'Tell customers about a service you have just added. You pick the service and the day. It goes once, that day.',
                'icon' => 'megaphone', 'audiences' => array(),
                'needs' => array(), 'source' => 'A service and a day you choose',
            ),
            'occasions' => array(
                'name' => 'Seasonal and holiday messages', 'description' => 'A short greeting for each occasion you add, such as New Year or a festival. Each goes out once, on its own day.',
                'icon' => 'calendar', 'audiences' => array(),
                'needs' => array(), 'source' => 'The occasions you add',
            ),
        );
    }

    public static function requests(): array {
        $r = get_option( self::REQUESTS, array() );
        return is_array( $r ) ? $r : array();
    }

    public static function executions(): array {
        $r = get_option( self::EXECUTIONS, array() );
        return is_array( $r ) ? $r : array();
    }

    public static function requested( string $key ): bool {
        $r = self::requests();
        return ! empty( $r[ $key ]['requested'] );
    }

    public static function status( string $key ): array {
        global $wpdb;
        $requests = self::requests();
        $entry = isset( $requests[ $key ] ) && is_array( $requests[ $key ] ) ? $requests[ $key ] : array();
        $linked = self::executions();
        $exec = isset( $linked[ $key ] ) && is_array( $linked[ $key ] ) ? $linked[ $key ] : array();
        $wanted = ! empty( $entry['requested'] );
        $id = absint( $exec['workflow_id'] ?? 0 );
        $mp_status = '';
        if ( $id ) {
            $table = $wpdb->prefix . 'mailerpress_automations';
            // The stored ID is tied to a real workflow; do not trust a cached "enabled" flag.
            $mp_status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id=%d", $id ) );
        }
        $pending_jobs = 0;
        if ( $id && ! $wanted ) {
            $jobs_table = $wpdb->prefix . 'mailerpress_automations_jobs';
            $pending_jobs = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$jobs_table} WHERE automation_id=%d AND status IN ('ACTIVE','PROCESSING','WAITING')", $id ) );
        }
        if ( ! $wanted && ( 'ENABLED' === $mp_status || $pending_jobs > 0 ) ) {
            $state = 'pause_required';
            $label = 'Pause needs review';
        } elseif ( ! $wanted ) {
            $state = 'not_requested';
            $label = 'Not requested';
        } elseif ( 'ENABLED' === $mp_status ) {
            if ( MarketingActivation::approved( $key, $id, absint( $exec['campaign_id'] ?? 0 ) ) ) {
                $state = 'active';
                $label = 'Active';
            } else {
                $state = 'needs_review';
                $label = 'Approval required';
            }
        } elseif ( $id && $mp_status ) {
            $state = MarketingActivation::paused( $key ) ? 'paused' : 'needs_setup';
            $label = 'paused' === $state ? 'Paused' : 'Draft connected';
        } elseif ( $id ) {
            $state = 'repair_needed';
            $label = 'Needs setup review';
        } else {
            $state = 'requested';
            $label = 'Setup requested';
        }
        return array(
            'key' => $key, 'state' => $state, 'label' => $label, 'requested' => $wanted,
            'requested_at' => (string) ( $entry['requested_at'] ?? '' ),
            'updated_at' => (string) ( $entry['updated_at'] ?? '' ),
            'workflow_id' => $id, 'campaign_id' => absint( $exec['campaign_id'] ?? 0 ),
            'segment_ids' => array_values( array_map( 'absint', (array) ( $exec['segment_ids'] ?? array() ) ) ),
            'mailerpress_status' => $mp_status, 'pending_jobs' => $pending_jobs,
        );
    }

    /** Owner choices only. Does not provision ANY marketing resources. */
    public static function save_choices( array $keys ): array {
        $valid = self::definitions();
        $selected = array_fill_keys( array_intersect( array_keys( $valid ), array_map( 'sanitize_key', $keys ) ), true );
        $previous = self::requests();
        $now = current_time( 'mysql' );
        $out = array();
        foreach ( $valid as $key => $def ) {
            $before = ! empty( $previous[ $key ]['requested'] );
            $wanted = isset( $selected[ $key ] );
            $entry = isset( $previous[ $key ] ) && is_array( $previous[ $key ] ) ? $previous[ $key ] : array();
            $entry['requested'] = $wanted;
            if ( $before !== $wanted ) {
                $entry['updated_at'] = $now;
                if ( $wanted ) { $entry['requested_at'] = $now;
                }
                if ( ! $wanted ) { $entry['withdrawn_at'] = $now;
                }
                $entry['requested_by'] = get_current_user_id();
            }
            $out[ $key ] = $entry;
        }
        update_option( self::REQUESTS, $out, false );
        // Opting out is not just a visual preference. Pause only workflows
        // explicitly linked to this managed program; never touch other workflows.
        foreach ( $valid as $key => $def ) {
            if ( ! empty( $previous[ $key ]['requested'] ) && empty( $out[ $key ]['requested'] ) ) {
                self::pause_linked_workflow( $key );
            }
        }
        update_option( self::BRIEF, self::brief(), false );
        return $out;
    }

    private static function pause_linked_workflow( string $key ): void {
        global $wpdb;
        $execs = self::executions();
        $id = absint( $execs[ $key ]['workflow_id'] ?? 0 );
        if ( ! $id ) { return;
        }
        MarketingActivation::pause( $key ); // Also revokes approval and cancels waiting jobs.

    }

    /** Link actual MailerPress resources after operator verification; no activation. */
    public static function link( string $key, int $workflow_id, int $campaign_id, array $segment_ids = array() ): bool {
        global $wpdb;
        if ( ! isset( self::definitions()[ $key ] ) || ! self::requested( $key ) || $workflow_id < 1 || $campaign_id < 1 ) { return false;
        }
        $w = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mailerpress_automations WHERE id=%d", $workflow_id ) );
        $c = $wpdb->get_var( $wpdb->prepare( "SELECT campaign_id FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d AND automation_id=%d", $campaign_id, $workflow_id ) );
        if ( ! $w || ! $c ) { return false;
        }
        // Linking is preparation, not permission to send. Never attach an
        // already enabled workflow or reuse one campaign across two outcomes.
        $status = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}mailerpress_automations WHERE id=%d", $workflow_id
        ) );
        // Only the real MailerPress DRAFT state is safe to link.
        if ( 'DRAFT' !== $status ) { return false;
        }
        $exec = self::executions();
        foreach ( $exec as $other => $entry ) {
            if ( $other !== $key &&
                ( (int) ( $entry['workflow_id'] ?? 0 ) === $workflow_id ||
                  (int) ( $entry['campaign_id'] ?? 0 ) === $campaign_id ) ) { return false;
            }
        }
        MarketingActivation::forget_approval( $key );
        MarketingActivation::forget_pause( $key );
        $exec[ $key ] = array( 'workflow_id' => $workflow_id, 'campaign_id' => $campaign_id,
            'segment_ids' => array_values( array_unique( array_filter( array_map( 'absint', $segment_ids ) ) ) ),
            'linked_at' => current_time( 'mysql' ), 'linked_by' => get_current_user_id() );
        update_option( self::EXECUTIONS, $exec, false );
        update_option( self::BRIEF, self::brief(), false );
        return true;
    }

    /** Read-only brief. A request never implies a right to send. */
    public static function brief(): array {
        $brand = Brand::get();
        $cfg = AudienceEngine::config();
        $programs = array();
        foreach ( self::definitions() as $key => $def ) {
            $programs[ $key ] = array_merge( $def, self::status( $key ) );
            $programs[ $key ]['conditions_to_resolve'] = array(
                'consent', 'suppression', 'sender_configuration', 'no_duplicate_workflow',
                'validated_email_html', 'existing_reward_eligibility', 'owner_authorization',
            );
        }
        $audiences = array();
        $registry = AudienceEngine::registry();
        foreach ( AudienceEngine::presets( $cfg ) as $key => $def ) {
            $audiences[ $key ] = array(
                'name' => $def['title'], 'description' => $def['detail'],
                'rules' => $def['rules'], 'requires_subscription_for_sending' => true,
                'created_in_mailerpress' => ! empty( $registry[ $key ]['id'] ),
            );
        }
        return array(
            'schema_version' => 1,
            'generated_at' => current_time( 'mysql' ),
            'site' => home_url( '/' ),
            'business' => array(
                'id' => BusinessContext::business_id(), 'industry' => BusinessContext::type(),
                'name' => (string) $brand['name'], 'currency' => (string) BusinessContext::get()->getCurrency(),
                'logo' => (string) $brand['logo'], 'website' => home_url( '/' ),
                'booking_page' => \HVACB\Storefront\Settings::page_url( 'home' ) ?: home_url( '/' ),
                'review_destination_configured' => ! empty( $brand['review_url'] ),
            ),
            'creative_foundation' => array(
                'version' => CampaignFoundation::VERSION,
                'brand' => CampaignFoundation::brand(),
                'email_design_system' => CampaignFoundation::design_system(),
                'per_program_playbook_available' => true,
                'guide_ability' => 'hvacb-marketing/get-campaign-guide',
                'validation_ability' => 'hvacb-marketing/validate-email-draft',
                'creative_director_ability' => 'hvacb-marketing/get-creative-direction',
                'creative_sequence_review_ability' => 'hvacb-marketing/review-creative-sequence',
                'prerequisite_readiness_ability' => 'hvacb-marketing/get-activation-readiness',
                'activation_safeguards_ability' => 'hvacb-marketing/check-activation-safeguards',
                'campaign_activation_is_owner_only_in_hvacb' => true,
                'industry_creative_profiles_are_guidance_not_canned_emails' => true,
            ),
            'customer_intelligence' => array(
                'recent_days' => (int) $cfg['recent_days'], 'inactive_days' => (int) $cfg['lapsed_days'],
                'dormant_days' => (int) $cfg['dormant_days'], 'frequent_bookings' => (int) $cfg['frequent_bookings'],
                'high_value_min_spend' => (float) $cfg['high_spend'], 'vip_min_spend' => (float) $cfg['vip_spend'],
                'service_cycles_days_by_fluentcart_product_id' => (array) $cfg['cycles'],
                'definitions' => $audiences,
                'recommendations' => AudienceRecommendations::report(),
            ),
            'programs' => $programs,
            'unified_engagement' => EngagementCoordinator::report(),
            'implementation_policy' => array(
                'no_campaigns_or_segments_on_install' => true,
                'request_is_not_activation' => true,
                'create_only_explicitly_requested_programs' => true,
                'draft_first' => true,
                'never_invent_rewards' => true,
                'verify_sendable_subscribers_before_sending' => true,
                'owner_approval_required_for_activation' => true,
                'existing_hvacb_reputation_and_loyalty_are_sources_of_truth' => true,
            ),
        );
    }

    public static function register(): void {
        add_action( 'admin_post_hvacb_marketing_programs_save', array( __CLASS__, 'handle_save' ) );
        add_action( 'rest_api_init', static function (): void {
            register_rest_route( 'hvacb/v1', '/marketing/programs', array(
                'methods' => 'GET', 'callback' => static function () { return rest_ensure_response( self::brief() ); },
                'permission_callback' => static function () { return current_user_can( 'hvacb_manage_campaigns' ); },
            ) );
            register_rest_route( 'hvacb/v1', '/marketing/audiences/preview', array(
                'methods' => 'GET',
                'callback' => static function ( \WP_REST_Request $r ) {
                    $key = sanitize_key( (string) $r->get_param( 'key' ) );
                    $definitions = AudienceEngine::catalogue();
                    if ( ! isset( $definitions[ $key ] ) ) { return new \WP_Error( 'unknown_audience', 'Unknown audience definition.', array( 'status' => 404 ) );
                    }
                    $def = $definitions[ $key ];
                    $opportunities = AudienceEngine::count( $def, false );
                    $sendable = AudienceEngine::count( $def, true );
                    return rest_ensure_response( array(
                        'key' => $key, 'name' => $def['title'], 'description' => $def['detail'],
                        'opportunity_count' => $opportunities, 'subscribed_count' => $sendable,
                        'counts_available' => null !== $opportunities && null !== $sendable,
                        'requires_campaign_approval' => true,
                        'notes' => 'Preview counts may be stale until customer history has synchronized. This endpoint never creates segments or sends campaigns.',
                    ) );
                },
                'permission_callback' => static function () { return current_user_can( 'hvacb_manage_campaigns' ); },
            ) );
            register_rest_route( 'hvacb/v1', '/marketing/programs/link', array(
                'methods' => 'POST',
                'callback' => static function ( \WP_REST_Request $r ) {
                    $key = sanitize_key( (string) $r->get_param( 'program' ) );
                    $ok = self::link( $key, absint( $r->get_param( 'workflow_id' ) ), absint( $r->get_param( 'campaign_id' ) ),
                        (array) $r->get_param( 'segment_ids' ) );
                    return $ok ? rest_ensure_response( array( 'success' => true, 'status' => self::status( $key ) ) )
                        : new \WP_Error( 'invalid_marketing_link', 'Link only a requested program to an existing matching email workflow and campaign.', array( 'status' => 400 ) );
                },
                'permission_callback' => static function () { return current_user_can( 'manage_options' ); },
            ) );
        } );
    }

    public static function handle_save(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) { wp_die( 'Not allowed', '', 403 );
        }
        check_admin_referer( self::NONCE );
        $raw = isset( $_POST['programs'] ) && is_array( $_POST['programs'] ) ? wp_unslash( $_POST['programs'] ) : array();
        self::save_choices( array_map( 'sanitize_key', $raw ) );
        wp_safe_redirect( add_query_arg( array( 'page' => \HVACB\Admin\MarketingPage::PAGE, 'tab' => 'programs', 'saved_programs' => 1 ), admin_url( 'admin.php' ) ) );
        exit;
    }
}
