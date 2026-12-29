<?php
/**
 * Update-safe enquiry acknowledgement design. A site-local MailerPress draft is only
 * an editor: immutable WordPress snapshots supply the existing native BookingMail sender.
 * No data migration, hard-coded campaign IDs, customer lookup or independent send.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EmailEnquiryDesign {
    public const KEY = 'booking.enquiry_received';
    public const STATE_OPTION = 'hvacb_email_native_design_bindings_v1';
    public const SNAP_PREFIX = 'hvacb_email_native_design_snapshot_v1_';
    public const STATUS_OPTION = 'hvacb_email_enquiry_auto_status_v1';
    public const LAST_EDIT = 'hvacb_email_enquiry_auto_last_save_v1';
    public const LOCK_OPTION = 'hvacb_email_enquiry_auto_lock_v1';
    public const CRON = 'hvacb_email_enquiry_auto_worker_v1';
    private const QUIET_SECONDS = 120;

    public static function register(): void {
        add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter_booking' ), 110, 4 );
        add_action( 'updated_option', array( __CLASS__, 'on_updated_option' ), 40, 3 );
        add_action( 'added_option', array( __CLASS__, 'on_added_option' ), 40, 2 );
        add_action( self::CRON, array( __CLASS__, 'run_due' ) );
        // Reuse the already installed five-minute missed-save scan.
        add_action( EmailConfirmedAutoApproval::SCAN, array( __CLASS__, 'reconcile' ), 20 );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
    }

    public static function fields(): array {
        // Enquiries and unconfirmed requests have the same verified native facts.
        // Price, time, technician, payment and order tokens are intentionally absent.
        return EmailRequestDesign::fields();
    }

    private static function industry(): string {
        $config = BusinessConfiguration::get();
        return sanitize_key( (string) ( $config['industry'] ?? BusinessContext::type() ) );
    }

    private static function fingerprint( string $subject, string $html ): string {
        return hash( 'sha256', self::KEY . "\0" . self::industry() . "\0" . $subject . "\0" . $html );
    }

    public static function enabled_for_auto_publish(): bool {
        $policy = get_option( EmailDesignAutoApproval::OPTION, array() );
        return is_array( $policy ) && ! empty( $policy['enabled'] )
            && in_array( self::KEY, (array) ( $policy['keys'] ?? array() ), true );
    }

    public static function linked_campaign_id(): int {
        // The source of truth is the existing per-client catalogue mapping.
        $drafts = get_option( EmailCatalogueEditor::DRAFTS, array() );
        if ( ! is_array( $drafts ) || ! is_array( $drafts[self::KEY] ?? null ) ) { return 0;
        }
        $id = absint( $drafts[self::KEY]['campaign_id'] ?? 0 );
        if ( $id < 1 || $id === (int) ( EmailRequestDesign::state()['draft_campaign_id'] ?? 0 )
            || $id === (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 ) ) { return 0;
        }
        foreach ( $drafts as $key => $row ) {
            if ( $key !== self::KEY && is_array( $row ) && (int) ( $row['campaign_id'] ?? 0 ) === $id ) { return 0;
            }
        }
        return $id;
    }

    public static function state(): array {
        $all = get_option( self::STATE_OPTION, array() );
        return is_array( $all ) && is_array( $all[self::KEY] ?? null ) ? $all[self::KEY] : array();
    }

    private static function save_state( array $state ): bool {
        $all = get_option( self::STATE_OPTION, array() );
        if ( ! is_array( $all ) ) { $all = array();
        }
        $all[self::KEY] = $state;
        return update_option( self::STATE_OPTION, $all, false ) || self::state() === $state;
    }

    /** Read only the linked, isolated MailerPress draft through the audited M2 parser. */
    public static function read_draft(): ?array {
        $id = self::linked_campaign_id();
        if ( $id < 1 ) { return null;
        }
        $draft = EmailRequestDesign::read_draft( $id );
        if ( ! is_array( $draft ) ) { return null;
        }
        $draft['hash'] = self::fingerprint( $draft['subject'], $draft['html'] );
        return $draft;
    }

    /** Published content belongs to the site's own database, not any HVACB release. */
    public static function approved(): ?array {
        $state = self::state();
        $hash = (string) ( $state['approved_hash'] ?? '' );
        $option = (string) ( $state['approved_option'] ?? '' );
        if ( ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || $option !== self::SNAP_PREFIX . $hash ) { return null;
        }
        $snapshot = get_option( $option, null );
        if ( ! is_array( $snapshot ) || (int) ( $snapshot['version'] ?? 0 ) !== 1
            || (string) ( $snapshot['key'] ?? '' ) !== self::KEY
            || (string) ( $snapshot['industry'] ?? '' ) !== self::industry()
            || (string) ( $snapshot['hash'] ?? '' ) !== $hash
            || self::fingerprint( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) ) !== $hash
            || EmailRequestDesign::validate( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) ) ) { return null;
        }
        return $snapshot;
    }

    public static function filter_booking( $mail, $kind = '', $booking = array(), $vars = array() ) {
        if ( 'enquiry_received' !== $kind || ! is_array( $mail ) || ! is_array( $vars ) ) { return $mail;
        }
        try {
            $snapshot = self::approved();
            if ( ! $snapshot ) { return $mail;
            }
            // Same escaped text-node, allowlisted server-fact renderer as M2.
            $rendered = EmailRequestDesign::render( $snapshot, $vars );
            if ( is_array( $rendered ) ) {
                $mail['subject'] = $rendered['subject'];
                $mail['html'] = $rendered['html'];
            }
        } catch ( \Throwable $e ) {
            return $mail;
        }
        return $mail;
    }

    /** A pure read-only QA check: never starts a send or touches bookings. */
    public static function audit(): array {
        $id = self::linked_campaign_id();
        $issues = array();
        $draft = self::read_draft();
        if ( ! $draft ) {
            $diag = $id ? EmailRequestDesign::draft_diagnostics( $id ) : array();
            $issues = (array) ( $diag['issues'] ?? array( 'No valid site-local enquiry design is linked.' ) );
            if ( ! $issues ) { $issues[] = 'Enquiry draft was not validated.';
            }
        } else {
            $preview = EmailRequestDesign::render( $draft, EmailAuthoringContext::sample_facts() );
            if ( ! $preview ) { $issues[] = 'A verified field could not be resolved in the synthetic preview.';
            }
            if ( ! str_contains( (string) $draft['html'], '[[HVACB:business.name]]' ) ) {
                $issues[] = 'Use the dynamic business.name field rather than a fixed business name.';
            }
            // Site-only media/links; verify editor block assets against compiled HTML.
            global $wpdb;
            $raw = $wpdb->get_var( $wpdb->prepare(
                "SELECT content_html FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d LIMIT 1", $id ) );
            $editor = json_decode( (string) $raw, true );
            if ( ! is_array( $editor ) ) { $issues[] = 'Visual editor blocks are unavailable.';
            } else { $issues = array_merge( $issues, EmailDesignAutoApproval::compiled_asset_errors( $draft, $editor ) );
            }
            if ( preg_match( '/\b(?:sale|shop now|promo code|unsubscribe)\b/i',
                (string) wp_strip_all_tags( $draft['subject'] . ' ' . $draft['html'] ) ) ) {
                $issues[] = 'An enquiry acknowledgement must not include marketing calls to action.';
            }
        }
        $issues = array_values( array_unique( $issues ) );
        return array(
            'success' => true, 'key' => self::KEY, 'campaign_id' => $id,
            'ready' => ! $issues, 'issues' => $issues,
            'compiled_hash' => (string) ( $draft['hash'] ?? '' ),
            'editor_hash' => (string) ( $draft['editor_hash'] ?? '' ),
            'current_approved_hash' => (string) ( self::state()['approved_hash'] ?? '' ),
            'approved_active' => null !== self::approved(),
            'policy_enabled' => self::enabled_for_auto_publish(),
            'no_email_sent' => true, 'no_customer_records_read' => true, 'no_data_changed' => true,
        );
    }

    /** Snapshot is immutable, keyed by event, industry and content, not campaign ID. */
    private static function publish_verified( string $hash, string $editor_hash ): bool {
        if ( ! self::enabled_for_auto_publish() ) { return false;
        }
        // Repeat all semantic and asset validations immediately before publishing.
        $audit = self::audit();
        if ( ! $audit['ready'] || ! hash_equals( $hash, (string) $audit['compiled_hash'] )
            || ! hash_equals( $editor_hash, (string) $audit['editor_hash'] ) ) { return false;
        }
        $draft = self::read_draft();
        if ( ! $draft || ! hash_equals( $hash, (string) $draft['hash'] )
            || ! hash_equals( $editor_hash, (string) $draft['editor_hash'] ) ) { return false;
        }
        $repeat = self::read_draft();
        if ( ! $repeat || $repeat['hash'] !== $draft['hash'] || $repeat['editor_hash'] !== $draft['editor_hash'] ) { return false;
        }
        $state = self::state();
        $option = self::SNAP_PREFIX . $hash;
        $snapshot = array(
            'version' => 1, 'key' => self::KEY, 'industry' => self::industry(),
            'campaign_id' => (int) $draft['campaign_id'], 'editor_hash' => $editor_hash,
            'subject' => $draft['subject'], 'html' => $draft['html'], 'hash' => $hash,
            'approved_at' => current_time( 'mysql', true ), 'approved_by' => 0,
            'approved_via' => 'validated_engine_v1',
        );
        if ( ! add_option( $option, $snapshot, '', false ) ) {
            $previous = get_option( $option, null );
            if ( ! is_array( $previous ) || $previous['hash'] !== $hash
                || self::fingerprint( (string) $previous['subject'], (string) $previous['html'] ) !== $hash ) { return false;
            }
        }
        $current = get_option( $option, null );
        if ( ! is_array( $current ) || self::fingerprint( (string) ( $current['subject'] ?? '' ), (string) ( $current['html'] ?? '' ) ) !== $hash ) { return false;
        }
        $history = (array) ( $state['approved_history'] ?? array() );
        $prior = (string) ( $state['approved_hash'] ?? '' );
        if ( preg_match( '/^[a-f0-9]{64}$/D', $prior ) ) { $history[] = $prior;
        }
        $history[] = $hash;
        $state['approved_history'] = array_slice( array_values( array_unique( $history ) ), -50 );
        $state['approved_hash'] = $hash;
        $state['approved_option'] = $option;
        $state['approved_at'] = (string) $snapshot['approved_at'];
        $state['approved_by'] = 0;
        $state['approved_via'] = 'validated_engine_v1';
        return self::save_state( $state );
    }

    public static function on_updated_option( string $option, $old_value, $value ): void {
        self::watch_save( $option );
    }
    public static function on_added_option( string $option, $value ): void {
        self::watch_save( $option );
    }
    private static function watch_save( string $option ): void {
        if ( ! self::enabled_for_auto_publish() ) { return;
        }
        $id = self::linked_campaign_id();
        if ( $id < 1 || $option !== 'mailerpress_batch_' . $id . '_html' ) { return;
        }
        update_option( self::LAST_EDIT, time(), false );
        wp_clear_scheduled_hook( self::CRON );
        wp_schedule_single_event( time() + self::QUIET_SECONDS, self::CRON );
    }

    /** Catch subject-only changes without creating any MailerPress workflow send. */
    public static function reconcile(): array {
        $out = array( 'scheduled' => false, 'key' => self::KEY, 'no_email_sent' => true );
        if ( ! self::enabled_for_auto_publish() || wp_next_scheduled( self::CRON ) ) { return $out;
        }
        $audit = self::audit();
        if ( ! $audit['ready'] || $audit['compiled_hash'] === $audit['current_approved_hash'] ) { return $out;
        }
        global $wpdb;
        $id = (int) $audit['campaign_id'];
        $modified = $wpdb->get_var( $wpdb->prepare(
            "SELECT updated_at FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d LIMIT 1", $id ) );
        $at = $modified ? strtotime( (string) $modified . ' UTC' ) : 0;
        if ( $at < 1 ) { return $out;
        }
        $out['scheduled'] = (bool) wp_schedule_single_event( max( time() + 5, $at + self::QUIET_SECONDS + 5 ), self::CRON );
        return $out;
    }

    public static function run_due(): array {
        if ( ! self::enabled_for_auto_publish() ) { return array( 'success' => false, 'status' => 'policy_disabled' );
        }
        $last = (int) get_option( self::LAST_EDIT, 0 );
        if ( $last && time() - $last < self::QUIET_SECONDS ) {
            wp_schedule_single_event( $last + self::QUIET_SECONDS + 5, self::CRON );
            return array( 'success' => false, 'status' => 'editor_settling' );
        }
        if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
            $locked = (int) get_option( self::LOCK_OPTION, 0 );
            if ( $locked > time() - 300 ) { return array( 'success' => false, 'status' => 'already_running' );
            }
            delete_option( self::LOCK_OPTION );
            if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
                return array( 'success' => false, 'status' => 'lock_unavailable' );
            }
        }
        try {
            $audit = self::audit();
            $done = false;
            $status = 'blocked';
            if ( $audit['ready'] ) {
                if ( $audit['compiled_hash'] === $audit['current_approved_hash'] ) {
                    $done = true; $status = 'already_current';
                } elseif ( 'hold' === EmailRevisionPolicy::gate( self::KEY, (string) $audit['current_approved_hash'],
                    (string) $audit['compiled_hash'], (string) $audit['editor_hash'], (int) $audit['campaign_id'] ) ) {
                    $status = 'awaiting_owner_approval';
                } else {
                    $done = self::publish_verified( (string) $audit['compiled_hash'], (string) $audit['editor_hash'] );
                    $status = $done ? 'published_immutable_snapshot' : 'publish_failed';
                }
            }
            $report = array(
                'success' => $done, 'status' => $status, 'key' => self::KEY,
                'campaign_id' => (int) $audit['campaign_id'],
                'compiled_hash' => (string) $audit['compiled_hash'],
                'issues' => (array) $audit['issues'],
                'checked_at_utc' => gmdate( 'Y-m-d H:i:s' ), 'email_sent' => false,
            );
            update_option( self::STATUS_OPTION, $report, false );
            return $report;
        } catch ( \Throwable $e ) {
            return array( 'success' => false, 'status' => 'exception', 'email_sent' => false );
        } finally {
            delete_option( self::LOCK_OPTION );
        }
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-email-design/enquiry-auto-audit', array(
            'label' => 'Audit site-local enquiry design, binding and auto-publishing safety',
            'description' => 'Read-only audit of the native enquiry design mapping, validation and immutable approved revision. No booking/customer records or email sends.',
            'category' => 'hvacb-email-design',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array { return self::audit(); },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
