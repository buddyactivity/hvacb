<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

/**
 * Owner-authorised marketing lifecycle. No automatically created campaigns,
 * no implied approval on selecting an outcome, and no approval by an AI tool.
 */
final class MarketingActivation {
    const APPROVALS = 'hvacb_marketing_activation_approvals_v1';
    const PAUSES = 'hvacb_marketing_activation_pauses_v1';
    const NONCE = 'hvacb_marketing_activation_v1';

    public static function register(): void {
        add_action( 'admin_post_hvacb_marketing_activation', array( __CLASS__, 'handle_post' ) );
        add_action( 'init', array( __CLASS__, 'enforce' ), 80 );
        add_action( 'rest_api_init', static function (): void {
            register_rest_route( 'hvacb/v1', '/marketing/prerequisites', array(
                'methods' => 'GET',
                'callback' => static function () {
                    $programs = array();
                    foreach ( array_keys( MarketingPrograms::definitions() ) as $k ) {
                        $programs[ $k ] = ActivationReadiness::marketing( $k );
                    }
                    return rest_ensure_response( array(
                        'marketing' => $programs,
                        'rewards' => array(
                            'referral' => ActivationReadiness::growth( 'referral' ),
                            'winback' => ActivationReadiness::growth( 'winback' ),
                        ),
                    ) );
                },
                'permission_callback' => static function () { return current_user_can( 'hvacb_manage_campaigns' ); },
            ) );
        } );
    }

    public static function approvals(): array {
        $r = get_option( self::APPROVALS, array() );
        return is_array( $r ) ? $r : array();
    }

    public static function approval( string $key ): array {
        $r = self::approvals();
        return is_array( $r[ $key ] ?? null ) ? $r[ $key ] : array();
    }

    public static function approved( string $key, int $workflow, int $campaign ): bool {
        $a = self::approval( $key );
        return $workflow > 0 && $campaign > 0 &&
            (int) ( $a['workflow_id'] ?? 0 ) === $workflow &&
            (int) ( $a['campaign_id'] ?? 0 ) === $campaign &&
            ! empty( $a['approved_at'] ) &&
            ! empty( $a['fingerprint'] );
    }

    public static function paused( string $key ): bool {
        $states = get_option( self::PAUSES, array() );
        return is_array( $states ) && ! empty( $states[ $key ]['paused_at'] );
    }

    public static function forget_pause( string $key ): void {
        $states = get_option( self::PAUSES, array() );
        if ( is_array( $states ) && isset( $states[ $key ] ) ) {
            unset( $states[ $key ] );
            update_option( self::PAUSES, $states, false );
        }
    }

    private static function mark_pause( string $key, string $reason ): void {
        $states = get_option( self::PAUSES, array() );
        if ( ! is_array( $states ) ) { $states = array();
        }
        $states[ $key ] = array(
            'paused_at' => current_time( 'mysql', true ), 'reason' => sanitize_key( $reason ),
        );
        update_option( self::PAUSES, $states, false );
    }

    /** Called upon changing a linked campaign or withdrawing its request. */
    public static function forget_approval( string $key ): void {
        $all = self::approvals();
        if ( isset( $all[ $key ] ) ) {
            unset( $all[ $key ] );
            update_option( self::APPROVALS, $all, false );
        }
    }

    /**
     * Internal workflow suspension; never pauses the native loyalty program.
     * Queued ACTIVE/WAITING jobs are cancelled, PROCESSING cannot be guaranteed
     * stopped. Keeps a visible review warning for in-flight jobs.
     */
    public static function pause( string $key, string $reason = 'manual' ): array {
        $execs = MarketingPrograms::executions();
        $id = (int) ( $execs[ $key ]['workflow_id'] ?? 0 );
        self::forget_approval( $key );
        if ( ! $id ) { return array( 'success' => true, 'program' => $key, 'in_flight_jobs' => 0 );
        }
        global $wpdb;
        $t = $wpdb->prefix . 'mailerpress_automations';
        $jobs = $wpdb->prefix . 'mailerpress_automations_jobs';
        // MailerPress's workflow status column is ENUM('DRAFT','ENABLED').
        // DISABLED is NOT a supported database value on this installation:
        // MySQL can silently coerce it into an empty status, breaking the UI.
        // DRAFT is the provider's authoritative paused/not-sending state.
        $paused = $wpdb->update( $t, array(
            'status' => 'DRAFT', 'updated_at' => current_time( 'mysql', true ),
        ), array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
        $actual_status = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$t} WHERE id=%d", $id
        ) );
        if ( false === $paused || 'DRAFT' !== $actual_status ) {
            return array( 'success' => false, 'error' => 'workflow_pause_not_confirmed' );
        }
        $cancelled = $wpdb->query( $wpdb->prepare(
            "UPDATE {$jobs} SET status='CANCELLED',updated_at=%s
             WHERE automation_id=%d AND status IN ('ACTIVE','WAITING')",
            current_time( 'mysql', true ), $id
        ) );
        $processing = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobs} WHERE automation_id=%d AND status='PROCESSING'",
            $id
        ) );
        $campaign_id = (int) ( $execs[ $key ]['campaign_id'] ?? 0 );
        $pending_emails = $campaign_id > 0 ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}mailerpress_email_queue q
             JOIN {$wpdb->prefix}mailerpress_email_batches b ON b.id=q.batch_id
             WHERE b.campaign_id=%d AND q.status='pending'
             AND b.status IN ('pending','in_progress','scheduled')",
            $campaign_id
        ) ) : 0;
        // Do not falsify success by rewriting MailerPress email-queue records
        // to another business status. They need native provider-level review.
        $needs_review = $processing + $pending_emails;
        if ( false !== $cancelled ) { self::mark_pause( $key, $reason );
        }
        return array(
            'success' => false !== $cancelled,
            'program' => $key,
            'cancelled_waiting_jobs' => max( 0, (int) $cancelled ),
            'in_flight_jobs' => $needs_review,
            'pending_email_batches' => $pending_emails,
            'warning' => $needs_review ?
                'Some emails may already be in the sending queue. Review and stop them in Marketing.' : '',
        );
    }

    /**
     * Explicit approval only after every machine-checkable prerequisite passes.
     * External sender authentication and inbox rendering require truthful owner
     * attestations; WordPress cannot independently prove those facts.
     */
    public static function activate( string $key, array $confirmation ): array {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return array( 'success' => false, 'reason' => 'not_allowed' );
        }
        if ( ! isset( MarketingPrograms::definitions()[ $key ] ) ) {
            return array( 'success' => false, 'reason' => 'unknown_program' );
        }
        $must_confirm = array(
            'approved_email', 'tested_rendering', 'verified_sender',
        );
        foreach ( $must_confirm as $name ) {
            if ( empty( $confirmation[ $name ] ) ) {
                return array( 'success' => false, 'reason' => 'approval_incomplete', 'required' => $must_confirm );
            }
        }
        $prereqs = ActivationReadiness::marketing( $key );
        if ( ! $prereqs['ready'] || empty( $prereqs['fingerprint'] ) ) {
            return array( 'success' => false, 'reason' => 'prerequisites_missing', 'missing' => $prereqs['missing'] );
        }
        $status = MarketingPrograms::status( $key );
        if ( 'active' === $status['state'] ) {
            return array( 'success' => true, 'reason' => 'already_active', 'state' => 'active' );
        }
        $workflow = (int) $status['workflow_id'];
        $campaign = (int) $status['campaign_id'];
        global $wpdb;
        $t = $wpdb->prefix . 'mailerpress_automations';
        $current = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$t} WHERE id=%d", $workflow
        ) );
        if ( 'DRAFT' !== $current ) {
            return array( 'success' => false, 'reason' => 'workflow_not_draft' );
        }
        $approved = self::approvals();
        $approved[ $key ] = array(
            'workflow_id' => $workflow, 'campaign_id' => $campaign,
            'fingerprint' => (string) $prereqs['fingerprint'],
            'approved_by' => get_current_user_id(),
            'approved_at' => current_time( 'mysql', true ),
            'attestation' => $must_confirm,
        );
        if ( ! update_option( self::APPROVALS, $approved, false ) ) {
            return array( 'success' => false, 'reason' => 'approval_not_saved' );
        }
        // DB status is authoritative. Only the exact owner-approved workflow is
        // enabled, and another actor cannot change the state unnoticed.
        $updated = $wpdb->update( $t,
            array( 'status' => 'ENABLED', 'updated_at' => current_time( 'mysql', true ) ),
            array( 'id' => $workflow, 'status' => $current ),
            array( '%s', '%s' ), array( '%d', '%s' ) );
        if ( 1 !== (int) $updated ) {
            self::forget_approval( $key );
            return array( 'success' => false, 'reason' => 'workflow_activation_failed' );
        }
        // Check the actual committed state; revert if a plugin altered the graph.
        $after = ActivationReadiness::marketing( $key );
        if ( ! $after['ready'] || 'active' !== $after['state'] ) {
            self::pause( $key );
            return array( 'success' => false, 'reason' => 'activation_recheck_failed' );
        }
        self::forget_pause( $key );
        return array( 'success' => true, 'program' => $key, 'state' => 'active' );
    }

    /**
     * If an AI/operator changes email content or the workflow graph after
     * approval, immediately suspend the linked workflow on the next WP request.
     * Do not touch other MailerPress workflows that the owner manages directly.
     */
    public static function enforce(): void {
        $all = MarketingPrograms::executions();
        if ( ! $all ) { return;
        }
        global $wpdb;
        foreach ( $all as $key => $exec ) {
            if ( ! isset( MarketingPrograms::definitions()[ $key ] ) ) { continue;
            }
            $id = (int) ( $exec['workflow_id'] ?? 0 );
            if ( $id < 1 ) { continue;
            }
            $status = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}mailerpress_automations WHERE id=%d",
                $id
            ) );
            if ( 'ENABLED' !== $status ) { continue;
            }
            $a = self::approval( $key );
            $valid_approval = self::approved( $key, $id, (int) ( $exec['campaign_id'] ?? 0 ) ) &&
                MarketingPrograms::requested( $key );
            if ( $valid_approval ) {
                $ready = ActivationReadiness::marketing( $key );
                $valid_approval = ! empty( $ready['ready'] ) &&
                    hash_equals( (string) ( $a['fingerprint'] ?? '' ), (string) ( $ready['fingerprint'] ?? '' ) );
            }
            if ( ! $valid_approval ) { self::pause( $key, 'safety_changed' );
            }
        }
    }

    public static function handle_post(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) { wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
        }
        check_admin_referer( self::NONCE );
        $key = sanitize_key( (string) wp_unslash( $_POST['program'] ?? '' ) );
        $action = sanitize_key( (string) wp_unslash( $_POST['command'] ?? '' ) );
        $result = array( 'success' => false, 'reason' => 'unknown_action' );
        if ( 'activate' === $action ) {
            $input = isset( $_POST['approval'] ) && is_array( $_POST['approval'] )
                ? wp_unslash( $_POST['approval'] ) : array();
            $result = self::activate( $key, $input );
        } elseif ( 'pause' === $action && isset( MarketingPrograms::definitions()[ $key ] ) ) {
            $result = self::pause( $key );
        }
        $message = ! empty( $result['success'] ) ?
            ( 'pause' === $action ? ( ! empty( $result['in_flight_jobs'] ) ? 'pause_review' : 'paused' ) : 'activated' ) :
            sanitize_key( (string) ( $result['reason'] ?? $result['error'] ?? 'failed' ) );
        wp_safe_redirect( add_query_arg( array(
            'page' => 'hvacb-marketing', 'tab' => 'programs', 'activation_notice' => $message,
            'activation_program' => $key,
        ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function self_check(): array {
        $checks = array();
        $checks['approval_is_not_implied'] = ! self::approved( 'winback', 0, 0 );
        $checks['unconfigured_marketing_not_ready'] = ! ActivationReadiness::marketing( 'referrals' )['ready'] ||
            MarketingPrograms::requested( 'referrals' );
        $checks['unknown_program_rejected'] = ! ActivationReadiness::marketing( 'missing' )['valid'];
        $checks['readiness_without_customers'] = ActivationReadiness::growth( 'referral' )['zero_customers_is_valid'];
        $checks['approval_missing_is_safe'] = ! self::approved( 'fake_program', 100, 100 );
        $checks['unknown_pause_is_not_requested'] = ! self::paused( 'not_a_real_marketing_program' );

        $checks['admin_post_handler_registered'] =
            false !== has_action( 'admin_post_hvacb_marketing_activation', array( __CLASS__, 'handle_post' ) );
        $before = self::approvals();
        $complete = array( 'approved_email' => true, 'tested_rendering' => true, 'verified_sender' => true );
        $invalid = self::activate( 'does_not_exist', $complete );
        $checks['unknown_campaign_denied_without_changes'] = empty( $invalid['success'] );
        $incomplete = self::activate( 'referrals', array() );
        $checks['approval_checkbox_bypass_denied'] = empty( $incomplete['success'] );
        if ( ! MarketingPrograms::requested( 'winback' ) ) {
            $unrequested = self::activate( 'winback', $complete );
            $checks['unrequested_campaign_activation_denied'] = empty( $unrequested['success'] );
        }
        if ( ! ActivationReadiness::marketing( 'repeat_bookings' )['ready'] ) {
            $missing = self::activate( 'repeat_bookings', $complete );
            $checks['incomplete_campaign_activation_denied'] = empty( $missing['success'] );
        }
        $checks['all_negative_tests_left_approval_unchanged'] = self::approvals() === $before;

        return array( 'total' => count( $checks ), 'passed' => count( array_filter( $checks ) ), 'checks' => $checks, 'no_data_modified' => true );
    }
}
