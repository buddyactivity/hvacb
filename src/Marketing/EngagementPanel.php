<?php
/**
 * Draws the engagement panel at the top of Marketing > Grow your business.
 *
 * Presentation only; every fact comes from EngagementNeedsYou. Split the same
 * way PointsDigestPlanner and PointsDigestRenderer are, so the data can be
 * tested and reused by an ability without dragging markup along with it.
 *
 * It is a panel on the existing Marketing page rather than a page of its own:
 * one place for an owner to manage engagement, and every row links out to the
 * screen that owns that setting. Nothing is configured here.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Marketing\EngagementNeedsYou as N;

defined( 'ABSPATH' ) || exit;

final class EngagementPanel {

    /** The coloured chip for one priority. */
    private static function chip( int $priority ): string {
        if ( N::URGENT === $priority ) {
            $text = __( 'Needs you', 'hvacb' );
            $fg   = '#B91C1C';
            $bg   = '#FEF2F2';
        } elseif ( N::SOON === $priority ) {
            $text = __( 'Half done', 'hvacb' );
            $fg   = '#B45309';
            $bg   = '#FFFBEB';
        } else {
            $text = __( 'Could switch on', 'hvacb' );
            $fg   = '#1E3A8A';
            $bg   = '#F1F5F9';
        }
        return '<span style="display:inline-block;flex:0 0 auto;font-size:12px;font-weight:600;line-height:1;'
            . 'padding:6px 10px;border-radius:999px;color:' . esc_attr( $fg ) . ';background:' . esc_attr( $bg ) . '">'
            . esc_html( $text ) . '</span>';
    }

    /** One plain on/off line for a sender HVACB runs itself. */
    private static function sender_row( string $name, bool $on, string $detail, string $controls = '' ): void {
        $fg = $on ? '#15803D' : '#64748B';
        $bg = $on ? '#ECFDF3' : '#F1F5F9';
        echo '<div style="display:flex;gap:12px;align-items:baseline;padding:10px 0;border-top:1px solid #EEF0F3">';
        echo '<span style="flex:0 0 auto;font-size:12px;font-weight:600;line-height:1;padding:5px 9px;border-radius:999px;'
            . 'color:' . esc_attr( $fg ) . ';background:' . esc_attr( $bg ) . '">'
            . esc_html( $on ? __( 'On', 'hvacb' ) : __( 'Off', 'hvacb' ) ) . '</span>';
        echo '<span style="flex:1 1 auto"><strong style="color:#0F172A">' . esc_html( $name ) . '</strong>'
            . '<br><span style="color:#64748B;font-size:13px">' . esc_html( $detail ) . '</span>'
            . $controls . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside EngagementControls::controls().
        echo '</div>';
    }

    /**
     * The "things need you" bar that sits above every tab of Customer engagement.
     *
     * Collapsible, like the approved prototype: one headline, then a row for each
     * thing with a single button. Every row links to the screen that owns the
     * setting; nothing is configured here.
     */
    public static function render_bar(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return;
        }
        $summary = N::summary();
        $notice  = EngagementControls::notice_text();
        $svg     = static function ( string $path, string $color ): string {
            return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
        };
        $warn = '<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 2.4 17.5A2 2 0 0 0 4.1 20.5h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>';
        $info = '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>';
        $tick = '<path d="m5 12 5 5 9-10"/>';
        if ( '' !== $notice ) {
            echo '<div class="hve-notice" role="note">' . $svg( $info, 'currentColor' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG markup.
                . '<span class="hve-notice__text">' . esc_html( $notice ) . '</span></div>';
        }
        $items = (array) $summary['items'];
        if ( ! $items ) {
            echo '<div class="hve-notice hve-notice--ok" role="status">' . $svg( $tick, 'currentColor' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                . '<span class="hve-notice__text">' . esc_html__( 'Every email is set up and no approvals are waiting.', 'hvacb' ) . '</span></div>';
            return;
        }
        // One line per item: what it is, and one button to the screen that owns it. Nothing is configured here.
        $line = static function ( array $item ) use ( $svg, $warn, $info ): string {
            $tone = N::URGENT === (int) $item['priority'] ? 'bad' : ( N::SOON === (int) $item['priority'] ? 'warn' : 'info' );
            $cls  = 'info' === $tone ? 'hve-notice' : 'hve-notice hve-notice--' . $tone;
            $out  = '<div class="' . $cls . '">' . ( 'info' === $tone ? $svg( $info, 'currentColor' ) : $svg( $warn, 'currentColor' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                . '<span class="hve-notice__text"><b>' . esc_html( (string) $item['title'] ) . '</b> ' . esc_html( (string) $item['detail'] ) . '</span>';
            if ( ! empty( $item['url'] ) ) {
                $out .= '<a class="hve-btn hve-btn--amber hve-btn--sm" href="' . esc_url( (string) $item['url'] ) . '">'
                    . esc_html( (string) ( $item['action'] ?? __( 'Open', 'hvacb' ) ) ) . '</a>';
            }
            return $out . '</div>';
        };
        if ( 1 === count( $items ) ) {
            echo $line( $items[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside $line().
            return;
        }
        $counts = (array) $summary['counts'];
        $tone   = ! empty( $counts['urgent'] ) ? ' hve-notice--bad' : ( ! empty( $counts['soon'] ) ? ' hve-notice--warn' : '' );
        echo '<details class="hve-attn"><summary class="hve-notice' . $tone . '">' . $svg( $warn, 'currentColor' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '<span class="hve-notice__text"><b>' . esc_html( $summary['headline'] ) . '</b></span>'
            . '<svg class="hve-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>'
            . '<div class="hve-attn__list">';
        foreach ( $items as $item ) {
            echo $line( $item ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside $line().
        }
        echo '</div></details>';
    }

    /**
     * The two emails HVACB sends by itself, with their preview, test and switch.
     * Shown inside the Customer emails tab, below the designed emails.
     */
    public static function render_senders(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return;
        }
        echo '<section id="hvacb-senders" style="max-width:1200px;margin:16px 0;background:#fff;border:1px solid #E2E8F0;border-radius:14px;'
            . 'box-shadow:0 1px 2px rgba(15,23,42,.05);padding:18px 20px">';
        $reminder = ServiceDueReminders::settings();
        $nudge    = ReviewNudges::settings();
        echo '<h2 style="margin:0 0 2px;font-size:18px;color:#0F172A">'
            . esc_html__( 'Emails we send by ourselves', 'hvacb' ) . '</h2>';
        echo '<p style="margin:0 0 6px;color:#64748B;font-size:13px">'
            . esc_html__( 'About a job the customer already had, so they need no marketing consent. Each one carries its own way for the customer to stop it.', 'hvacb' )
            . '</p>';
        self::sender_row(
            __( 'Service reminder', 'hvacb' ),
            ! empty( $reminder['enabled'] ),
            sprintf(
                /* translators: %d: number of days. */
                _n(
                    'Sent %d day before a service is due again, and never for a job more than a month overdue.',
                    'Sent %d days before a service is due again, and never for a job more than a month overdue.',
                    (int) $reminder['lead_days'],
                    'hvacb'
                ),
                (int) $reminder['lead_days']
            ),
            EngagementControls::controls( 'reminder', ! empty( $reminder['enabled'] ) )
        );
        self::sender_row(
            __( 'Review follow-up', 'hvacb' ),
            ! empty( $nudge['enabled'] ) && ReviewNudges::live(),
            sprintf(
                /* translators: 1: number of days, 2: daily cap. */
                __( 'One reminder %1$d days after a job, only to customers who never opened the first invitation, at most %2$d a day.', 'hvacb' ),
                (int) $nudge['lead_days'],
                (int) $nudge['daily_cap']
            ),
            EngagementControls::controls( 'review', ! empty( $nudge['enabled'] ) )
        );
        $opted_out = count( ServiceReminderOptOut::all() );
        if ( $opted_out > 0 ) {
            echo '<p style="margin:12px 0 0;color:#64748B;font-size:13px">';
            echo esc_html(
                sprintf(
                    /* translators: %d: number of customers. */
                    _n(
                        '%d customer has asked not to receive one of these. That choice is always honoured.',
                        '%d customers have asked not to receive one of these. That choice is always honoured.',
                        $opted_out,
                        'hvacb'
                    ),
                    $opted_out
                )
            );
            echo '</p>';
        }
        echo '</section>';
    }

    /** Both parts together, for any caller that still wants the old single panel. */
    public static function render_panel(): void {
        self::render_bar();
        self::render_senders();
    }

}
