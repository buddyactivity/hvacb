<?php
/**
 * The "Promotional campaigns" tab of Customer engagement, laid out like the approved prototype:
 * a list of campaigns with an On/Off tick and a Save, and beside it the one you picked, with
 * who it goes to, what is still needed before it can go live, and the final confirmations.
 *
 * It only shows the programs that exist. Ticking a campaign is a request, not permission to
 * send: nothing goes to a customer until the three confirmations below are given, exactly as
 * before. The save and the activate/pause buttons post to the existing handlers, which keep
 * every safety check. Two retired programs stay out of the list unless they still need attention.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Admin\MarketingPage;

defined( 'ABSPATH' ) || exit;

final class CampaignsView {

    private static function url( array $a ): string {
        return add_query_arg( array_merge( array( 'page' => MarketingPage::PAGE, 'tab' => 'programs' ), $a ), admin_url( 'admin.php' ) );
    }

    /** @return array{0:string,1:string} label, tone (ok, warn, info or off) */
    private static function chip( bool $wanted, array $r ): array {
        if ( ! $wanted ) {
            return array( __( 'Off', 'hvacb' ), 'off' );
        }
        $state = (string) ( $r['state'] ?? '' );
        if ( 'active' === $state ) {
            return array( __( 'Live', 'hvacb' ), 'ok' );
        }
        if ( 'paused' === $state ) {
            return array( __( 'Paused', 'hvacb' ), 'warn' );
        }
        if ( ! empty( $r['ready'] ) ) {
            return array( __( 'Ready to go live', 'hvacb' ), 'info' );
        }
        return array( __( 'Needs setup', 'hvacb' ), 'warn' );
    }

    private static function chip_html( string $text, string $tone ): string {
        $cls = array( 'ok' => ' hve-chip--ok', 'warn' => ' hve-chip--warn', 'info' => ' hve-chip--info' );
        return '<span class="hve-chip' . ( $cls[ $tone ] ?? '' ) . '">' . esc_html( $text ) . '</span>';
    }

    private static function svg( string $inner, int $size = 18 ): string {
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
    }

    private static function notices(): string {
        $map = array(
            'activated'                  => array( true, __( 'Campaign is live. Only customers who agreed to offers and match the group will get it.', 'hvacb' ) ),
            'paused'                     => array( true, __( 'Campaign paused. Emails waiting to go out were cancelled.', 'hvacb' ) ),
            'pause_review'               => array( false, __( 'Campaign paused, but some emails were already queued. Check the sending queue now.', 'hvacb' ) ),
            'approval_incomplete'        => array( false, __( 'Please tick all three confirmations first.', 'hvacb' ) ),
            'prerequisites_missing'      => array( false, __( 'It cannot go live yet. Finish the steps under "Before it can start".', 'hvacb' ) ),
            'workflow_activation_failed' => array( false, __( 'The email could not be switched on. It has not been approved.', 'hvacb' ) ),
            'activation_recheck_failed'  => array( false, __( 'The final safety check failed, so the campaign was paused.', 'hvacb' ) ),
            'workflow_not_draft'         => array( false, __( 'The email must be saved as a draft before it can go live.', 'hvacb' ) ),
            'approval_not_saved'         => array( false, __( 'Your approval could not be saved. Nothing went live.', 'hvacb' ) ),
            'not_allowed'                => array( false, __( 'You are not allowed to do that.', 'hvacb' ) ),
            'failed'                     => array( false, __( 'That could not be completed. Check the steps below.', 'hvacb' ) ),
        );
        $out = '';
        // Good news is a toast that fades by itself; a problem stays on the page until it is fixed.
        if ( isset( $_GET['saved_programs'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            $out .= '<div role="status" class="hve-toast">' . esc_html__( 'Saved. Nothing has been sent.', 'hvacb' ) . '</div>';
        }
        $n = isset( $_GET['activation_notice'] ) ? sanitize_key( wp_unslash( $_GET['activation_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( isset( $map[ $n ] ) ) {
            $out .= $map[ $n ][0]
                ? '<div role="status" class="hve-toast">' . esc_html( $map[ $n ][1] ) . '</div>'
                : '<div role="status" class="hve-notice hve-notice--warn"><span class="hve-notice__text">' . esc_html( $map[ $n ][1] ) . '</span></div>';
        }
        return $out;
    }

    public static function render(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return;
        }
        $defs = MarketingPrograms::definitions();
        $st   = $r = $wanted = array();
        foreach ( $defs as $key => $d ) {
            $st[ $key ]     = MarketingPrograms::status( $key );
            $r[ $key ]      = ActivationReadiness::marketing( $key );
            $wanted[ $key ] = ! empty( $st[ $key ]['requested'] );
        }
        // Retired programs only appear while they still need the owner's attention.
        $shown = array();
        foreach ( $defs as $key => $d ) {
            if ( in_array( $key, EngagementNeedsYou::RETIRED, true )
                && ! in_array( (string) $st[ $key ]['state'], array( 'active', 'pause_required', 'needs_review' ), true ) ) {
                continue;
            }
            $shown[ $key ] = $d;
        }

        $pick = isset( $_GET['program'] ) ? sanitize_key( wp_unslash( $_GET['program'] ) ) : ( isset( $_GET['activation_program'] ) ? sanitize_key( wp_unslash( $_GET['activation_program'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $shown[ $pick ] ) ) {
            $pick = '';
            foreach ( $shown as $key => $d ) {
                if ( $wanted[ $key ] ) { $pick = $key; break; }
            }
            $pick = '' !== $pick ? $pick : (string) array_key_first( $shown );
        }

        // The list is grouped by colour family. A campaign the theme does not know falls in a last, quiet group.
        $grouped = array();
        foreach ( EngagementTheme::CAMPAIGN_GROUPS as $family => $keys ) {
            foreach ( $keys as $k ) {
                if ( isset( $shown[ $k ] ) ) {
                    $grouped[ $family ][ $k ] = $shown[ $k ];
                }
            }
        }
        foreach ( $shown as $k => $d ) {
            if ( ! isset( EngagementTheme::CAMPAIGNS[ $k ] ) ) {
                $grouped[ EngagementTheme::FALLBACK ][ $k ] = $d;
            }
        }
        $titles = array(
            'rose'   => __( 'Re-engage and reward', 'hvacb' ),
            'purple' => __( 'Welcome and journey', 'hvacb' ),
            'blue'   => __( 'Promote and announce', 'hvacb' ),
            'slate'  => __( 'Other', 'hvacb' ),
        );

        echo '<div class="hve-stack">';
        echo self::notices(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside notices().

        echo '<div class="hve-camps">';

        // Left: list with ticks and one Save.
        echo '<form class="hve-card hve-camplist" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
            . '<input type="hidden" name="action" value="hvacb_marketing_programs_save">';
        wp_nonce_field( MarketingPrograms::NONCE );
        echo '<div class="hve-camplist__title"><h2 class="hve-h3">' . esc_html__( 'Your campaigns', 'hvacb' ) . '</h2>'
            . '<button type="button" class="hve-i" data-hve-tip="hve-tip" aria-expanded="false" aria-label="' . esc_attr__( 'What does ticking mean?', 'hvacb' ) . '">i</button></div>'
            . '<div class="hve-tip" id="hve-tip" hidden><b>' . esc_html__( 'Ticking a campaign is a request, not permission to send.', 'hvacb' ) . '</b> '
            . esc_html__( 'A campaign only goes live after you tick the three confirmations on its page. Only customers who agreed to offers can receive it.', 'hvacb' ) . '</div>';
        foreach ( $grouped as $family => $items ) {
            echo '<div class="hve-fam-group ' . esc_attr( EngagementTheme::css( (string) $family ) ) . '"><h3 class="hve-h3">' . esc_html( $titles[ $family ] ?? $titles['slate'] ) . '</h3>';
            foreach ( $items as $key => $d ) {
                list( $text, $tone ) = self::chip( $wanted[ $key ], $r[ $key ] );
                $on = $key === $pick;
                echo '<div class="hve-camprow' . ( $on ? ' is-cur' : '' ) . '">'
                    . '<input type="checkbox" class="hve-ck" name="programs[]" value="' . esc_attr( $key ) . '" ' . checked( $wanted[ $key ], true, false )
                    . ' aria-label="' . esc_attr( sprintf( /* translators: %s: campaign name */ __( 'Turn on %s', 'hvacb' ), (string) $d['name'] ) ) . '">'
                    . '<a class="hve-camprow__name" data-hve-swap href="' . esc_url( self::url( array( 'program' => $key ) ) ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>'
                    . esc_html( (string) $d['name'] ) . '</a>'
                    . self::chip_html( $text, $tone ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in chip_html().
            }
            echo '</div>';
        }
        // Keep any hidden, still-requested program as it is, so Save never withdraws it by accident.
        foreach ( $defs as $key => $d ) {
            if ( ! isset( $shown[ $key ] ) && $wanted[ $key ] ) {
                echo '<input type="hidden" name="programs[]" value="' . esc_attr( $key ) . '">';
            }
        }
        echo '<div class="hve-camplist__save"><div><button type="submit" class="hve-btn hve-btn--save">'
            . esc_html__( 'Save', 'hvacb' ) . '</button></div>'
            . '<span class="hve-note">' . esc_html__( 'Saving does not send anything.', 'hvacb' ) . '</span></div></form>';

        // Right: the one you picked. data-hve-region is what the script swaps in without reloading.
        echo '<div class="hve-card hve-campmain" data-hve-region>';
        if ( '' === $pick ) {
            echo '<p class="hve-note">' . esc_html__( 'There are no campaigns to show.', 'hvacb' ) . '</p></div></div></div>';
            return;
        }
        $d    = $defs[ $pick ];
        $x    = $r[ $pick ];
        $fam  = EngagementTheme::for_campaign( $pick );
        $ftxt = $titles[ $fam ] ?? $titles['slate'];
        list( $text, $tone ) = self::chip( $wanted[ $pick ], $x );
        echo '<div class="hve-head ' . esc_attr( EngagementTheme::css( $fam ) ) . '"><div class="hve-head__text">'
            . '<span class="hve-chip hve-chip--fam">' . esc_html( $ftxt ) . '</span>'
            . '<h2 class="hve-h2" data-hve-focus>' . esc_html( (string) $d['name'] ) . '</h2>'
            . '<p class="hve-sub">' . esc_html( (string) $d['description'] ) . '</p></div>'
            . self::chip_html( $text, $tone ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in chip_html().

        $state = (string) $x['state'];
        if ( 'active' === $state ) {
            echo '<div class="hve-notice hve-notice--ok" role="status">' . self::svg( '<path d="m5 12 5 5 9-10"/>' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . '<span class="hve-notice__text"><b>' . esc_html__( 'Campaign is live.', 'hvacb' ) . '</b> ' . esc_html__( 'Sends automatically to customers who qualify.', 'hvacb' ) . '</span></div>';
        } elseif ( 'paused' === $state ) {
            echo '<div class="hve-notice hve-notice--warn">' . self::svg( '<rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/>' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . '<span class="hve-notice__text"><b>' . esc_html__( 'Campaign is paused.', 'hvacb' ) . '</b> ' . esc_html__( 'Nothing is being sent.', 'hvacb' ) . '</span></div>';
        } elseif ( ! $wanted[ $pick ] ) {
            echo '<div class="hve-notice">' . self::svg( '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . '<span class="hve-notice__text">' . esc_html__( 'This campaign is off. Tick it in the list and press Save if you want to set it up.', 'hvacb' ) . '</span></div>';
        }

        // Who it goes to.
        $cat = AudienceEngine::catalogue();
        echo '<div class="hve-soft hve-who"><div class="hve-strong" style="border:0;padding:0 0 4px;display:block">' . esc_html__( 'Who it goes to', 'hvacb' ) . '</div>';
        if ( ! (array) $d['audiences'] ) {
            echo '<div>' . esc_html( OneOffDates::applies( $pick )
                ? __( 'Every customer who agreed to offers.', 'hvacb' )
                : __( 'Customers who agreed to offers and are due this email.', 'hvacb' ) ) . '</div>';
        }
        $any_zero = false;
        foreach ( (array) $d['audiences'] as $a ) {
            if ( ! isset( $cat[ $a ] ) ) { continue; }
            $n = AudienceEngine::count( $cat[ $a ], true );
            echo '<div><span>' . esc_html( (string) $cat[ $a ]['title'] ) . '</span><b>'
                . ( null === $n ? '&ndash;' : ( 0 === (int) $n
                    ? esc_html__( 'No one right now', 'hvacb' )
                    : esc_html( sprintf( /* translators: %s: number of people */ _n( '%s person can get offers', '%s people can get offers', (int) $n, 'hvacb' ), number_format_i18n( $n ) ) ) ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped just above.
                . '</b></div>';
            $any_zero = $any_zero || ( null !== $n && 0 === (int) $n );
        }
        if ( $any_zero ) {
            echo '<p class="hve-note" style="margin-top:6px">' . esc_html__( 'Customers appear here once they qualify. Nothing is sent to anyone until then.', 'hvacb' ) . '</p>';
        }
        echo '<p class="hve-note" style="margin-top:8px">' . esc_html__( 'Only people who agreed to offers are counted.', 'hvacb' )
            . ' <a class="hve-link" href="' . esc_url( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'intelligence' ), admin_url( 'admin.php' ) ) ) . '">'
            . esc_html__( 'See all groups', 'hvacb' ) . '</a></p></div>';

        if ( 'occasions' === $pick ) {
            echo '<div>'; OccasionCalendar::render(); echo '</div>';
        } elseif ( OneOffDates::applies( $pick ) ) {
            OneOffDates::render_form( $pick );
        }

        if ( ! $wanted[ $pick ] ) {
            echo '</div></div></div>';
            return;
        }

        // Before it can start. A campaign that is already live has nothing left to do, so the box is not shown.
        $missing = array_values( array_filter( (array) $x['checks'], static function ( array $c ): bool { return empty( $c['ok'] ); } ) );
        $is_live = 'active' === $state;
        if ( ! $is_live ) {
            echo '<div class="hve-needs"><div class="hve-strong" style="font-weight:700;color:#0F172A">'
                . ( 'paused' === $state ? esc_html__( 'Before it can start again', 'hvacb' ) : esc_html__( 'Before it can start', 'hvacb' ) ) . '</div>';
            if ( $missing ) {
                foreach ( $missing as $c ) {
                    echo '<div class="hve-needs__item"><span aria-hidden="true" style="color:#B45309">&#9675;</span> <b>' . esc_html( (string) $c['title'] ) . '</b>'
                        . '<div class="hve-note">' . esc_html( (string) $c['help'] ) . '</div>';
                    if ( ! empty( $c['url'] ) ) {
                        echo '<a class="hve-link" href="' . esc_url( (string) $c['url'] ) . '">' . esc_html__( 'Open setup', 'hvacb' ) . '</a>';
                    }
                    echo '</div>';
                }
            } else {
                echo '<div class="hve-needs__item" style="color:#1F6B4A">&#10003; ' . esc_html__( 'Everything it needs is in place. Your final review is next.', 'hvacb' ) . '</div>';
            }
            echo '</div>';
        }

        // Live / pause / confirmations: the existing handler keeps every safety check.
        $post  = '<input type="hidden" name="action" value="hvacb_marketing_activation"><input type="hidden" name="program" value="' . esc_attr( $pick ) . '">';
        if ( 'active' === $state ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . $post . '<input type="hidden" name="command" value="pause">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
            wp_nonce_field( MarketingActivation::NONCE );
            echo '<button type="submit" class="hve-btn hve-btn--amber">' . esc_html__( 'Pause this campaign', 'hvacb' ) . '</button>'
                . '<p class="hve-note" style="margin-top:8px">' . esc_html__( 'Pausing does not affect loyalty rewards.', 'hvacb' ) . '</p></form>';
        } elseif ( ! empty( $x['ready'] ) ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . $post . '<input type="hidden" name="command" value="activate">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            wp_nonce_field( MarketingActivation::NONCE );
            echo '<fieldset style="border:0;margin:0;padding:0"><legend class="hve-strong" style="font-weight:700;font-size:14px;margin-bottom:8px;color:#0F172A">'
                . esc_html__( 'Final review before it goes live', 'hvacb' ) . '</legend>';
            foreach ( array(
                'approved_email'     => __( 'I approved the email design, wording, service claims and any reward terms.', 'hvacb' ),
                'tested_rendering'   => __( 'I looked at a test email, including on a phone.', 'hvacb' ),
                'verified_sender'    => __( 'I checked the sender, the unsubscribe link and that customers agreed to offers.', 'hvacb' ),
            ) as $k => $label ) {
                echo '<label class="hve-checkline"><input type="checkbox" class="hve-ck" required name="approval[' . esc_attr( $k ) . ']" value="1"><span>'
                    . esc_html( $label ) . '</span></label>';
            }
            echo '</fieldset><div class="hve-fam--' . esc_attr( $fam ) . '"><button type="submit" class="hve-btn hve-btn--fam" style="margin-top:6px">'
                . esc_html( 'paused' === $state ? __( 'Review and resume', 'hvacb' ) : __( 'Review and switch on', 'hvacb' ) ) . '</button></div>'
                . '<p class="hve-note" style="margin-top:8px">' . esc_html__( 'This switches on the email that was prepared, and nothing else.', 'hvacb' ) . '</p></form>';
        } else {
            echo '<div><button type="button" class="hve-btn" disabled aria-disabled="true">'
                . esc_html__( 'Review and switch on', 'hvacb' ) . '</button><p class="hve-note" style="margin-top:8px">'
                . esc_html__( 'Available once the steps above are done.', 'hvacb' ) . '</p></div>';
        }
        echo '</div></div></div>';
    }
}
