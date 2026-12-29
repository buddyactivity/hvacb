<?php
/**
 * Group 5: source-reviewed plan/package notification design contract.
 *
 * This class never grants/spends/renews an entitlement, reserves a slot, sends
 * email, writes a notice claim or changes the customer's plan. Only the
 * existing PlanMail/PlanService/VisitService/VisitOffers determine events.
 * MailerPress supplies an optional verified introductory visual section.
 */
namespace HVACB\Notifications;

use HVACB\Plans\PlanEmail;
use HVACB\Plans\PlanMail;
use HVACB\Plans\PlanService;

defined( 'ABSPATH' ) || exit;

final class EmailPlanDesignContract {
    public const KINDS = array(
        'plan.activated' => 'activated',
        'plan.used' => 'used',
        'plan.expiring' => 'expiring',
        'plan.expired' => 'expired',
        'plan.visit_due' => 'visit_due',
        'plan.visit_overdue' => 'visit_overdue',
        'plan.visit_offer' => 'visit_offer',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    /** All four fields are copied from the actual native PlanMail facts. */
    public static function fields( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        return array(
            'customer.name' => 'Actual entitlement customer name, as selected by PlanMail',
            'business.name' => 'Current client-site business display name',
            'business.phone' => 'Current client-site business phone if configured',
            'plan.name' => 'Actual plan name from the current entitlement rules',
        );
    }

    public static function purpose( string $key ): string {
        switch ( $key ) {
            case 'plan.activated':
                return 'An entitlement was actually granted by the plan ledger, with real granted units and any expiry from PlanMail.';
            case 'plan.used':
                return 'Real entitlement units were consumed for an actual booking. The native notice owns the linked booking and remaining balance.';
            case 'plan.expiring':
                return 'The nightly plan notice selected an active entitlement with remaining units and an approaching actual expiry. It marks once before sending.';
            case 'plan.expired':
                return 'The native plan expiry service marked an entitlement expired, after its own ledger and rollover rules. An expired plan is not automatically renewed.';
            case 'plan.visit_due':
                return 'A real unbooked plan visit entered its reminder window. The visit ledger provides the correct due date and booking window.';
            case 'plan.visit_overdue':
                return 'A real plan visit became overdue and still has not been booked. The visit ledger owns the original due date and once-only notice.';
            case 'plan.visit_offer':
                return 'The visit-offer engine actually reserved available suggestion slots with signed time-limited links and an authoritative hold duration.';
        }
        return 'Unreviewed plan event.';
    }

    public static function authoring_rules( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $common = array(
            'Only text fields customer.name, business.name, optional business.phone and plan.name are allowed in the MailerPress visual introduction.',
            'The customer plan name must come from actual entitlement rules, never a hard-coded developer-site plan or fabricated package.',
            'The introduction cannot invent grants, units remaining, visit dates, service time, expiration, renewal status, payment, discount, appointment, staff or guarantee.',
            'The complete original native plan email is preserved: exact ledger units/balance, factual dates, original home link, and any signed visit-offer URLs and time limits.',
            'Keep the existing PlanMail sender, owner email switch, PlanService capability gate, customer/sentinel guard and hvacb_plan_email provider filter. Do not add a MailerPress sender.',
            'The client local MailerPress draft, design JSON, compiled HTML, campaign ID, images and immutable snapshot survive ordinary plugin code updates; never ship development-site identifiers.',
            'Automatic validated design publication remains OFF until explicitly enabled for each client and after the activation-stage safety tests.',
        );
        switch ( $key ) {
            case 'plan.activated':
                return array_merge( array( 'Clearly say the actual plan is activated, but do not claim all units have been used or any payment is complete.' ), $common );
            case 'plan.used':
                return array_merge( array( 'Clearly say the real plan was used for a booking. The native message retains the linked public booking reference and balance.' ), $common );
            case 'plan.expiring':
                return array_merge( array( 'Clearly say the actual plan is ending soon, not already expired. Native date is authoritative; no imaginary extension.' ), $common );
            case 'plan.expired':
                return array_merge( array( 'Clearly say the plan has expired, not that a new one was already purchased or automatically renewed.' ), $common );
            case 'plan.visit_due':
                return array_merge( array( 'Invite a booking for the actual due visit without inventing specific date, technician or appointment confirmation.' ), $common );
            case 'plan.visit_overdue':
                return array_merge( array( 'Respectfully say that a scheduled plan visit is overdue but unbooked, without blaming the customer.' ), $common );
            case 'plan.visit_offer':
                return array_merge( array( 'The original signed visit-offer links and hold duration must remain intact, and must never be regenerated or represented as indefinitely guaranteed.' ), $common );
        }
        return $common;
    }

    /**
     * Template semantics only; verified remaining units, dates and signed links
     * are in the unmodified native record appended after the introduction.
     */
    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unsupported plan notification key.' );
        }
        $copy = trim( wp_strip_all_tags( $subject . ' ' . $html ) );
        $issues = array();
        if ( preg_match( '/(?:₹|\$|€|£)\s*\d|\b\d[\d,.]*\s*(?:visits?|units?|credits?|rupees|dollars|usd|inr)\b/i', $copy ) ) {
            $issues[] = 'Plan counts, prices and balances must come from native entitlement records, not fixed visual copy.';
        }
        if ( preg_match( '/\b(?:today|tomorrow|yesterday|next week|next month|guaranteed arrival|confirmed appointment|automatic renewal|automatically renewed|already paid|refunded)\b/i', $copy ) ) {
            $issues[] = 'A plan introduction must not invent relative dates, financial state, renewal, appointment or availability.';
        }
        $required = array(
            'plan.activated' => '/\b(?:activat(?:ed|ion)|now active|ready to use)\b/i',
            'plan.used' => '/\b(?:used|applied|redeemed)\b/i',
            'plan.expiring' => '/\b(?:expiring|ends soon|ending soon|about to expire)\b/i',
            'plan.expired' => '/\b(?:expired|has ended|ended)\b/i',
            'plan.visit_due' => '/\b(?:visit due|visit is due|due visit|time to book|schedule your visit)\b/i',
            'plan.visit_overdue' => '/\b(?:overdue|missed visit|visit is late)\b/i',
            'plan.visit_offer' => '/\b(?:visit offer|suggested times|choose a time|available suggestions|offered times)\b/i',
        );
        if ( ! preg_match( $required[$key], $copy ) ) {
            $issues[] = 'The message must accurately describe its native plan event.';
        }
        if ( $key === 'plan.expiring' && preg_match( '/\b(?:already expired|has expired)\b/i', $copy ) ) {
            $issues[] = 'Expiring is not yet expired.';
        }
        if ( $key === 'plan.visit_overdue' && preg_match( '/\b(?:your fault|you failed|penalty|late fee)\b/i', $copy ) ) {
            $issues[] = 'A missed plan visit does not authorize blame or penalties.';
        }
        if ( $key === 'plan.visit_offer' && preg_match( '/\b(?:held forever|guaranteed availability|unlimited time|permanent hold)\b/i', $copy ) ) {
            $issues[] = 'Visit offers are temporary signed slot holds and may expire.';
        }
        return array_values( array_unique( $issues ) );
    }

    /** Conservative event-specific guard; never broadens the existing PlanMail eligibility. */
    public static function eligible( string $key, array $e, array $facts ): bool {
        if ( ! self::supports( $key ) || (int) ( $e['id'] ?? 0 ) < 1
            || trim( (string) ( $e['customer_name'] ?? '' ) ) === ''
            || trim( (string) ( $facts['plan'] ?? '' ) ) === ''
            || trim( (string) ( $facts['business'] ?? '' ) ) === '' ) {
            return false;
        }
        $status = (string) ( $e['status'] ?? '' );
        if ( $key === 'plan.expired' ) { return $status === 'expired';
        }
        if ( $status !== 'active' ) { return false;
        }
        if ( $key === 'plan.activated' ) {
            return (int) ( $e['granted_units'] ?? 0 ) > 0
                && trim( (string) ( $facts['granted'] ?? '' ) ) !== '';
        }
        if ( $key === 'plan.used' ) {
            return trim( (string) ( $facts['booking'] ?? '' ) ) !== ''
                && trim( (string) ( $facts['left'] ?? '' ) ) !== '';
        }
        if ( $key === 'plan.expiring' ) {
            return ! empty( $e['expires_on'] )
                && trim( (string) ( $facts['ends'] ?? '' ) ) !== ''
                && trim( (string) ( $facts['left'] ?? '' ) ) !== '';
        }
        if ( in_array( $key, array( 'plan.visit_due', 'plan.visit_overdue', 'plan.visit_offer' ), true ) ) {
            if ( trim( (string) ( $facts['due'] ?? '' ) ) === ''
                || trim( (string) ( $facts['left'] ?? '' ) ) === '' ) {
                return false;
            }
            if ( $key === 'plan.visit_due' ) {
                return trim( (string) ( $facts['window_end'] ?? '' ) ) !== '';
            }
            if ( $key === 'plan.visit_overdue' ) { return true;
            }
            $slots = (array) ( $facts['slots'] ?? array() );
            if ( ! $slots || trim( (string) ( $facts['hold'] ?? '' ) ) === '' ) { return false;
            }
            foreach ( $slots as $slot ) {
                if ( ! is_array( $slot ) || ! preg_match( '~^https://~i',
                    (string) ( $slot['url'] ?? '' ) ) || trim( (string) ( $slot['label'] ?? '' ) ) === '' ) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Never remove or rewrite the plan's native account and scheduling facts.
     * In particular, signed offer URLs and their hold duration are preserved.
     */
    public static function preserve_native( string $key, array $original, array $rendered ): ?array {
        if ( ! self::supports( $key ) || ! is_string( $original['subject'] ?? null )
            || ! is_string( $original['html'] ?? null )
            || ! is_string( $rendered['html'] ?? null ) ) {
            return null;
        }
        if ( ! preg_match( '/<body\b[^>]*>([\s\S]*?)<\/body>/i', $original['html'], $m )
            || ! preg_match( '/<\/body>/i', $rendered['html'] ) ) {
            return null;
        }
        $native = trim( (string) $m[1] );
        if ( $native === '' || strlen( $native ) > 524288 ) { return null;
        }
        if ( $key === 'plan.visit_offer' &&
            ( ! str_contains( $native, 'href=' ) || ! str_contains( $native, 'admin-post.php' ) ) ) {
            return null;
        }
        $block = '<div role="presentation" data-hvacb-native-plan="1"'
            . ' style="margin:20px auto;padding:16px;border-top:1px solid #ddd">'
            . $native . '</div>';
        $merged = preg_replace_callback( '/<\/body>/i',
            static function () use ( $block ): string { return $block . '</body>'; },
            $rendered['html'], 1 );
        if ( ! is_string( $merged ) || strlen( $merged ) > 1048576 ) { return null;
        }
        return array( 'subject' => $original['subject'], 'html' => $merged );
    }

    /** Deterministic synthetic checks, no database, user, plan mutation or SMTP. */
    public static function smoke(): array {
        $e = array(
            'id' => 321, 'status' => 'active', 'customer_name' => 'Synthetic Guest',
            'granted_units' => 6, 'expires_on' => '2036-12-31',
        );
        $facts = array(
            'name' => 'Synthetic Guest', 'business' => 'Example Services',
            'plan' => 'Home Care', 'granted' => '6 visits', 'left' => '3 visits',
            'ends' => '31 Dec 2036', 'booking' => 'REQ-TEST-7',
            'due' => '20 May 2036', 'window_end' => '30 May 2036',
            'hold' => '4 hours',
            'slots' => array( array( 'label' => 'Wed 10 am',
                'url' => 'https://example.com/wp-admin/admin-post.php?action=hvacb_offer&t=SIGNED' ) ),
        );
        $wrapped = array( 'subject' => 'Your Home Care visit options',
            'html' => '<html><body><p>3 visits remaining.</p>'
                . '<p>Valid until 31 Dec 2036.</p><p>Hold is 4 hours.</p>'
                . '<a href="https://example.com/wp-admin/admin-post.php?action=hvacb_offer&t=SIGNED">'
                . 'Wed 10 am</a></body></html>' );
        $intro = array( 'subject' => 'Visit options',
            'html' => '<html><body><p>[[HVACB:customer.name]]: [[HVACB:plan.name]]</p></body></html>' );
        $merged = self::preserve_native( 'plan.visit_offer', $wrapped, $intro );
        $text = static function ( string $key, string $copy ): array {
            return self::content_issues( $key, 'Your plan update',
                '<html><body>' . $copy . '</body></html>' );
        };
        $tests = array(
            'seven_source_reviewed_keys' => count( self::KINDS ) === 7,
            'identity_not_allowed' => ! self::supports( 'identity.verification' ),
            'payment_not_a_plan' => ! self::supports( 'booking.payment_received' ),
            'four_verified_plain_text_fields_each' => ! array_filter(
                array_keys( self::KINDS ), static fn( string $key ): bool => count( self::fields( $key ) ) !== 4 ),
            'no_booking_reference_field' => ! isset( self::fields( 'plan.used' )['booking.reference'] ),
            'no_unverified_balance_field' => ! isset( self::fields( 'plan.activated' )['plan.units_remaining'] ),
            'activated_grant_eligible' => self::eligible( 'plan.activated', $e, $facts ),
            'activated_zero_units_rejected' => ! self::eligible( 'plan.activated',
                array_merge( $e, array( 'granted_units' => 0 ) ), $facts ),
            'used_real_booking_eligible' => self::eligible( 'plan.used', $e, $facts ),
            'used_no_booking_reference_falls_back' => ! self::eligible( 'plan.used', $e,
                array_merge( $facts, array( 'booking' => '' ) ) ),
            'expiring_requires_real_expiry' => self::eligible( 'plan.expiring', $e, $facts ),
            'expiring_no_date_falls_back' => ! self::eligible( 'plan.expiring',
                array_merge( $e, array( 'expires_on' => '' ) ), $facts ),
            'expired_after_real_status' => self::eligible( 'plan.expired',
                array_merge( $e, array( 'status' => 'expired' ) ), $facts ),
            'expired_before_real_status_rejected' => ! self::eligible( 'plan.expired', $e, $facts ),
            'visit_due_has_window' => self::eligible( 'plan.visit_due', $e, $facts ),
            'visit_due_without_window_falls_back' => ! self::eligible( 'plan.visit_due', $e,
                array_merge( $facts, array( 'window_end' => '' ) ) ),
            'overdue_visit_eligible' => self::eligible( 'plan.visit_overdue', $e, $facts ),
            'offer_with_signed_url_eligible' => self::eligible( 'plan.visit_offer', $e, $facts ),
            'offer_missing_slots_falls_back' => ! self::eligible( 'plan.visit_offer', $e,
                array_merge( $facts, array( 'slots' => array() ) ) ),
            'offer_untrusted_http_link_falls_back' => ! self::eligible( 'plan.visit_offer', $e,
                array_merge( $facts, array( 'slots' => array(
                    array( 'label' => 'bad', 'url' => 'http://example.com/offer' ) ) ) ) ),
            'inactive_plan_never_uses_active_visual' => ! self::eligible( 'plan.visit_due',
                array_merge( $e, array( 'status' => 'cancelled' ) ), $facts ),
            'missing_real_name_falls_back' => ! self::eligible( 'plan.activated', $e,
                array_merge( $facts, array( 'plan' => '' ) ) ),
            'valid_activated_intro' => ! $text( 'plan.activated', 'Your plan has been activated.' ),
            'valid_used_intro' => ! $text( 'plan.used', 'Your plan was used.' ),
            'valid_expiring_intro' => ! $text( 'plan.expiring', 'Your plan is ending soon.' ),
            'valid_expired_intro' => ! $text( 'plan.expired', 'Your plan has expired.' ),
            'valid_visit_due_intro' => ! $text( 'plan.visit_due', 'Time to book your plan visit.' ),
            'valid_visit_overdue_intro' => ! $text( 'plan.visit_overdue', 'Your visit is overdue.' ),
            'valid_visit_offer_intro' => ! $text( 'plan.visit_offer', 'Choose a time from your visit offer.' ),
            'fake_numeric_balance_rejected' => !! $text( 'plan.used', 'You have 999 visits left.' ),
            'fake_payment_rejected' => !! $text( 'plan.activated', 'Your plan has been activated and already paid.' ),
            'expiring_is_not_expired' => !! $text( 'plan.expiring', 'Your plan has already expired.' ),
            'blame_on_overdue_rejected' => !! $text( 'plan.visit_overdue', 'Your fault: visit overdue.' ),
            'permanent_slot_hold_claim_rejected' => !! $text( 'plan.visit_offer', 'Visit offer with a permanent hold.' ),
            'original_native_subject_preserved' => is_array( $merged )
                && $merged['subject'] === $wrapped['subject'],
            'native_unit_balance_retained' => is_array( $merged )
                && str_contains( $merged['html'], '3 visits remaining' ),
            'native_expiry_date_retained' => is_array( $merged )
                && str_contains( $merged['html'], '31 Dec 2036' ),
            'signed_offer_url_retained' => is_array( $merged )
                && str_contains( $merged['html'], 'admin-post.php?action=hvacb_offer&t=SIGNED' ),
            'native_hold_duration_retained' => is_array( $merged )
                && str_contains( $merged['html'], 'Hold is 4 hours' ),
            'missing_native_email_uses_native_fallback' => null === self::preserve_native(
                'plan.activated', array( 'subject' => 'x', 'html' => 'unwrapped' ), $intro ),
            'missing_signed_offer_link_uses_fallback' => null === self::preserve_native(
                'plan.visit_offer', array( 'subject' => 'Offer',
                    'html' => '<html><body>Suggested visits without links</body></html>' ), $intro ),
        );
        $failed = array_keys( array_filter( $tests, static fn( $pass ) => ! $pass ) );
        return array(
            'success' => ! $failed, 'passed_checks' => count( $tests ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $tests,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true,
        );
    }

    /**
     * Group 5 read-only readiness: loyalty digest toggle PLUS actual booking
     * points setting and per-site MailerPress editor must all be available.
     * Plans may be globally disabled on another client site; this site-aware
     * audit explicitly shows the owner rather than changing their settings.
     */
    public static function options_readiness(): array {
        $checks = array();
        $report = array();
        $points = BookingMail::settings();
        $report['points_earned_switch'] = (int) ( $points['points_earned'] ?? 0 );
        $report['digest_enabled'] = PointsDigestBridge::enabled();
        $report['loyalty_feature_enabled'] = \HVACB\Core\BusinessConfiguration::enabled( 'loyalty' );
        $pointLink = EmailCatalogueEditor::link_for( 'booking.points_earned' );
        $report['points_editor'] = array(
            'campaign_id' => (int) ( $pointLink['campaign_id'] ?? 0 ),
            'editor_url' => (string) ( $pointLink['editor_url'] ?? '' ),
            'editable' => ! empty( $pointLink['editable'] ),
        );
        $checks['native_points_notice_enabled'] = ! empty( $points['points_earned'] );
        $checks['combined_digest_enabled'] = $report['digest_enabled'];
        $checks['loyalty_feature_available'] = $report['loyalty_feature_enabled'];
        $checks['points_has_editable_site_owned_mailerpress_design'] =
            $report['points_editor']['campaign_id'] > 0
            && $report['points_editor']['editable']
            && str_contains( $report['points_editor']['editor_url'], 'mailerpress' );
        $report['plans_feature_enabled'] = PlanService::enabled();
        $checks['plans_feature_available'] = $report['plans_feature_enabled'];
        $settings = PlanMail::settings();
        $seen = array();
        foreach ( self::KINDS as $key => $kind ) {
            $link = EmailCatalogueEditor::link_for( $key );
            $id = (int) ( $link['campaign_id'] ?? 0 );
            $report['plan_emails'][$key] = array(
                'enabled' => ! empty( $settings['email_' . $kind] ),
                'campaign_id' => $id,
                'editable' => ! empty( $link['editable'] ),
                'editor_url' => (string) ( $link['editor_url'] ?? '' ),
            );
            $checks[$kind . '_native_switch_enabled'] = ! empty( $settings['email_' . $kind] );
            $checks[$kind . '_local_mailerpress_editor_available'] = $id > 0
                && ! isset( $seen[$id] )
                && ! empty( $link['editable'] )
                && str_contains( (string) ( $link['editor_url'] ?? '' ), 'mailerpress' );
            $seen[$id] = true;
        }
        $failed = array_keys( array_filter( $checks, static fn( $pass ) => ! $pass ) );
        return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks, 'state' => $report,
            'no_settings_changed' => true, 'no_email_sent' => true );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-rewards-plan-options-audit', array(
            'label' => 'Read-only Points Earned, combined digest and seven plan MailerPress editor availability',
            'description' => 'Reports enabled native email options, combined digest and each client-local MailerPress editor; no changes or sends.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static fn(): bool => current_user_can( 'manage_options' )
                && current_user_can( 'mailerpress_manage_campaigns' ),
            'execute_callback' => static fn( array $input = array() ): array => self::options_readiness(),
            'input_schema' => array( 'type' => 'object', 'properties' => array(),
                'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array( 'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false,
                    'idempotent' => true ) ),
        ) );
        wp_register_ability( 'hvacb-release-qa/email-plan-contract-smoke', array(
            'label' => 'Read-only seven-event plan design and native entitlement preservation smoke',
            'description' => 'Synthetic plan grant/use/expiry/visit/due/overdue/offer checks; original signed links and unit balances preserved. No customer data, payment or email.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static fn(): bool => current_user_can( 'manage_options' )
                && current_user_can( 'mailerpress_manage_campaigns' ),
            'execute_callback' => static fn( array $input = array() ): array => self::smoke(),
            'input_schema' => array( 'type' => 'object', 'properties' => array(),
                'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ),
                'passed_checks' => array( 'type' => 'integer' ) ), 'additionalProperties' => true ),
            'meta' => array( 'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false,
                    'idempotent' => true ) ),
        ) );
    }
}
