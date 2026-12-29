<?php
/**
 * Reusable, site-local native design engine for independently audited booking events.
 * Group 3 financial designs are introductions only; canonical native records
 * must stay intact in the same email body.
 *
 * MailerPress only owns the editable draft. The existing BookingMail sender owns
 * event routing, recipient eligibility, deduplication and wp_mail.
 * Client campaign IDs, media and immutable snapshots remain in client WordPress data.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EmailNativeNonFinancialDesign {
    public const STATE_OPTION = 'hvacb_email_native_design_bindings_v1';
    public const SNAP_PREFIX = 'hvacb_email_native_design_snapshot_v1_';
    public const CRON = 'hvacb_email_nonfinancial_auto_worker_v1';
    private const LAST_EDIT_PREFIX = 'hvacb_email_nonfinancial_last_edit_v1_';
    private const STATUS_PREFIX = 'hvacb_email_nonfinancial_status_v1_';
    private const LOCK_PREFIX = 'hvacb_email_nonfinancial_lock_v1_';
    private const QUIET = 120;
    private const MAX_HTML = 524288;

    // Add new event keys only when each native event and field contract is independently verified.
    private const SUPPORTED = array(
        'booking.declined' => 'declined',
        'booking.rescheduled' => 'rescheduled',
        // Group 1 status notices: native lifecycle and owner switches stay authoritative.
        'booking.cancelled' => 'cancelled',
        'booking.completed' => 'completed',
        'booking.no_show' => 'no_show',
        // Group 2: reuse native BookingMail::sweep, no independent scheduler.
        'booking.reminder_24h' => 'reminder_24h',
        'booking.reminder_same_day' => 'reminder_same_day',
        // Group 3: strictly visual INTRO for recorded finance events;
        // preserve the original native financial record in full.
        'booking.invoice' => 'invoice',
        'booking.payment_received' => 'payment_received',
        'booking.payment_due' => 'payment_due',
        'booking.payment_failed' => 'payment_failed',
        'booking.refunded' => 'refunded',
        // Group 4: booked points and account bonuses share site-local snapshots.
        // The native ledger, optional combined digest and AccountMail user-meta
        // claim remain authoritative, outside this visual content adapter.
        'booking.points_earned' => 'points_earned',
        'account.welcome' => 'welcome',
        'account.profile_bonus' => 'profile_bonus',
        // Group 5: native PlanMail entitlement and visit messages, visual intro only.
        'plan.activated' => 'activated',
        'plan.used' => 'used',
        'plan.expiring' => 'expiring',
        'plan.expired' => 'expired',
        'plan.visit_due' => 'visit_due',
        'plan.visit_overdue' => 'visit_overdue',
        'plan.visit_offer' => 'visit_offer',
        // Group 6: loyalty notices. ExpiryReminders and RewardCardEmail stay the senders;
        // the design is a visual introduction above the unchanged native message.
        'loyalty.points_expiring' => 'points_expiring',
        'loyalty.voucher_expiring' => 'voucher_expiring',
        'loyalty.scratch_card' => 'scratch_card',
    );

    public static function supports( string $key ): bool {
        return isset( self::SUPPORTED[$key] );
    }
    public static function keys(): array {
        return array_keys( self::SUPPORTED );
    }
    public static function fields( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        // Declined: existing request facts. Rescheduled: same verified facts + actual new time
        // emitted by BookingMail::vars() in the site timezone; no money or staff promises.
        if ( EmailBookingLifecycleContract::supports( $key ) ) {
            return EmailBookingLifecycleContract::fields( $key );
        }
        if ( EmailBookingReminderContract::supports( $key ) ) {
            return EmailBookingReminderContract::fields( $key );
        }
        if ( EmailBookingFinancialContract::supports( $key ) ) {
            return EmailBookingFinancialContract::fields( $key );
        }
        if ( EmailLoyaltyDesignContract::supports( $key ) ) {
            return EmailLoyaltyDesignContract::fields( $key );
        }
        if ( EmailPlanDesignContract::supports( $key ) ) {
            return EmailPlanDesignContract::fields( $key );
        }
        if ( EmailRewardNoticeDesignContract::supports( $key ) ) {
            return EmailRewardNoticeDesignContract::fields( $key );
        }
        $fields = EmailFieldMeanings::fields( $key );
        if ( $key === 'booking.rescheduled' ) {
            $fields['booking.when'] = 'New rescheduled date/time, resolved by native BookingMail in the WordPress site timezone';
        }
        return $fields;
    }

    public static function register(): void {
        // The combined points digest replaces booking points content at priority
        // 999999. Apply its OPTIONAL visual intro only after that canonical body.
        add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter_booking_primary' ), 115, 4 );
        add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter_booking_after_digest' ), 1000001, 4 );
        // AccountMail is a different sole sender: adapt its already wrapped HTML.
        EmailAccountRewardsDesign::register();
        // Content-only adapter after PlanMail assembled real entitlement facts.
        EmailPlanDesignAdapter::register();
        EmailRewardNoticeDesignAdapter::register();
        add_action( 'updated_option', array( __CLASS__, 'option_updated' ), 45, 3 );
        add_action( 'added_option', array( __CLASS__, 'option_added' ), 45, 2 );
        add_action( self::CRON, array( __CLASS__, 'run_due' ), 10, 1 );
        add_action( EmailConfirmedAutoApproval::SCAN, array( __CLASS__, 'reconcile' ), 30 );
        add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
        // Read-only Group 1 contract checks; creates no sender, option or cron.
        add_action( 'wp_abilities_api_init', array( EmailBookingLifecycleContract::class, 'register_abilities' ), 10 );
        // Pure reminder windows/copy regression, no cron, user lookup or email.
        add_action( 'wp_abilities_api_init', array( EmailBookingReminderContract::class, 'register_abilities' ), 10 );
        // Read-only financial event tests. No invoice mail, payment or order processing.
        add_action( 'wp_abilities_api_init', array( EmailBookingFinancialContract::class, 'register_abilities' ), 10 );
        add_action( 'wp_abilities_api_init', array( EmailLoyaltyDesignContract::class, 'register_abilities' ), 10 );
        add_action( 'wp_abilities_api_init', array( EmailPlanDesignContract::class, 'register_abilities' ), 10 );
        add_action( 'wp_abilities_api_init', array( EmailRewardNoticeDesignContract::class, 'register_abilities' ), 10 );
    }

    private static function opt_suffix( string $key ): string {
        return sanitize_key( str_replace( '.', '_', $key ) );
    }
    private static function last_edit_option( string $key ): string {
        return self::LAST_EDIT_PREFIX . self::opt_suffix( $key );
    }
    private static function status_option( string $key ): string {
        return self::STATUS_PREFIX . self::opt_suffix( $key );
    }
    private static function lock_option( string $key ): string {
        return self::LOCK_PREFIX . self::opt_suffix( $key );
    }
    private static function industry(): string {
        $config = BusinessConfiguration::get();
        return sanitize_key( (string) ( $config['industry'] ?? BusinessContext::type() ) );
    }
    private static function fingerprint( string $key, string $subject, string $html ): string {
        return hash( 'sha256', $key . "\0" . self::industry() . "\0" . $subject . "\0" . $html );
    }
    public static function auto_enabled( string $key ): bool {
        if ( ! self::supports( $key ) ) { return false;
        }
        $policy = get_option( EmailDesignAutoApproval::OPTION, array() );
        return is_array( $policy ) && ! empty( $policy['enabled'] )
            && in_array( $key, (array) ( $policy['keys'] ?? array() ), true );
    }

    public static function linked_campaign_id( string $key ): int {
        if ( ! self::supports( $key ) ) { return 0;
        }
        $mapping = get_option( EmailCatalogueEditor::DRAFTS, array() );
        if ( ! is_array( $mapping ) || ! is_array( $mapping[$key] ?? null ) ) { return 0;
        }
        $id = absint( $mapping[$key]['campaign_id'] ?? 0 );
        if ( $id < 1 || $id === (int) ( EmailRequestDesign::state()['draft_campaign_id'] ?? 0 )
            || $id === (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 ) ) { return 0;
        }
        foreach ( $mapping as $other => $row ) {
            if ( $other !== $key && is_array( $row ) && $id === (int) ( $row['campaign_id'] ?? 0 ) ) {
                return 0;
            }
        }
        return $id;
    }
    public static function state( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $all = get_option( self::STATE_OPTION, array() );
        return is_array( $all ) && is_array( $all[$key] ?? null ) ? $all[$key] : array();
    }
    private static function save_state( string $key, array $state ): bool {
        $all = get_option( self::STATE_OPTION, array() );
        if ( ! is_array( $all ) ) { $all = array();
        }
        $all[$key] = $state;
        return update_option( self::STATE_OPTION, $all, false ) || self::state( $key ) === $state;
    }

    /** Only known, text-node HVACB dynamic values; never use MailerPress/contact merge fields. */
    public static function validate( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unsupported native email event.' );
        }
        $issues = array();
        if ( trim( $subject ) === '' || strlen( $subject ) > 200 || preg_match( '/[\r\n]/', $subject ) ) {
            $issues[] = 'The subject must be a single line of at most 200 bytes.';
        }
        if ( trim( $html ) === '' || strlen( $html ) > self::MAX_HTML
            || ! preg_match( '/<body\b/i', $html ) || ! preg_match( '/<\/body>/i', $html ) ) {
            $issues[] = 'A complete compiled email body of at most 512 KiB is required.';
        }
        $combined = $subject . "\n" . $html;
        if ( preg_match( '/\{\{|%%MP_|%[A-Za-z_][A-Za-z_0-9.]*%|data-merge-tag/i', $combined ) ) {
            $issues[] = 'Marketing/contact/conditional fields are not permitted.';
        }
        if ( preg_match( '/<\s*(?:script|iframe|form|object|embed|video|audio)\b|\bon[a-z]+\s*=|javascript\s*:/i', $html ) ) {
            $issues[] = 'Scripts, forms, active media and event handlers are forbidden.';
        }
        if ( preg_match( '/<[^>]*\[\[HVACB:/s', $html ) ) {
            $issues[] = 'HVACB facts may appear only in email text, not tag attributes.';
        }
        if ( preg_match_all( '/<style\b[^>]*>(.*?)<\/style>/is', $html, $styles ) ) {
            foreach ( $styles[1] as $style ) {
                if ( str_contains( $style, '[[HVACB:' ) ) { $issues[] = 'HVACB facts may not appear in CSS.';
                }
            }
        }
        $tokens = array();
        if ( preg_match_all( '/\[\[HVACB:([^\]]*)\]\]/', $combined, $matched ) ) {
            foreach ( $matched[1] as $field ) {
                if ( ! array_key_exists( $field, self::fields( $key ) ) ) {
                    $issues[] = 'Unsupported event field: ' . substr( $field, 0, 80 );
                }
                $tokens[$field] = true;
            }
        }
        if ( str_contains( $combined, '[[HVACB:' ) &&
            str_contains( (string) preg_replace( '/\[\[HVACB:[^\]]*\]\]/', '', $combined ), '[[HVACB:' ) ) {
            $issues[] = 'Incomplete HVACB dynamic field.';
        }
        $requiredFields = EmailPlanDesignContract::supports( $key )
            ? array( 'customer.name', 'business.name', 'plan.name' )
            : ( EmailLoyaltyDesignContract::is_account( $key ) || EmailRewardNoticeDesignContract::supports( $key )
                ? array( 'customer.name', 'business.name' )
                : array( 'customer.name', 'booking.reference', 'business.name' ) );
        if ( $key === 'booking.rescheduled' || EmailBookingReminderContract::supports( $key ) ) {
            $requiredFields[] = 'booking.when';
        }
        foreach ( $requiredFields as $required ) {
            if ( ! isset( $tokens[$required] ) ) {
                $issues[] = 'Required real site/customer field is missing: ' . $required;
            }
        }
        $plain = wp_strip_all_tags( $combined );
        if ( $key === 'booking.declined' ) {
            if ( ! preg_match( '/\b(?:declin(?:e|ed)|unable\s+to\s+(?:proceed|accept|fulfil|fulfill)|cannot\s+(?:proceed|accept)|could\s+not\s+(?:take|accept|proceed))\b/i', $plain ) ) {
                $issues[] = 'The message must clearly state that this request was declined or cannot proceed.';
            }
            if ( preg_match( '/\b(?:confirmed|completed|paid|refunded|charged|approved)\b/i', $plain ) ) {
                $issues[] = 'A declined request must not promise confirmation, fulfilment, payment or approval.';
            }
            if ( preg_match( '/\b(?:final|fixed)\s+(?:price|quote|quotation)\b/i', $plain ) ) {
                $issues[] = 'A declined request must not promise a final or fixed quotation.';
            }
        }
        if ( $key === 'booking.rescheduled' ) {
            if ( ! preg_match( '/\\b(?:reschedul(?:ed|ing|e)|time\\s+(?:has\\s+)?changed|new\\s+(?:requested\\s+)?time|updated\\s+(?:requested\\s+)?time)\\b/i', $plain ) ) {
                $issues[] = 'The notice must clearly explain that the requested booking time changed.';
            }
            if ( preg_match( '/\\b(?:confirmed|completed|paid|refunded|charged|approved|guaranteed|completed\\s+service)\\b/i', $plain ) ) {
                $issues[] = 'A rescheduled requested booking must not imply final confirmation, service completion or payment.';
            }
            if ( preg_match( '/\\b(?:tomorrow|today|next\\s+week|yesterday)\\b/i', $plain ) ) {
                $issues[] = 'Use the verified booking.when field rather than a relative date promise.';
            }
        }
        if ( EmailBookingLifecycleContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailBookingLifecycleContract::content_issues( $key, $subject, $html ) );
        }
        if ( EmailBookingReminderContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailBookingReminderContract::content_issues( $key, $subject, $html ) );
        }
        if ( EmailBookingFinancialContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailBookingFinancialContract::content_issues( $key, $subject, $html ) );
        }
        if ( EmailLoyaltyDesignContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailLoyaltyDesignContract::content_issues( $key, $subject, $html ) );
        }
        if ( EmailPlanDesignContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailPlanDesignContract::content_issues( $key, $subject, $html ) );
        }
        if ( EmailRewardNoticeDesignContract::supports( $key ) ) {
            $issues = array_merge( $issues,
                EmailRewardNoticeDesignContract::content_issues( $key, $subject, $html ) );
        }
        return array_values( array_unique( $issues ) );
    }

    private static function editor_errors( array $editor, string $html ): array {
        $issues = array();
        $plain = trim( (string) preg_replace( '/\s+/u', ' ',
            wp_strip_all_tags( html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
        $buttons = array();
        $walk = static function ( array $node ) use ( &$walk, &$issues, &$buttons, $plain ): void {
            $type = (string) ( $node['type'] ?? '' );
            if ( in_array( $type, array( 'text', 'heading', 'button' ), true ) ) {
                $copy = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags(
                    html_entity_decode( (string) ( $node['data']['content'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
                if ( $copy !== '' && ! str_contains( $plain, $copy ) ) {
                    $issues[] = 'Visual editor text does not match the saved compiled email.';
                }
                if ( $type === 'button' && $copy !== '' ) { $buttons[] = $copy;
                }
            }
            foreach ( (array) ( $node['children'] ?? array() ) as $child ) {
                if ( is_array( $child ) ) { $walk( $child );
                }
            }
        };
        $walk( $editor );
        $linked = array();
        if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
            $html, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $m ) {
                $url = trim( html_entity_decode( (string) $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                if ( ! preg_match( '~^(?:https://|tel:)~i', $url ) ) { continue;
                }
                $linked[] = trim( (string) preg_replace( '/\s+/u', ' ',
                    wp_strip_all_tags( html_entity_decode( (string) $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
            }
        }
        foreach ( $buttons as $button ) {
            $found = false;
            foreach ( $linked as $caption ) {
                if ( $caption !== '' && str_contains( $caption, $button ) ) {
                    $found = true; break;
                }
            }
            if ( ! $found ) { $issues[] = 'A visual editor button has no matching HTTPS link.';
            }
        }
        return array_values( array_unique( $issues ) );
    }

    private static function read_verified( string $key ): array {
        $id = self::linked_campaign_id( $key );
        if ( $id < 1 ) { return array( 'draft' => null, 'issues' => array( 'No isolated site-local draft is linked.' ) );
        }
        global $wpdb;
        $table = $wpdb->prefix . 'mailerpress_campaigns';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT campaign_id, name, campaign_type, status, automation_id, subject, content_html FROM {$table} WHERE campaign_id=%d LIMIT 1",
            $id ), ARRAY_A );
        if ( ! is_array( $row ) || $row['campaign_type'] !== 'transactional'
            || $row['status'] !== 'draft' || (int) ( $row['automation_id'] ?? 0 ) !== 0 ) {
            return array( 'draft' => null, 'issues' => array( 'A standalone, unsent transactional email draft is required.' ) );
        }
        $editor = json_decode( (string) ( $row['content_html'] ?? '' ), true );
        $html = get_option( 'mailerpress_batch_' . $id . '_html', '' );
        if ( ! is_array( $editor ) || ! $editor || ! is_string( $html ) || trim( $html ) === '' ) {
            return array( 'draft' => null, 'issues' => array( 'Saved visual blocks or compiled HTML are missing.' ) );
        }
        $subject = (string) ( $row['subject'] ?? '' );
        $issues = self::validate( $key, $subject, $html );
        $issues = array_merge( $issues, self::editor_errors( $editor, $html ) );
        $issues = array_merge( $issues, EmailDesignAutoApproval::compiled_asset_errors(
            array( 'html' => $html ), $editor ) );
        $issues = array_values( array_unique( $issues ) );
        if ( $issues ) { return array( 'draft' => null, 'issues' => $issues );
        }
        return array( 'issues' => array(), 'draft' => array(
            'campaign_id' => $id, 'subject' => $subject, 'html' => $html,
            'editor_hash' => hash( 'sha256', (string) $row['content_html'] ),
            'hash' => self::fingerprint( $key, $subject, $html ),
        ) );
    }

    public static function read_draft( string $key ): ?array {
        return self::read_verified( $key )['draft'] ?? null;
    }
    public static function approved( string $key ): ?array {
        if ( ! self::supports( $key ) ) { return null;
        }
        $state = self::state( $key );
        $hash = (string) ( $state['approved_hash'] ?? '' );
        $option = (string) ( $state['approved_option'] ?? '' );
        if ( ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || $option !== self::SNAP_PREFIX . $hash ) {
            return null;
        }
        $snapshot = get_option( $option, null );
        if ( ! is_array( $snapshot ) || (int) ( $snapshot['version'] ?? 0 ) !== 1
            || (string) ( $snapshot['key'] ?? '' ) !== $key
            || (string) ( $snapshot['industry'] ?? '' ) !== self::industry()
            || (string) ( $snapshot['hash'] ?? '' ) !== $hash
            || self::fingerprint( $key, (string) ( $snapshot['subject'] ?? '' ),
                (string) ( $snapshot['html'] ?? '' ) ) !== $hash
            || self::validate( $key, (string) ( $snapshot['subject'] ?? '' ),
                (string) ( $snapshot['html'] ?? '' ) ) ) { return null;
        }
        return $snapshot;
    }

    public static function render( string $key, array $snapshot, array $facts ): ?array {
        if ( self::validate( $key, (string) ( $snapshot['subject'] ?? '' ),
            (string) ( $snapshot['html'] ?? '' ) ) ) { return null;
        }
        $values = EmailAuthoringContext::values( $facts );
        // A plan name is verified ONLY in PlanMail's real entitlement facts.
        if ( EmailPlanDesignContract::supports( $key ) ) {
            $values['plan.name'] = (string) ( $facts['plan'] ?? '' );
        }
        $subject = (string) $snapshot['subject'];
        $html = (string) $snapshot['html'];
        preg_match_all( '/\[\[HVACB:([a-z.]+)\]\]/', $subject . "\n" . $html, $found );
        foreach ( $found[1] as $field ) {
            if ( ! array_key_exists( $field, $values ) || trim( (string) $values[$field] ) === '' ) {
                return null;
            }
        }
        $subject = preg_replace_callback( '/\[\[HVACB:([a-z.]+)\]\]/',
            static function ( array $m ) use ( $values ): string {
                return trim( wp_strip_all_tags( (string) $values[$m[1]] ) );
            }, $subject );
        $html = preg_replace_callback( '/\[\[HVACB:([a-z.]+)\]\]/',
            static function ( array $m ) use ( $values ): string {
                return esc_html( (string) $values[$m[1]] );
            }, $html );
        if ( ! is_string( $subject ) || ! is_string( $html ) || preg_match( '/[\r\n]/', $subject ) ) {
            return null;
        }
        return array( 'subject' => $subject, 'html' => $html );
    }

    public static function filter_booking_primary( $mail, $kind = '', $booking = array(), $vars = array() ) {
        if ( $kind === 'points_earned' && PointsDigestBridge::enabled() ) { return $mail;
        }
        return self::filter_booking( $mail, $kind, $booking, $vars );
    }
    public static function filter_booking_after_digest( $mail, $kind = '', $booking = array(), $vars = array() ) {
        if ( $kind !== 'points_earned' || ! PointsDigestBridge::enabled() ) { return $mail;
        }
        return self::filter_booking( $mail, $kind, $booking, $vars );
    }

    public static function filter_booking( $mail, $kind = '', $booking = array(), $vars = array() ) {
        if ( ! is_array( $mail ) || ! is_array( $vars ) ) { return $mail;
        }
        foreach ( self::SUPPORTED as $key => $nativeKind ) {
            if ( $nativeKind !== $kind ) { continue;
            }
            // Event-specific guard: do not render a decline template on a cancellation.
            if ( $key === 'booking.declined' &&
                ( ! is_array( $booking ) || (string) ( $booking['confirmation_status'] ?? '' ) !== 'declined' ) ) {
                return $mail;
            }
            if ( $key === 'booking.rescheduled' && (
                ! is_array( $booking ) || (string) ( $booking['status'] ?? '' ) !== 'success'
                || (string) ( $booking['booking_mode'] ?? '' ) !== 'scheduled'
                || ! in_array( (string) ( $booking['confirmation_status'] ?? '' ), array( 'requested', 'confirmed' ), true )
                || (string) ( $booking['fulfilment_status'] ?? '' ) !== 'not_started'
                || ! empty( $booking['is_enquiry'] )
                || empty( $booking['starts_at_utc'] )
                || false === strtotime( (string) $booking['starts_at_utc'] . ' UTC' )
                || trim( (string) ( $vars['when'] ?? '' ) ) === ''
            ) ) { return $mail;
            }
            if ( EmailBookingLifecycleContract::supports( $key ) && (
                ! is_array( $booking ) || ! EmailBookingLifecycleContract::eligible( $key, $booking )
            ) ) { return $mail;
            }
            if ( EmailBookingReminderContract::supports( $key ) && (
                ! is_array( $booking ) || ! EmailBookingReminderContract::eligible( $key, $booking )
                || trim( (string) ( $vars['when'] ?? '' ) ) === ''
            ) ) { return $mail;
            }
            if ( EmailBookingFinancialContract::supports( $key ) && (
                ! is_array( $booking ) || ! EmailBookingFinancialContract::eligible( $key, $booking, $vars )
            ) ) { return $mail;
            }
            if ( $key === 'booking.points_earned' && (
                ! is_array( $booking ) || ! EmailLoyaltyDesignContract::eligible_booking( $booking, $vars )
            ) ) { return $mail;
            }
            try {
                $snap = self::approved( $key );
                if ( ! $snap ) { return $mail;
                }
                $rendered = self::render( $key, $snap, $vars );
                if ( $rendered ) {
                    // Never let a visual design replace invoice lines/tax/receipt/balance.
                    // The canonical native content is appended intact after the intro.
                    if ( EmailBookingFinancialContract::supports( $key ) ) {
                        $rendered = EmailBookingFinancialContract::preserve_native_financial_record(
                            $mail, $rendered, $key );
                    }
                    if ( $key === 'booking.points_earned' && $rendered ) {
                        // Never remove recorded points, current ledger balance or
                        // an already-assembled combined booking digest breakdown.
                        $rendered = EmailLoyaltyDesignContract::preserve_native( $key, $mail, $rendered );
                    }
                    if ( $rendered ) {
                        $mail['subject'] = $rendered['subject'];
                        $mail['html'] = $rendered['html'];
                    }
                }
            } catch ( \Throwable $e ) {
                return $mail;
            }
            return $mail;
        }
        return $mail;
    }

    public static function audit( string $key ): array {
        $result = self::read_verified( $key );
        $draft = $result['draft'] ?? null;
        $issues = (array) ( $result['issues'] ?? array() );
        if ( is_array( $draft ) ) {
            $sample = self::render( $key, $draft, EmailAuthoringContext::sample_facts() );
            if ( ! $sample ) { $issues[] = 'Some verified fields cannot resolve in the synthetic preview.';
            }
        }
        $issues = array_values( array_unique( $issues ) );
        return array(
            'success' => self::supports( $key ),
            'key' => $key, 'campaign_id' => self::linked_campaign_id( $key ),
            'ready' => ! $issues && !! $draft, 'issues' => $issues,
            'compiled_hash' => (string) ( $draft['hash'] ?? '' ),
            'editor_hash' => (string) ( $draft['editor_hash'] ?? '' ),
            'current_approved_hash' => (string) ( self::state( $key )['approved_hash'] ?? '' ),
            'approved_active' => null !== self::approved( $key ),
            'policy_enabled' => self::auto_enabled( $key ),
            'no_email_sent' => true, 'no_customer_records_read' => true, 'no_data_changed' => true,
        );
    }

    private static function publish_verified( string $key, string $hash, string $editorHash ): bool {
        if ( ! self::auto_enabled( $key ) ) { return false;
        }
        $audit = self::audit( $key );
        if ( ! $audit['ready'] || ! hash_equals( $hash, (string) $audit['compiled_hash'] )
            || ! hash_equals( $editorHash, (string) $audit['editor_hash'] ) ) { return false;
        }
        $draft = self::read_draft( $key );
        if ( ! is_array( $draft ) || ! hash_equals( $hash, $draft['hash'] )
            || ! hash_equals( $editorHash, $draft['editor_hash'] ) ) { return false;
        }
        $again = self::read_draft( $key );
        if ( ! $again || $again['hash'] !== $draft['hash']
            || $again['editor_hash'] !== $draft['editor_hash'] ) { return false;
        }
        $option = self::SNAP_PREFIX . $hash;
        $snapshot = array(
            'version' => 1, 'key' => $key, 'industry' => self::industry(),
            'campaign_id' => $draft['campaign_id'], 'editor_hash' => $editorHash,
            'subject' => $draft['subject'], 'html' => $draft['html'], 'hash' => $hash,
            'approved_at' => current_time( 'mysql', true ), 'approved_by' => 0,
            'approved_via' => 'validated_engine_v1',
        );
        if ( ! add_option( $option, $snapshot, '', false ) ) {
            $existing = get_option( $option, null );
            if ( ! is_array( $existing )
                || (string) ( $existing['key'] ?? '' ) !== $key
                || (string) ( $existing['hash'] ?? '' ) !== $hash
                || self::fingerprint( $key, (string) ( $existing['subject'] ?? '' ),
                    (string) ( $existing['html'] ?? '' ) ) !== $hash ) { return false;
            }
        }
        $stored = get_option( $option, null );
        if ( ! is_array( $stored ) || self::fingerprint( $key,
            (string) ( $stored['subject'] ?? '' ), (string) ( $stored['html'] ?? '' ) ) !== $hash ) {
            return false;
        }
        $state = self::state( $key );
        $history = (array) ( $state['approved_history'] ?? array() );
        $previous = (string) ( $state['approved_hash'] ?? '' );
        if ( preg_match( '/^[a-f0-9]{64}$/D', $previous ) ) { $history[] = $previous;
        }
        $history[] = $hash;
        $state['approved_history'] = array_slice( array_values( array_unique( $history ) ), -50 );
        $state['approved_hash'] = $hash;
        $state['approved_option'] = $option;
        $state['approved_at'] = (string) $snapshot['approved_at'];
        $state['approved_by'] = 0;
        $state['approved_via'] = 'validated_engine_v1';
        return self::save_state( $key, $state );
    }

    public static function option_updated( string $option, $old, $value ): void {
        self::watch( $option );
    }
    public static function option_added( string $option, $value ): void {
        self::watch( $option );
    }
    private static function watch( string $option ): void {
        foreach ( self::keys() as $key ) {
            if ( ! self::auto_enabled( $key ) ) { continue;
            }
            $id = self::linked_campaign_id( $key );
            if ( $id < 1 || $option !== 'mailerpress_batch_' . $id . '_html' ) { continue;
            }
            update_option( self::last_edit_option( $key ), time(), false );
            wp_clear_scheduled_hook( self::CRON, array( $key ) );
            wp_schedule_single_event( time() + self::QUIET, self::CRON, array( $key ) );
        }
    }

    public static function reconcile(): array {
        $scheduled = array();
        global $wpdb;
        foreach ( self::keys() as $key ) {
            if ( ! self::auto_enabled( $key ) || wp_next_scheduled( self::CRON, array( $key ) ) ) { continue;
            }
            $audit = self::audit( $key );
            if ( ! $audit['ready'] || $audit['compiled_hash'] === $audit['current_approved_hash'] ) { continue;
            }
            $id = (int) $audit['campaign_id'];
            $modified = $wpdb->get_var( $wpdb->prepare(
                "SELECT updated_at FROM {$wpdb->prefix}mailerpress_campaigns WHERE campaign_id=%d LIMIT 1", $id ) );
            // MailerPress updated_at is stored in the current WordPress site's local timezone.
            // Never assume UTC: that delays an Indian client's edits by five and a half hours.
            $local = $modified ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s',
                (string) $modified, wp_timezone() ) : false;
            $when = $local ? $local->getTimestamp() : 0;
            if ( $when < 1 ) { continue;
            }
            if ( wp_schedule_single_event( max( time() + 5, $when + self::QUIET + 5 ),
                self::CRON, array( $key ) ) ) { $scheduled[] = $key;
            }
        }
        return array( 'scheduled_keys' => $scheduled, 'no_email_sent' => true );
    }

    public static function run_due( string $key = '' ): array {
        if ( ! self::auto_enabled( $key ) ) {
            return array( 'success' => false, 'status' => 'policy_disabled_or_unsupported' );
        }
        $last = (int) get_option( self::last_edit_option( $key ), 0 );
        if ( $last && time() - $last < self::QUIET ) {
            wp_schedule_single_event( $last + self::QUIET + 5, self::CRON, array( $key ) );
            return array( 'success' => false, 'status' => 'editor_settling' );
        }
        $lock = self::lock_option( $key );
        if ( ! add_option( $lock, time(), '', false ) ) {
            $locked = (int) get_option( $lock, 0 );
            if ( $locked > time() - 300 ) { return array( 'success' => false, 'status' => 'already_running' );
            }
            delete_option( $lock );
            if ( ! add_option( $lock, time(), '', false ) ) {
                return array( 'success' => false, 'status' => 'lock_unavailable' );
            }
        }
        try {
            $audit = self::audit( $key );
            $done = false; $status = 'blocked';
            if ( $audit['ready'] ) {
                if ( $audit['compiled_hash'] === $audit['current_approved_hash'] ) {
                    $done = true; $status = 'already_current';
                } elseif ( 'hold' === EmailRevisionPolicy::gate( $key, (string) $audit['current_approved_hash'],
                    (string) $audit['compiled_hash'], (string) $audit['editor_hash'], (int) $audit['campaign_id'] ) ) {
                    $status = 'awaiting_owner_approval';
                } else {
                    $done = self::publish_verified( $key,
                        (string) $audit['compiled_hash'], (string) $audit['editor_hash'] );
                    $status = $done ? 'published_immutable_snapshot' : 'publish_failed';
                }
            }
            $record = array(
                'success' => $done, 'status' => $status, 'key' => $key,
                'campaign_id' => (int) $audit['campaign_id'], 'issues' => (array) $audit['issues'],
                'compiled_hash' => (string) $audit['compiled_hash'],
                'checked_at_utc' => gmdate( 'Y-m-d H:i:s' ), 'email_sent' => false,
            );
            update_option( self::status_option( $key ), $record, false );
            return $record;
        } catch ( \Throwable $e ) {
            return array( 'success' => false, 'status' => 'exception', 'email_sent' => false );
        } finally {
            delete_option( $lock );
        }
    }

    /** Read-only negative and synthetic rendering regression for the rescheduled event. */
    public static function rescheduled_validation_smoke(): array {
        $key = 'booking.rescheduled';
        $snapshot = self::approved( $key );
        if ( ! $snapshot ) { return array( 'success' => false, 'error' => 'rescheduled_snapshot_not_yet_published' );
        }
        $subject = (string) $snapshot['subject'];
        $html = (string) $snapshot['html'];
        $checks = array();
        $checks['approved_baseline_valid'] = ! self::validate( $key, $subject, $html );
        $checks['payment_field_not_allowed'] = !! self::validate( $key, $subject,
            str_replace( '</body>', '[[HVACB:payment.total]]</body>', $html ) );
        $checks['booking_when_is_required'] = !! self::validate( $key, $subject,
            str_replace( '[[HVACB:booking.when]]', 'at the earlier appointment time', $html ) );
        $checks['customer_name_is_required'] = !! self::validate( $key, $subject,
            str_replace( '[[HVACB:customer.name]]', 'Dear customer', $html ) );
        $checks['booking_reference_is_required'] = !! self::validate( $key,
            str_replace( '[[HVACB:booking.reference]]', 'REQ', $subject ),
            str_replace( '[[HVACB:booking.reference]]', 'REQ', $html ) );
        $checks['false_confirmed_claim_is_rejected'] = !! self::validate( $key, $subject,
            str_replace( '</body>', 'Your booking is confirmed.</body>', $html ) );
        $checks['relative_tomorrow_promise_is_rejected'] = !! self::validate( $key, $subject,
            str_replace( '</body>', 'Your visit is tomorrow.</body>', $html ) );
        $checks['html_attribute_token_is_rejected'] = !! self::validate( $key, $subject,
            str_replace( '<body', '<body data-time="[[HVACB:booking.when]]"', $html ) );
        $checks['script_is_rejected'] = !! self::validate( $key, $subject,
            str_replace( '</body>', '<script>alert(1)</script></body>', $html ) );
        $checks['marketing_merge_tag_is_rejected'] = !! self::validate( $key, $subject,
            str_replace( '</body>', '{{contact.email}}</body>', $html ) );
        $facts = EmailAuthoringContext::sample_facts();
        $facts['name'] = 'Synthetic <b>Guest</b> & Co';
        $facts['when'] = 'Wed 25 Nov 2036, 9:00 am';
        $rendered = self::render( $key, $snapshot, $facts );
        $checks['synthetic_name_and_new_time_render_correctly'] = is_array( $rendered )
            && str_contains( $rendered['html'], 'Synthetic &lt;b&gt;Guest&lt;/b&gt; &amp; Co' )
            && str_contains( $rendered['html'], $facts['when'] )
            && ! str_contains( $rendered['html'], '[[HVACB:' );
        $empty = $facts; $empty['when'] = '';
        $checks['missing_new_time_reverts_to_native'] = null === self::render( $key, $snapshot, $empty );
        $native = array( 'subject' => 'Original native', 'html' => '<body>Original</body>' );
        $b = array( 'status' => 'success', 'booking_mode' => 'scheduled',
            'confirmation_status' => 'declined', 'fulfilment_status' => 'not_started',
            'starts_at_utc' => '2036-11-25 03:30:00', 'is_enquiry' => 0 );
        $checks['declined_booking_does_not_use_reschedule_design'] = $native === self::filter_booking(
            $native, 'rescheduled', $b, array( 'when' => $facts['when'] ) );
        $checks['other_notice_types_untouched'] = $native === self::filter_booking(
            $native, 'confirmed', $b, array( 'when' => $facts['when'] ) );
        $checks['immutable_snapshot_not_changed'] = $snapshot === self::approved( $key );
        $failed = array_keys( array_filter( $checks, static fn( $v ) => ! $v ) );
        return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true );
    }

    /** Synthetic negative cases must never write options, open customer records or send mail. */
    public static function validation_smoke(): array {
        $key = 'booking.declined';
        $snapshot = self::approved( $key );
        if ( ! $snapshot ) { return array( 'success' => false, 'error' => 'no_declined_immutable_snapshot' );
        }
        $subject = (string) $snapshot['subject'];
        $html = (string) $snapshot['html'];
        $checks = array();
        $checks['published_baseline_valid'] = ! self::validate( $key, $subject, $html );
        $checks['unknown_payment_field_rejected'] = !! self::validate( $key,
            $subject, str_replace( '</body>', '[[HVACB:payment.paid]]</body>', $html ) );
        $checks['dangerous_script_rejected'] = !! self::validate( $key,
            $subject, str_replace( '</body>', '<script>alert(1)</script></body>', $html ) );
        $checks['missing_customer_field_rejected'] = !! self::validate( $key,
            $subject, str_replace( '[[HVACB:customer.name]]', 'Visitor', $html ) );
        $checks['missing_reference_rejected'] = !! self::validate( $key,
            str_replace( '[[HVACB:booking.reference]]', 'REQ', $subject ),
            str_replace( '[[HVACB:booking.reference]]', 'REQ', $html ) );
        $checks['false_appointment_confirmation_rejected'] = !! self::validate( $key,
            $subject, str_replace( '</body>', 'Your booking is confirmed.</body>', $html ) );
        $checks['dynamic_html_attribute_rejected'] = !! self::validate( $key,
            $subject, str_replace( '<body', '<body data-name="[[HVACB:customer.name]]"', $html ) );
        $checks['contact_merge_tag_rejected'] = !! self::validate( $key,
            $subject, str_replace( '</body>', '{{contact.email}}</body>', $html ) );
        $checks['unsupported_key_rejected'] = !! self::validate( 'identity.verification', $subject, $html );
        $facts = EmailAuthoringContext::sample_facts();
        $facts['name'] = 'Synthetic <b>Guest</b> & Co';
        $render = self::render( $key, $snapshot, $facts );
        $checks['render_escapes_synthetic_customer'] = is_array( $render )
            && str_contains( (string) $render['html'], 'Synthetic &lt;b&gt;Guest&lt;/b&gt; &amp; Co' )
            && ! str_contains( (string) $render['html'], '<b>Guest</b>' )
            && ! str_contains( (string) $render['html'], '[[HVACB:' );
        $checks['published_snapshot_unchanged'] = $snapshot === self::approved( $key );
        $failed = array_keys( array_filter( $checks, static fn( $v ): bool => ! $v ) );
        return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-email-design/rescheduled-auto-audit', array(
            'label' => 'Audit the rescheduled-booking email design and native publishing',
            'description' => 'Read-only per-site editor binding, new-time field contract, immutable snapshot and automatic publication audit; no send.',
            'category' => 'hvacb-email-design',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::audit( 'booking.rescheduled' );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
                    'sub_group_label' => 'HVACB Email Design' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
        wp_register_ability( 'hvacb-release-qa/email-rescheduled-validator-smoke', array(
            'label' => 'Read-only rescheduled email safety, new time and rendered text validation',
            'description' => 'Synthetic invalid fields, false schedule promises, markup, missing time and safe text checks; no mail or writes.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::rescheduled_validation_smoke();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
        // Event-key audits only; drafts and native sends are never changed by inspection.
        foreach ( array_merge( EmailBookingLifecycleContract::KINDS,
            EmailBookingReminderContract::KINDS,
            EmailBookingFinancialContract::KINDS,
            EmailLoyaltyDesignContract::KINDS,
            EmailPlanDesignContract::KINDS,
            EmailRewardNoticeDesignContract::KINDS ) as $key => $kind ) {
            // Ability slugs require hyphens; stable notification keys retain underscores.
            // Standalone declined/rescheduled audits were already registered above.
            if ( in_array( $key, array( 'booking.declined', 'booking.rescheduled' ), true ) ) { continue;
            }
            $slug = str_replace( '_', '-', $kind );
            wp_register_ability( 'hvacb-email-design/' . $slug . '-auto-audit', array(
                'label' => 'Read-only native design audit: ' . $kind,
                'description' => 'Audit per-site editor binding, approved snapshot, owner publication policy and event validation. No customer data.',
                'category' => 'hvacb-email-design',
                'permission_callback' => static function (): bool {
                    return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
                },
                'execute_callback' => static function ( array $input = array() ) use ( $key ): array {
                    return self::audit( $key );
                },
                'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
                'output_schema' => array( 'type' => 'object', 'properties' => array(
                    'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
                'meta' => array( 'show_in_rest' => true,
                    'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
                        'sub_group_label' => 'HVACB Email Design' ),
                    'mcp' => array( 'public' => false, 'type' => 'tool' ),
                    'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
            ) );
        }
        wp_register_ability( 'hvacb-email-design/declined-auto-audit', array(
            'label' => 'Audit client-local declined booking email design and validated publishing',
            'description' => 'Read-only safety, editable draft binding, immutable snapshot and policy audit for booking.declined. No customer data or delivery.',
            'category' => 'hvacb-email-design',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::audit( 'booking.declined' );
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
                    'sub_group_label' => 'HVACB Email Design' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
        wp_register_ability( 'hvacb-release-qa/email-declined-validator-smoke', array(
            'label' => 'Read-only negative safety and rendering checks for declined email',
            'description' => 'Synthetic invalid field, markup, false-status and escaping checks. No customer data, email sending or writes.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::validation_smoke();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array(
                'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
