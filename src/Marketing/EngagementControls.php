<?php
/**
 * Owner controls for the two emails HVACB sends by itself: the service reminder
 * and the review follow-up.
 *
 * Each can be previewed, test-sent to the signed-in administrator only, and
 * switched on or off. Switching on needs a ticked confirmation, because it
 * starts emailing real customers. Nothing here ever emails a customer.
 *
 * These emails are deliberately NOT in EmailCatalogue: that registry is for emails
 * designed in MailerPress, and its release checks expect a design draft for each.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class EngagementControls {

    const KINDS = array( 'reminder', 'review', 'renewal' );

    /** The Customer emails list entry each kind appears under, so an action returns to the email it was about. */
    const LIST_KEY = array(
        'reminder' => 'reminder.service_due',
        'review'   => 'reminder.review_followup',
        'renewal'  => 'reminder.subscription_renewal',
    );

    public static function register(): void {
        add_action( 'admin_post_hvacb_engagement_preview', array( __CLASS__, 'handle_preview' ) );
        add_action( 'admin_post_hvacb_engagement_test', array( __CLASS__, 'handle_test' ) );
        add_action( 'admin_post_hvacb_engagement_switch', array( __CLASS__, 'handle_switch' ) );
    }

    /** Whether a switch request may go ahead. Pure, so it can be tested alone. */
    public static function switch_decision( bool $want_on, bool $confirmed ): string {
        if ( $want_on && ! $confirmed ) {
            return 'needs_confirmation';
        }
        return $want_on ? 'switch_on' : 'switch_off';
    }

    private static function kind(): string {
        $kind = isset( $_REQUEST['kind'] ) ? sanitize_key( wp_unslash( $_REQUEST['kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked by each handler.
        return in_array( $kind, self::KINDS, true ) ? $kind : '';
    }

    private static function allowed(): bool {
        return current_user_can( 'hvacb_manage_campaigns' ) && current_user_can( 'manage_options' );
    }

    /** Made-up customer and job, so a preview never touches a real customer. */
    public static function sample_booking( string $email ): array {
        return array(
            'id'             => 0,
            'customer_name'  => 'Alex Sample',
            'customer_email' => $email,
            'service_name'   => __( 'annual service', 'hvacb' ),
        );
    }

    /** @return array{subject:string,html:string}|null */
    public static function build_sample( string $kind, string $email ): ?array {
        $brand   = CampaignBuilder::brand();
        $booking = self::sample_booking( $email );
        if ( 'reminder' === $kind ) {
            $row = array(
                'due_on'  => wp_date( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ),
                'last_on' => wp_date( 'Y-m-d', time() - 358 * DAY_IN_SECONDS ),
                'name'    => (string) $booking['service_name'],
            );
            return ServiceDueEmail::build( $booking, $row, $brand );
        }
        if ( 'review' === $kind ) {
            return ReviewNudgeEmail::build( $booking, home_url( '/' ), $brand, (string) $booking['service_name'] );
        }
        if ( 'renewal' === $kind ) {
            // The real renewal reminder is a plain message. The sample uses made-up figures and wraps the same wording.
            $subject = __( 'Subscription renewal payment due soon', 'hvacb' );
            $lines   = array(
                __( 'Your recurring subscription renewal invoice #1001 has an outstanding balance of 1,250.00.', 'hvacb' ),
                sprintf( /* translators: %s: a date */ __( 'Due date: %s.', 'hvacb' ), wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) ),
                __( 'Please contact the business or use your existing payment instructions. Do not pay twice if you have already transferred funds.', 'hvacb' ),
                __( 'Payments are confirmed only after the business verifies receipt.', 'hvacb' ),
            );
            $html = '';
            foreach ( $lines as $line ) {
                $html .= '<p style="margin:0 0 12px;font-size:16px;line-height:1.55">' . esc_html( $line ) . '</p>';
            }
            return array(
                'subject' => $subject,
                'html'    => \HVACB\Notifications\TransactionalLayout::wrap( $brand, $subject, $html ),
            );
        }
        return null;
    }

    public static function handle_preview(): void {
        $kind = self::kind();
        if ( ! self::allowed() || '' === $kind ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'hvacb_engagement_preview_' . $kind );
        $user = wp_get_current_user();
        $mail = self::build_sample( $kind, (string) $user->user_email );
        if ( ! is_array( $mail ) ) {
            wp_die( esc_html__( 'There is nothing to preview.', 'hvacb' ) );
        }
        nocache_headers();
        header( 'Content-Type: text/html; charset=UTF-8' );
        echo (string) $mail['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a complete email document built from escaped parts.
        exit;
    }

    public static function handle_test(): void {
        $kind = self::kind();
        if ( ! self::allowed() || '' === $kind ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'hvacb_engagement_test_' . $kind );
        $user  = wp_get_current_user();
        $email = sanitize_email( (string) $user->user_email );
        $notice = 'test_failed';
        if ( is_email( $email ) ) {
            $mail = self::build_sample( $kind, $email );
            if ( is_array( $mail ) ) {
                $sent   = wp_mail(
                    $email,
                    '[Test] ' . (string) $mail['subject'],
                    (string) $mail['html'],
                    array( 'Content-Type: text/html; charset=UTF-8' )
                );
                $notice = $sent ? 'test_sent' : 'test_failed';
            }
        }
        self::back( $notice, $kind );
    }

    public static function handle_switch(): void {
        $kind = self::kind();
        if ( ! self::allowed() || '' === $kind ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'hvacb_engagement_switch_' . $kind );
        $want_on   = isset( $_POST['state'] ) && 'on' === sanitize_key( wp_unslash( $_POST['state'] ) );
        $confirmed = ! empty( $_POST['confirm'] );
        $decision  = self::switch_decision( $want_on, $confirmed );
        if ( 'needs_confirmation' === $decision ) {
            self::back( 'needs_confirmation', $kind );
        }
        $enabled = 'switch_on' === $decision;
        if ( 'reminder' === $kind ) {
            $now = ServiceDueReminders::settings();
            ServiceDueReminders::save( $enabled, (int) $now['lead_days'] );
        } elseif ( 'renewal' === $kind ) {
            $now = \HVACB\Notifications\NotificationSettings::get();
            $post = array(
                'subscription_reminder_days'  => (int) ( $now['subscription_reminder_days'] ?? 3 ),
                'subscription_renewal_email' => $enabled ? 1 : 0,
            );
            \HVACB\Notifications\NotificationSettings::save(
                \HVACB\Notifications\MessagesRules::merge( $now, $post, \HVACB\Notifications\MessagesRules::TAB_CUSTOMER )
            );
        } else {
            $now = ReviewNudges::settings();
            ReviewNudges::save( $enabled, (int) $now['lead_days'], (int) $now['daily_cap'] );
        }
        self::back( $enabled ? 'switched_on' : 'switched_off', $kind );
    }

    private static function back( string $notice, string $kind ): void {
        wp_safe_redirect( add_query_arg(
            array( 'page' => 'hvacb-marketing', 'tab' => 'transactional', 'email' => self::LIST_KEY[ $kind ] ?? '', 'engagement_notice' => $notice, 'engagement_kind' => $kind ),
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    /** A sentence for the notice the owner lands on after an action, or ''. */
    public static function notice_text(): string {
        $notice = isset( $_GET['engagement_notice'] ) ? sanitize_key( wp_unslash( $_GET['engagement_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $map    = array(
            'test_sent'          => __( 'A test email is on its way to your own address. No customer was emailed.', 'hvacb' ),
            'test_failed'        => __( 'The test email could not be sent. Check your email connection under Bit SMTP.', 'hvacb' ),
            'needs_confirmation' => __( 'Nothing was switched on. Tick the box first: this starts emailing real customers.', 'hvacb' ),
            'switched_on'        => __( 'Switched on. It runs once a day and respects each customer\'s own choice to stop.', 'hvacb' ),
            'switched_off'       => __( 'Switched off. Nothing more will be sent.', 'hvacb' ),
        );
        return $map[ $notice ] ?? '';
    }

    /** The small preview / test / switch controls for one email. Escaped. */
    public static function controls( string $kind, bool $on ): string {
        if ( ! self::allowed() || ! in_array( $kind, self::KINDS, true ) ) {
            return '';
        }
        $action  = admin_url( 'admin-post.php' );
        $preview = wp_nonce_url(
            add_query_arg( array( 'action' => 'hvacb_engagement_preview', 'kind' => $kind ), $action ),
            'hvacb_engagement_preview_' . $kind
        );
        $out  = '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px">';
        $out .= '<a class="button" target="_blank" rel="noopener" href="' . esc_url( $preview ) . '">'
            . esc_html__( 'Preview', 'hvacb' ) . '</a>';
        $out .= '<form method="post" action="' . esc_url( $action ) . '" style="margin:0">'
            . '<input type="hidden" name="action" value="hvacb_engagement_test">'
            . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">'
            . wp_nonce_field( 'hvacb_engagement_test_' . $kind, '_wpnonce', true, false )
            . '<button class="button" type="submit">' . esc_html__( 'Send me a test', 'hvacb' ) . '</button></form>';
        $out .= '<form method="post" action="' . esc_url( $action ) . '" style="margin:0;display:flex;gap:8px;align-items:center">'
            . '<input type="hidden" name="action" value="hvacb_engagement_switch">'
            . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">'
            . '<input type="hidden" name="state" value="' . ( $on ? 'off' : 'on' ) . '">'
            . wp_nonce_field( 'hvacb_engagement_switch_' . $kind, '_wpnonce', true, false );
        if ( ! $on ) {
            $out .= '<label style="font-size:13px;color:#475569"><input type="checkbox" name="confirm" value="1"> '
                . esc_html__( 'I understand this emails my customers', 'hvacb' ) . '</label>';
        }
        $out .= '<button class="button ' . ( $on ? '' : 'button-primary' ) . '" type="submit">'
            . esc_html( $on ? __( 'Switch off', 'hvacb' ) : __( 'Switch on', 'hvacb' ) ) . '</button></form>';
        $out .= '</div>';
        return $out;
    }
}
