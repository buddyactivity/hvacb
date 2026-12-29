<?php
/**
 * Group 4: immutable booking/account loyalty email design contract.
 *
 * The posted ledger, existing combined points digest and AccountMail user-meta
 * dedupe are authoritative. A MailerPress design is an introduction only.
 * This class has no sender, customer lookup, option mutation or cron.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailLoyaltyDesignContract {
    public const KINDS = array(
        'booking.points_earned' => 'points_earned',
        'account.welcome' => 'welcome',
        'account.profile_bonus' => 'profile_bonus',
    );

    public static function supports( string $key ): bool {
        return array_key_exists( $key, self::KINDS );
    }

    public static function is_account( string $key ): bool {
        return in_array( $key, array( 'account.welcome', 'account.profile_bonus' ), true );
    }

    /** The amounts and actual balance are always preserved from native output. */
    public static function fields( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        if ( self::is_account( $key ) ) {
            return array(
                'customer.name' => 'Real WordPress account display name at send time',
                'business.name' => 'Current client-site business display name',
                'business.phone' => 'Current client-site business contact number, if present',
            );
        }
        return EmailFieldMeanings::fields( $key );
    }

    public static function purpose( string $key ): string {
        switch ( $key ) {
            case 'booking.points_earned':
                return 'Actual processed positive booking points. If the existing combined digest is enabled, keep its complete event-by-event breakdown and ledger total; never send duplicate points emails.';
            case 'account.welcome':
                return 'Welcome points actually posted for a real account_created event. The existing native message owns the award and ledger balance; the user-meta claim prevents duplicate welcome mail.';
            case 'account.profile_bonus':
                return 'Profile-completion points actually posted for a real profile_completed event. The native sender owns the award and balance and claims once per user and notice.';
        }
        return 'Unreviewed loyalty event.';
    }

    public static function authoring_rules( string $key ): array {
        if ( ! self::supports( $key ) ) { return array();
        }
        $common = array(
            'Only the positive posted rewards event may trigger an email; never invent points, balances, eligibility, award timing, expiration or redemption terms.',
            'MailerPress supplies a visual introduction only. All original native points and balance information, reward links and any combined digest breakdown must remain intact in the same message.',
            'Do not add artificial points totals, example currency, promotional offers, marketing workflows or contact merge fields.',
            'The existing BookingMail or AccountMail sender retains its recipient, owner on/off setting, claims, retry policy and single wp_mail call.',
            'All designs, logos, local images, snapshots and editor links belong to the individual client WordPress site.',
            'A missing, invalid or unpublished design must fall back to the existing native message without changing rewards records or sending behavior.',
        );
        if ( $key === 'booking.points_earned' ) {
            return array_merge( array(
                'Use only verified booking text tokens; include customer.name, booking.reference and business.name.',
                'When the combined digest feature is enabled, apply the introduction after the digest has assembled its authoritative breakdown; never replace the digest table.',
                'The posted positive points_text and balance_text come from the native ledger/event. Do not interpolate any unverified amounts in the introduction.',
            ), $common );
        }
        if ( $key === 'account.welcome' ) {
            return array_merge( array(
                'Introduce a welcome reward only after account_created points were actually posted.',
                'Only customer.name and business.name are required; business.phone may be used if available. There is no booking.reference on account emails.',
            ), $common );
        }
        return array_merge( array(
            'Introduce a profile-completion reward only after the profile_completed points-posted event.',
            'Only customer.name and business.name are required; business.phone is optional. Never pretend a booking exists for this account-only event.',
        ), $common );
    }

    public static function content_issues( string $key, string $subject, string $html ): array {
        if ( ! self::supports( $key ) ) { return array( 'Unsupported loyalty event.' );
        }
        $copy = trim( wp_strip_all_tags( $subject . ' ' . $html ) );
        $issues = array();
        if ( preg_match( '/(?:₹|\$|€|£)\s*[0-9]|\b[0-9][0-9.,]*\s*(?:points?|stars?|credits?|rupees|usd|inr)\b/i', $copy ) ) {
            $issues[] = 'Do not invent reward amounts, point balances or currency amounts in visual copy.';
        }
        if ( preg_match( '/\b(?:payment\s+(?:received|failed|due)|refunded|invoice\s+paid|booking\s+confirmed|guaranteed\s+bonus|bonus\s+is\s+guaranteed|expir(?:es?|ing)\s+(?:today|tomorrow|in\s+\d+))\b/i', $copy ) ) {
            $issues[] = 'Do not promise financial state, booking confirmation, bonus eligibility or expiration.';
        }
        if ( preg_match( '/\b(?:today|tomorrow|yesterday|next\s+week)\b/i', $copy ) ) {
            $issues[] = 'Relative time assertions are not verified in loyalty introductions.';
        }
        if ( $key === 'booking.points_earned' ) {
            if ( ! preg_match( '/\b(?:points?|rewards?|loyalty|earned)\b/i', $copy ) ) {
                $issues[] = 'Booking loyalty introduction must identify the posted reward.';
            }
        } elseif ( $key === 'account.welcome' ) {
            if ( ! preg_match( '/\b(?:welcome|joined|joining)\b/i', $copy ) ) {
                $issues[] = 'Welcome points email must welcome the actual account.';
            }
        } elseif ( ! preg_match( '/\bprofile\b/i', $copy ) ) {
            $issues[] = 'Profile-completion bonus email must refer to the completed profile.';
        }
        return array_values( array_unique( $issues ) );
    }

    public static function eligible_booking( array $booking, array $facts ): bool {
        if ( (string) ( $booking['status'] ?? '' ) !== 'success'
            || ! empty( $booking['is_test'] ) || ! empty( $booking['is_enquiry'] )
            || trim( (string) ( $booking['booking_id'] ?? '' ) ) === ''
            || trim( (string) ( $facts['points_text'] ?? '' ) ) === ''
            || trim( (string) ( $facts['balance_text'] ?? '' ) ) === '' ) {
            return false;
        }
        // Positive posted amount, not a promised, zero or negative future award.
        return preg_match( '/^\s*([1-9][0-9]*)\s+\S+/u',
            (string) $facts['points_text'] ) === 1;
    }

    /** $event is supplied only by the existing AccountMail::send post-award path. */
    public static function eligible_account( string $key, $user, array $event ): bool {
        if ( ! self::is_account( $key ) || ! is_object( $user )
            || (int) ( $user->ID ?? 0 ) < 1
            || ! is_email( (string) ( $user->user_email ?? '' ) )
            || \HVACB\Booking\BookingRules::is_sentinel( (string) ( $user->user_email ?? '' ) )
            || (int) ( $event['points'] ?? 0 ) < 1 ) {
            return false;
        }
        return ( AccountEmail::TYPES[(string) ( $event['type'] ?? '' )] ?? '' ) ===
            substr( $key, strlen( 'account.' ) );
    }

    /**
     * Embed the complete, already assembled native points notice in the
     * validated MailerPress intro. Preserve the native subject, awarded
     * quantity, ledger balance, optional rewards link and digest breakdown.
     */
    public static function preserve_native( string $key, array $native, array $rendered ): ?array {
        if ( ! self::supports( $key )
            || ! is_string( $native['html'] ?? null )
            || ! is_string( $rendered['html'] ?? null )
            || ! is_string( $native['subject'] ?? null ) ) {
            return null;
        }
        if ( ! preg_match( '/<body\b[^>]*>([\s\S]*?)<\/body>/i', $native['html'], $m )
            || ! preg_match( '/<\/body>/i', $rendered['html'] ) ) {
            return null;
        }
        $record = trim( (string) $m[1] );
        if ( $record === '' || strlen( $record ) > 524288 ) { return null;
        }
        $block = '<div role="presentation" data-hvacb-native-rewards="1" '
            . 'style="margin:20px auto;padding:16px;border-top:1px solid #ddd">'
            . $record . '</div>';
        $combined = preg_replace_callback( '/<\/body>/i',
            static function () use ( $block ): string { return $block . '</body>'; },
            $rendered['html'], 1 );
        if ( ! is_string( $combined ) || strlen( $combined ) > 1048576 ) {
            return null;
        }
        return array(
            'subject' => $native['subject'],
            'html' => $combined,
        );
    }

    /** Deterministic synthetic contract tests. Does not send or touch customer data. */
    public static function smoke(): array {
        $b = array( 'status' => 'success', 'is_enquiry' => 0, 'is_test' => 0,
            'booking_id' => 'SAMPLE-BOOKING-123' );
        $facts = array( 'points_text' => '25 points', 'balance_text' => '125 points' );
        $user = (object) array( 'ID' => 42, 'user_email' => 'rewards@example.com',
            'display_name' => 'Synthetic Customer' );
        $welcome = array( 'type' => 'account_created', 'points' => 25 );
        $profile = array( 'type' => 'profile_completed', 'points' => 10 );
        $native = array( 'subject' => 'You earned 25 points for SAMPLE-BOOKING-123',
            'html' => '<html><body><p>25 points earned, 125 points balance</p>'
                . '<table><tr><td>Completion</td><td>+15</td></tr>'
                . '<tr><td>Milestone</td><td>+10</td></tr></table>'
                . '<a href="https://example.com/rewards">My rewards</a></body></html>' );
        $intro = array( 'subject' => 'Your rewards', 'html' =>
            '<html><body><h1>[[HVACB:business.name]]</h1><p>Rewards update</p></body></html>' );
        $merged = self::preserve_native( 'booking.points_earned', $native, $intro );
        $copy = static function ( string $key, string $phrase ): array {
            return self::content_issues( $key, 'Update',
                '<body>Hello [[HVACB:customer.name]]. ' . $phrase . '</body>' );
        };
        $checks = array(
            'three_reviewed_loyalty_keys' => count( self::KINDS ) === 3,
            'identity_not_editable' => ! self::supports( 'identity.verification' ),
            'payment_not_a_reward' => ! self::supports( 'booking.payment_received' ),
            'six_booking_fields_only' => count( self::fields( 'booking.points_earned' ) ) === 6,
            'three_account_fields_only' => count( self::fields( 'account.welcome' ) ) === 3
                && count( self::fields( 'account.profile_bonus' ) ) === 3,
            'account_has_no_booking_reference' => ! isset( self::fields( 'account.welcome' )['booking.reference'] ),
            'posted_positive_booking_eligible' => self::eligible_booking( $b, $facts ),
            'zero_booking_points_not_designed' => ! self::eligible_booking( $b,
                array( 'points_text' => '0 points', 'balance_text' => '125 points' ) ),
            'negative_booking_points_not_designed' => ! self::eligible_booking( $b,
                array( 'points_text' => '-5 points', 'balance_text' => '120 points' ) ),
            'enquiry_booking_not_designed' => ! self::eligible_booking(
                array_merge( $b, array( 'is_enquiry' => 1 ) ), $facts ),
            'test_booking_not_designed' => ! self::eligible_booking(
                array_merge( $b, array( 'is_test' => 1 ) ), $facts ),
            'missing_ledger_balance_falls_back' => ! self::eligible_booking( $b,
                array( 'points_text' => '25 points', 'balance_text' => '' ) ),
            'real_welcome_event_eligible' => self::eligible_account( 'account.welcome', $user, $welcome ),
            'real_profile_event_eligible' => self::eligible_account( 'account.profile_bonus', $user, $profile ),
            'wrong_event_account_rejected' => ! self::eligible_account( 'account.welcome', $user, $profile ),
            'zero_account_award_rejected' => ! self::eligible_account( 'account.welcome', $user,
                array( 'type' => 'account_created', 'points' => 0 ) ),
            'invalid_account_user_rejected' => ! self::eligible_account( 'account.welcome', null, $welcome ),
            'valid_booking_copy' => ! $copy( 'booking.points_earned', 'Your loyalty rewards have been updated.' ),
            'valid_welcome_copy' => ! $copy( 'account.welcome', 'Welcome to your rewards account.' ),
            'valid_profile_copy' => ! $copy( 'account.profile_bonus', 'Your profile rewards have been updated.' ),
            'invented_points_rejected' => !! $copy( 'account.welcome', 'Welcome. You earned 200 points.' ),
            'invented_money_rejected' => !! $copy( 'account.profile_bonus', 'Profile bonus value ₹100.' ),
            'false_bonus_promise_rejected' => !! $copy( 'account.welcome', 'Welcome, your bonus is guaranteed.' ),
            'future_expiry_claim_rejected' => !! $copy( 'booking.points_earned', 'Rewards expire tomorrow.' ),
            'native_award_and_balance_retained' => is_array( $merged )
                && str_contains( $merged['html'], '25 points earned, 125 points balance' ),
            'digest_breakdown_retained' => is_array( $merged )
                && str_contains( $merged['html'], 'Completion</td><td>+15' )
                && str_contains( $merged['html'], 'Milestone</td><td>+10' ),
            'original_rewards_link_retained' => is_array( $merged )
                && str_contains( $merged['html'], 'https://example.com/rewards' ),
            'original_native_subject_retained' => is_array( $merged )
                && $merged['subject'] === $native['subject'],
            'no_replacement_when_native_body_absent' => null === self::preserve_native(
                'booking.points_earned', array( 'subject' => 'Native', 'html' => 'not an email' ), $intro ),
        );
        $failed = array_keys( array_filter( $checks, static fn( $ok ) => ! $ok ) );
        return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
            'failed_checks' => $failed, 'checks' => $checks,
            'no_data_changed' => true, 'no_email_sent' => true, 'no_customer_records_read' => true );
    }

    public static function register_abilities(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return;
        }
        wp_register_ability( 'hvacb-release-qa/email-loyalty-contract-smoke', array(
            'label' => 'Read-only three loyalty notice contracts, digest preservation and posted-points smoke',
            'description' => 'Synthetic booking points, welcome and profile bonus contracts; no customer records, ledger writes or email.',
            'category' => 'hvacb-release-qa',
            'permission_callback' => static function (): bool {
                return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
            },
            'execute_callback' => static function ( array $input = array() ): array {
                return self::smoke();
            },
            'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
            'output_schema' => array( 'type' => 'object', 'properties' => array(
                'success' => array( 'type' => 'boolean' ), 'passed_checks' => array( 'type' => 'integer' ) ),
                'additionalProperties' => true ),
            'meta' => array( 'show_in_rest' => true,
                'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
                    'sub_group_label' => 'HVACB Release QA' ),
                'mcp' => array( 'public' => false, 'type' => 'tool' ),
                'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
            ),
        ) );
    }
}
