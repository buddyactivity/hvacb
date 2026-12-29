<?php
/**
 * Loyalty notices: points-expiry warning, voucher-expiry warning, scratch-card ready.
 *
 * ExpiryReminders and RewardCardEmail stay the only senders. They own the
 * schedule, the once-only claim, the recipient guard and the facts. An approved
 * MailerPress design adds a visual introduction; the complete original native
 * message (balances, dates, voucher list, link) is kept below it.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class EmailRewardNoticeDesignContract {
    public const KINDS = array(
        'loyalty.points_expiring' => 'points_expiring',
        'loyalty.voucher_expiring' => 'voucher_expiring',
        'loyalty.scratch_card' => 'scratch_card',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    /** Text only. Balances, dates, voucher names and links stay in the native record. */
    public static function fields( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        return array(
            'customer.name' => 'The customer\'s real display name from the WordPress account',
            'business.name' => 'Current client-site business display name',
            'business.phone' => 'Current client-site business phone if configured',
        );
    }

    public static function purpose( string $key ): string {
        switch ( $key ) {
            case 'loyalty.points_expiring':
                return 'The daily expiry check found a customer with a positive points balance whose points will expire after a period without points activity. Sent once per inactivity period. The native message carries the exact balance and date.';
            case 'loyalty.voucher_expiring':
                return 'One or more issued, unused reward vouchers will expire inside the owner\'s warning window. Sent once per voucher. The native message lists each voucher and its last day.';
            case 'loyalty.scratch_card':
                return 'A scratch card was really issued to the customer after a qualifying booking. The prize is never revealed in the email. The native message carries the card name, the open-by date and the link to the rewards page.';
        }
        return 'Unreviewed loyalty notice.';
    }

    public static function authoring_rules( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $common = array(
            'Only the text fields customer.name, business.name and optional business.phone may be used in the MailerPress introduction.',
            'Do not state any number of points, any money amount, any date, any voucher name or any prize. The native message below the introduction carries the real ones.',
            'Do not claim anything is guaranteed, extended, doubled or refunded.',
            'The complete native message stays below the introduction, including the link to the rewards page. Do not add your own rewards link.',
            'ExpiryReminders and RewardCardEmail remain the only senders. Do not create a MailerPress send, workflow or schedule for this email.',
            'The design is stored on this client site. It survives plugin updates; never copy identifiers from another site.',
        );
        switch ( $key ) {
            case 'loyalty.points_expiring':
                return array_merge( array( 'Say clearly that points are about to expire, not that they already expired.', 'Encourage using the points or booking a visit, without inventing a deadline.' ), $common );
            case 'loyalty.voucher_expiring':
                return array_merge( array( 'Say clearly that a reward is about to expire, not that it already expired.', 'Do not name the reward or its value; the native list does.' ), $common );
            case 'loyalty.scratch_card':
                return array_merge( array( 'Say clearly that a scratch card is waiting. Do not say what it contains or imply a win.', 'Do not call the customer a winner.' ), $common );
        }
        return $common;
    }

    /** Template semantics only; real balances, dates and links are in the native record. */
    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unsupported loyalty notice key.' );
        }
        $copy = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $subject . ' ' . $html ) ) );
        $issues = array();
        if ( preg_match( '/(?:₹|\$|€|£)\s*\d|\b\d[\d,.]*\s*(?:points?|pts|rupees|dollars|usd|inr|% off|percent)\b/i', $copy ) ) {
            $issues[] = 'Point balances, money amounts and percentages must come from the native message, not fixed visual copy.';
        }
        if ( preg_match( '/\b(?:today|tomorrow|tonight|yesterday|this week|next week|in \d+ days?)\b/i', $copy ) ) {
            $issues[] = 'Do not use relative dates. The native message shows the real date.';
        }
        if ( preg_match( '/\b(?:guaranteed|extended|extension|double(?:d)? points|refund(?:ed)?)\b/i', $copy ) ) {
            $issues[] = 'A loyalty notice must not promise guarantees, extensions, bonuses or refunds.';
        }
        $required = array(
            'loyalty.points_expiring' => '/\b(?:expir(?:e|es|ing)|about to expire|running out)\b/i',
            'loyalty.voucher_expiring' => '/\b(?:expir(?:e|es|ing)|about to expire|use (?:it|them) soon)\b/i',
            'loyalty.scratch_card' => '/\b(?:scratch(?:\s|-)?card|scratch)\b/i',
        );
        if ( ! preg_match( $required[ $key ], $copy ) ) {
            $issues[] = 'The message must accurately describe its loyalty event.';
        }
        if ( $key !== 'loyalty.scratch_card' && preg_match( '/\b(?:already expired|has expired|have expired|expired)\b/i', $copy ) ) {
            $issues[] = 'Expiring is not yet expired.';
        }
        if ( $key === 'loyalty.scratch_card' && preg_match( '/\b(?:winner|you (?:have )?won|jackpot|prize is|you will get|worth)\b/i', $copy ) ) {
            $issues[] = 'The scratch-card email never names or hints at the prize.';
        }
        if ( $key === 'loyalty.points_expiring' && preg_match( '/\b(?:deleted|lost forever|burn(?:ed|t))\b/i', $copy ) ) {
            $issues[] = 'Do not use alarming wording about the points being lost.';
        }
        return array_values( array_unique( $issues ) );
    }

    /**
     * Conservative guard; the design is used only when the native facts are complete.
     * $facts: name, business, link, points_text, date, vouchers (list of label+date), card (name).
     */
    public static function eligible( string $key, array $facts ): bool {
        if ( ! self::supports( $key )
            || trim( (string) ( $facts['name'] ?? '' ) ) === ''
            || trim( (string) ( $facts['business'] ?? '' ) ) === ''
            || ! preg_match( '~^https?://~i', (string) ( $facts['link'] ?? '' ) ) ) {
            return false;
        }
        if ( $key === 'loyalty.points_expiring' ) {
            return trim( (string) ( $facts['points_text'] ?? '' ) ) !== ''
                && trim( (string) ( $facts['date'] ?? '' ) ) !== '';
        }
        if ( $key === 'loyalty.voucher_expiring' ) {
            $list = (array) ( $facts['vouchers'] ?? array() );
            if ( ! $list ) { return false;
            }
            foreach ( $list as $v ) {
                if ( ! is_array( $v ) || trim( (string) ( $v['label'] ?? '' ) ) === ''
                    || trim( (string) ( $v['date'] ?? '' ) ) === '' ) { return false;
                }
            }
            return true;
        }
        return trim( (string) ( $facts['card'] ?? '' ) ) !== '';
    }

    /** Keep the whole native message under the visual introduction. */
    public static function preserve_native( string $key, array $original, array $rendered ): ?array {
        if ( ! self::supports( $key ) || ! is_string( $original['subject'] ?? null )
            || ! is_string( $original['html'] ?? null ) || ! is_string( $rendered['html'] ?? null ) ) {
            return null;
        }
        if ( ! preg_match( '/<body\b[^>]*>([\s\S]*?)<\/body>/i', $original['html'], $m )
            || ! preg_match( '/<\/body>/i', $rendered['html'] ) ) {
            return null;
        }
        $native = trim( (string) $m[1] );
        if ( $native === '' || strlen( $native ) > 524288 ) { return null;
        }
        $block = '<div role="presentation" data-hvacb-native-loyalty="1"'
            . ' style="margin:20px auto;padding:16px;border-top:1px solid #ddd">'
            . $native . '</div>';
        $merged = preg_replace_callback( '/<\/body>/i',
            static function () use ( $block ): string { return $block . '</body>'; },
            $rendered['html'], 1 );
        if ( ! is_string( $merged ) || strlen( $merged ) > 1048576 ) { return null;
        }
        return array( 'subject' => $original['subject'], 'html' => $merged );
    }

    /** Sample facts for the preview and the smoke test. Synthetic only. */
    public static function sample_facts( string $key ): array {
        $facts = array( 'name' => 'Sample Customer', 'business' => 'Example Services',
            'link' => 'https://example.com/rewards/' );
        if ( $key === 'loyalty.points_expiring' ) { $facts['points_text'] = '120 points'; $facts['date'] = '31 Dec 2036'; }
        if ( $key === 'loyalty.voucher_expiring' ) { $facts['vouchers'] = array( array( 'label' => 'Sample reward', 'date' => '31 Dec 2036' ) );
        }
        if ( $key === 'loyalty.scratch_card' ) { $facts['card'] = 'Thank-you card'; $facts['expires'] = '31 Dec 2036'; }
        return $facts;
    }

    /** Deterministic synthetic checks: no database, user, ledger change or email. */
    public static function smoke(): array {
        $wrapped = static function ( string $key ): array {
            $f = self::sample_facts( $key );
            $mail = $key === 'loyalty.scratch_card'
                ? RewardCardEmail::build( array( 'name' => $f['card'], 'expires' => $f['expires'] ), $f )
                : ExpiryEmail::build( $key === 'loyalty.points_expiring' ? 'points' : 'vouchers', $f );
            return array( 'subject' => $mail['subject'],
                'html' => '<html><body>' . $mail['html'] . '</body></html>' );
        };
        $intro = array( 'subject' => 'Notice', 'html' => '<html><body><p>[[HVACB:customer.name]]</p></body></html>' );
        $text = static function ( string $key, string $copy ): array {
            return self::content_issues( $key, 'Your rewards', '<html><body>' . $copy . '</body></html>' );
        };
        $p = $wrapped( 'loyalty.points_expiring' );
        $v = $wrapped( 'loyalty.voucher_expiring' );
        $s = $wrapped( 'loyalty.scratch_card' );
        $mp = self::preserve_native( 'loyalty.points_expiring', $p, $intro );
        $mv = self::preserve_native( 'loyalty.voucher_expiring', $v, $intro );
        $ms = self::preserve_native( 'loyalty.scratch_card', $s, $intro );
        $tests = array(
            'three_keys' => count( self::KINDS ) === 3,
            'three_text_fields_each' => ! array_filter( array_keys( self::KINDS ), static fn( string $k ): bool => count( self::fields( $k ) ) !== 3 ),
            'identity_not_allowed' => ! self::supports( 'identity.verification' ),
            'booking_not_allowed' => ! self::supports( 'booking.confirmed' ),
            'points_eligible' => self::eligible( 'loyalty.points_expiring', self::sample_facts( 'loyalty.points_expiring' ) ),
            'points_without_date_falls_back' => ! self::eligible( 'loyalty.points_expiring', array_merge( self::sample_facts( 'loyalty.points_expiring' ), array( 'date' => '' ) ) ),
            'points_without_link_falls_back' => ! self::eligible( 'loyalty.points_expiring', array_merge( self::sample_facts( 'loyalty.points_expiring' ), array( 'link' => '' ) ) ),
            'voucher_eligible' => self::eligible( 'loyalty.voucher_expiring', self::sample_facts( 'loyalty.voucher_expiring' ) ),
            'voucher_empty_list_falls_back' => ! self::eligible( 'loyalty.voucher_expiring', array_merge( self::sample_facts( 'loyalty.voucher_expiring' ), array( 'vouchers' => array() ) ) ),
            'scratch_eligible' => self::eligible( 'loyalty.scratch_card', self::sample_facts( 'loyalty.scratch_card' ) ),
            'scratch_without_card_falls_back' => ! self::eligible( 'loyalty.scratch_card', array_merge( self::sample_facts( 'loyalty.scratch_card' ), array( 'card' => '' ) ) ),
            'valid_points_intro' => ! $text( 'loyalty.points_expiring', 'Your points are about to expire.' ),
            'valid_voucher_intro' => ! $text( 'loyalty.voucher_expiring', 'A reward of yours is about to expire.' ),
            'valid_scratch_intro' => ! $text( 'loyalty.scratch_card', 'A scratch card is waiting for you.' ),
            'fake_points_number_rejected' => (bool) $text( 'loyalty.points_expiring', 'Your 500 points are about to expire.' ),
            'relative_date_rejected' => (bool) $text( 'loyalty.points_expiring', 'Your points expire tomorrow.' ),
            'already_expired_rejected' => (bool) $text( 'loyalty.voucher_expiring', 'Your reward has expired.' ),
            'prize_hint_rejected' => (bool) $text( 'loyalty.scratch_card', 'You won! Open your scratch card.' ),
            'guarantee_rejected' => (bool) $text( 'loyalty.points_expiring', 'Points expiring, extension guaranteed.' ),
            'wrong_event_rejected' => (bool) $text( 'loyalty.scratch_card', 'Your points are about to expire.' ),
            'native_subject_preserved' => is_array( $mp ) && $mp['subject'] === $p['subject'],
            'native_points_and_date_kept' => is_array( $mp ) && str_contains( $mp['html'], '120 points' ) && str_contains( $mp['html'], '31 Dec 2036' ),
            'native_voucher_list_kept' => is_array( $mv ) && str_contains( $mv['html'], 'Sample reward' ),
            'native_card_name_kept' => is_array( $ms ) && str_contains( $ms['html'], 'Thank-you card' ),
            'native_link_kept' => is_array( $mp ) && str_contains( $mp['html'], 'https://example.com/rewards/' ),
            'missing_body_falls_back' => null === self::preserve_native( 'loyalty.points_expiring', array( 'subject' => 'x', 'html' => 'plain' ), $intro ),
        );
        $failed = array_keys( array_filter( $tests, static fn( $pass ) => ! $pass ) );
        return array(
            'success' => ! $failed, 'passed_checks' => count( $tests ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $tests,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true,
        );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-loyalty-notice-contract-smoke', array(
            'label' => 'Read-only points-expiry, voucher-expiry and scratch-card design contract smoke',
            'description' => 'Synthetic checks that the three loyalty notices keep their native facts under a design introduction and fall back safely. No customer data, ledger change or email.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static fn(): bool => current_user_can( 'manage_options' )
                && current_user_can( 'mailerpress_manage_campaigns' ),
            'execute_callback' => static fn( array $input = array() ): array => self::smoke(),
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
            'meta' => array( 'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
        ) );
    }
}
