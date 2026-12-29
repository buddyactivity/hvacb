<?php
/**
 * The "Customer groups" tab of Customer engagement: one table (Group / People / Can get offers),
 * the six rules behind the groups, and a way to add groups of your own.
 *
 * Counts come from the same segment evaluator that sending uses, and are cached for ten
 * minutes so opening the tab never runs eighteen queries on every visit. Nothing here sends
 * anything. The owner can change the six rules behind the groups and add groups of their own
 * (a service, a category, or an AND / OR rule set in a closed fold). Those forms post
 * to the existing SmartAudiencesPage handlers, which keep every validation and the sync. Service
 * intervals are not editable here; they stay in one place, with the services themselves.
 *
 * Presentation only: classes come from assets/css/hvacb-engagement.css. The green Refresh button
 * is the existing recount link. The customer-details sync button now appears only when the sync
 * needs attention, instead of sitting in a permanent fold.
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

use HVACB\Admin\MarketingPage;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class CustomerGroupsView {

    const CACHE = 'hvacb_groups_counts_v1';
    const TTL   = 600;

    /** @return array<string,array{0:?int,1:?int}> key => array( people, can get offers ) */
    private static function counts( array $defs, array $cfg, bool $refresh ): array {
        $sig    = md5( wp_json_encode( $cfg ) );
        $cached = get_transient( self::CACHE );
        if ( ! $refresh && is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && is_array( $cached['rows'] ?? null ) ) {
            return $cached['rows'];
        }
        $rows = array();
        foreach ( $defs as $key => $def ) {
            $rows[ $key ] = array( AudienceEngine::count( $def, false ), AudienceEngine::count( $def, true ) );
        }
        set_transient( self::CACHE, array( 'sig' => $sig, 'rows' => $rows, 'at' => time() ), self::TTL );
        return $rows;
    }

    /** When the counts were last worked out, from the same cache. 0 when unknown. */
    private static function counted_at(): int {
        $cached = get_transient( self::CACHE );
        return is_array( $cached ) ? (int) ( $cached['at'] ?? 0 ) : 0;
    }

    private static function num( ?int $n ): string {
        return null === $n ? '&ndash;' : esc_html( number_format_i18n( $n ) );
    }

    private static function svg( string $inner, int $size = 16 ): string {
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
    }

    public static function render(): void {
        if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) {
            return;
        }
        $cfg     = AudienceEngine::config();
        $defs    = AudienceEngine::catalogue( $cfg );
        $ready   = AudienceEngine::ready();
        $refresh = isset( $_GET['refresh_groups'] ) && current_user_can( 'hvacb_manage_campaigns' ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only recounts, changes nothing.
            && '1' === sanitize_text_field( wp_unslash( $_GET['refresh_groups'] ) );
        $counts  = $ready ? self::counts( $defs, $cfg, $refresh ) : array();
        $totals  = AudienceEngine::totals();
        $cur     = (string) BusinessContext::get()->getCurrency();
        $url     = static function ( array $a ): string {
            return add_query_arg( array_merge( array( 'page' => MarketingPage::PAGE, 'tab' => 'intelligence' ), $a ), admin_url( 'admin.php' ) );
        };

        $groups = array();
        foreach ( $defs as $key => $def ) {
            $groups[ (string) $def['group'] ][ $key ] = $def;
        }

        $subscribed = (int) $totals['subscribed'];
        $at         = self::counted_at();

        echo '<div class="hve-stack">';
        self::notice();
        self::sync_notice( $ready );

        if ( ! $ready ) {
            echo '<div class="hve-notice hve-notice--warn"><span class="hve-notice__text">'
                . esc_html__( 'Counts are not available because the email marketing tool is not connected yet. The groups below still show how each one is decided.', 'hvacb' ) . '</span></div>';
        }

        echo '<div class="hve-card hve-tablecard hve-fam--blue">';
        echo '<div class="hve-tablehead"><div><h2 class="hve-h2">' . esc_html__( 'Your customer groups', 'hvacb' ) . '</h2>'
            . '<p class="hve-sub">' . esc_html( sprintf(
                /* translators: %s: number of people */
                _n( '%s person has agreed to receive offers.', '%s people have agreed to receive offers.', $subscribed, 'hvacb' ),
                number_format_i18n( $subscribed )
            ) ) . ' '
            . esc_html__( 'Groups come from real bookings and visits. Anyone who did not agree is never emailed an offer.', 'hvacb' ) . '</p></div>';
        echo '<div class="hve-tablehead__side">';
        if ( $at > 0 ) {
            echo '<span class="hve-stamp">' . esc_html( sprintf(
                /* translators: %s: how long ago, e.g. "5 minutes". */
                __( 'Updated %s ago', 'hvacb' ),
                human_time_diff( $at, time() )
            ) ) . '</span>';
        }
        if ( $ready ) {
            echo '<a class="hve-btn hve-btn--green" href="' . esc_url( $url( array( 'refresh_groups' => '1' ) ) ) . '">'
                . self::svg( '<path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/>' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . esc_html__( 'Refresh', 'hvacb' ) . '</a>';
        }
        echo '</div></div>';

        echo '<div style="overflow-x:auto"><table class="hve-table">';
        echo '<thead><tr><th scope="col">' . esc_html__( 'Group', 'hvacb' ) . '</th>'
            . '<th scope="col" class="hve-num">' . esc_html__( 'People', 'hvacb' ) . '</th>'
            . '<th scope="col" class="hve-num">' . esc_html__( 'Can get offers', 'hvacb' ) . '</th></tr></thead><tbody>';
        foreach ( $groups as $title => $items ) {
            echo '<tr><th colspan="3" scope="colgroup" class="hve-band"><div class="hve-band__in"><span class="hve-ico" aria-hidden="true">'
                . self::svg( '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 3-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.3c2 .7 3.5 2.6 3.5 5.7"/>', 14 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
                . '</span>' . esc_html( $title ) . '</div></th></tr>';
            foreach ( $items as $key => $def ) {
                $row = $counts[ $key ] ?? array( null, null );
                echo '<tr><td><div class="hve-gname">' . esc_html( (string) $def['title'] ) . '</div><div class="hve-gdesc">' . esc_html( (string) $def['detail'] ) . '</div></td>'
                    . '<td class="hve-num">' . self::num( $row[0] ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in num().
                    . '<td class="hve-num"><b>' . self::num( $row[1] ) . '</b></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
        }
        echo '</tbody></table></div></div>';

        self::rules_form( $cfg, $cur );
        self::own_groups( $cfg );

        echo '</div>';
    }

    private static function nonce(): string {
        return '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( \HVACB\Admin\SmartAudiencesPage::NONCE ) ) . '">';
    }

    private static function form_open( string $action, string $class = '' ): string {
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">' . self::nonce();
    }

    private static function btn( string $label, string $mod = '', bool $disabled = false ): string {
        return '<button type="submit"' . ( $disabled ? ' disabled' : '' ) . ' class="hve-btn' . ( '' !== $mod ? ' ' . esc_attr( $mod ) : '' ) . '">' . esc_html( $label ) . '</button>';
    }

    private static function notice(): void {
        $notes = array(
            'saved'       => array( true, __( 'Saved. Your groups now use the new rules.', 'hvacb' ) ),
            'added'       => array( true, __( 'Your group was added.', 'hvacb' ) ),
            'removed'     => array( true, __( 'Group removed from this list. Any copy already saved in your email tool is kept.', 'hvacb' ) ),
            'refreshed'   => array( true, __( 'Customer details were refreshed. Any that did not fit were queued.', 'hvacb' ) ),
            'unavailable' => array( false, __( 'Switch on customer sync first, then refresh.', 'hvacb' ) ),
            'invalid'     => array( false, __( 'Please check the choices and values. Nothing was added.', 'hvacb' ) ),
            'sync_failed' => array( false, __( 'Saved, but the email tool could not take every group. Use "Sync customer details" above to try again.', 'hvacb' ) ),
        );
        $n = isset( $_GET['audience_note'] ) ? sanitize_key( wp_unslash( $_GET['audience_note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if ( isset( $notes[ $n ] ) ) {
            echo $notes[ $n ][0]
                ? '<div role="status" class="hve-toast">' . esc_html( $notes[ $n ][1] ) . '</div>'
                : '<div role="status" class="hve-notice hve-notice--warn"><span class="hve-notice__text">' . esc_html( $notes[ $n ][1] ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        }
    }

    /**
     * The customer-details sync, shown only when it needs the owner: it failed, or has never run.
     * Same handler and nonce as the old "Connection and refresh" fold, which is gone.
     */
    private static function sync_notice( bool $ready ): void {
        if ( ! $ready || ! MarketingSync::active() ) {
            return;
        }
        $status = get_option( AudienceEngine::STATUS, array() );
        $status = is_array( $status ) ? $status : array();
        $failed = ! empty( $status['failed'] );
        if ( ! $failed && ! empty( $status['synced_at'] ) ) {
            return;
        }
        $msg = $failed
            ? __( 'Some customer details did not reach your email tool.', 'hvacb' )
            : __( 'Customer details have not been sent to your email tool yet.', 'hvacb' );
        echo self::form_open( 'hvacb_audience_refresh', 'hve-notice hve-notice--warn' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
            . '<span class="hve-notice__text">' . esc_html( $msg ) . ' ' . esc_html__( 'This never changes who agreed to offers.', 'hvacb' ) . '</span>'
            . self::btn( __( 'Sync customer details', 'hvacb' ), 'hve-btn--amber hve-btn--sm' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '</form>';
    }

    /** A number field with its unit inside it. */
    private static function unit_field( string $key, string $value, array $f, string $unit, bool $prefix = false ): string {
        $input = '<input type="number" id="hve-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" min="' . esc_attr( $f[1] ) . '" max="' . esc_attr( $f[2] )
            . '" step="' . esc_attr( $f[3] ) . '" required>';
        $u     = '<span class="hve-fld__unit' . ( $prefix ? ' hve-fld__unit--pre' : '' ) . '">' . esc_html( $unit ) . '</span>';
        return '<div><label class="hve-label" for="hve-' . esc_attr( $key ) . '">' . esc_html( $f[0] ) . '</label><div class="hve-fld">' . ( $prefix ? $u . $input : $input . $u ) . '</div></div>';
    }

    /** The six rules behind the groups, editable. Posts to the existing save handler. */
    private static function rules_form( array $cfg, string $cur ): void {
        $fields = array(
            'recent_days'       => array( __( 'Recently served: visited in the last', 'hvacb' ), '1', '365', '1', __( 'days', 'hvacb' ) ),
            'lapsed_days'       => array( __( 'Customers to re-engage: no visit for', 'hvacb' ), '2', '1825', '1', __( 'days', 'hvacb' ) ),
            'dormant_days'      => array( __( 'Long-absent customers: no visit for', 'hvacb' ), '3', '3650', '1', __( 'days', 'hvacb' ) ),
            'frequent_bookings' => array( __( 'Frequent customers: have made', 'hvacb' ), '2', '100', '1', __( 'bookings or more', 'hvacb' ) ),
            'high_spend'        => array( __( 'High-value customers: have paid', 'hvacb' ), '0.01', '1000000000', '0.01', $cur ),
            'vip_spend'         => array( __( 'VIP customers: have paid', 'hvacb' ), '0.01', '1000000000', '0.01', $cur ),
        );
        echo '<div class="hve-card hve-fam--purple"><div class="hve-sechead"><span class="hve-ico" aria-hidden="true">'
            . self::svg( '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>', 18 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
            . '</span><div><h2 class="hve-h3">' . esc_html__( 'How the groups are decided', 'hvacb' ) . '</h2>'
            . '<p class="hve-sub">' . esc_html__( 'Change a number and save. The groups above are counted again with the new rules.', 'hvacb' ) . '</p></div></div>';
        echo self::form_open( 'hvacb_audience_save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
        // Saving keeps the groups that are already saved in the email tool exactly as they are.
        foreach ( (array) $cfg['enabled'] as $key ) {
            echo '<input type="hidden" name="enabled[]" value="' . esc_attr( (string) $key ) . '">';
        }
        echo '<div class="hve-rules">';
        foreach ( $fields as $key => $f ) {
            echo self::unit_field( $key, (string) $cfg[ $key ], $f, (string) $f[4], in_array( $key, array( 'high_spend', 'vip_spend' ), true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in unit_field().
        }
        echo '</div><div class="hve-actions" style="margin-top:16px">' . self::btn( __( 'Save rules', 'hvacb' ), 'hve-btn--fam' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '<span class="hve-note">' . esc_html__( 'Saving does not send anything.', 'hvacb' ) . '</span></div></form>';
        echo '<p class="hve-note" style="margin-top:14px">' . esc_html__( 'How long until a service is due again is not set on this screen, so there is only one place to change it: the Booking catalogue.', 'hvacb' ) . '</p></div>';
    }

    /** Add a group of your own: a service, a category, or an advanced AND / OR rule set. */
    private static function own_groups( array $cfg ): void {
        $products = AudienceEngine::products();
        $cats     = AudienceEngine::categories();
        echo '<div class="hve-card hve-fam--rose"><div class="hve-sechead"><span class="hve-ico" aria-hidden="true">'
            . self::svg( '<path d="M12 5v14M5 12h14"/>', 18 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
            . '</span><div><h2 class="hve-h3">' . esc_html__( 'Add your own group', 'hvacb' ) . '</h2>'
            . '<p class="hve-sub">' . esc_html__( 'Group customers by a service or category they booked. It appears in the table above and can be used when you set up a campaign.', 'hvacb' ) . '</p></div></div>';
        echo '<div class="hve-owngrid">';
        foreach ( array( 'service' => array( __( 'Customers who booked a service', 'hvacb' ), $products, __( 'Choose a service', 'hvacb' ) ),
                         'category' => array( __( 'Customers who booked from a category', 'hvacb' ), $cats, __( 'Choose a category', 'hvacb' ) ) ) as $kind => $d ) {
            echo '<div class="hve-panel">' . self::form_open( 'hvacb_audience_add_facet' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><label class="hve-label" for="hve-facet-' . esc_attr( $kind ) . '">' . esc_html( $d[0] ) . '</label>'
                . '<select id="hve-facet-' . esc_attr( $kind ) . '" class="hve-input" name="facet_id" required><option value="">' . esc_html( $d[2] ) . '</option>';
            foreach ( $d[1] as $id => $name ) {
                echo '<option value="' . (int) $id . '">' . esc_html( $name ) . '</option>';
            }
            echo '</select><div style="margin-top:10px">' . self::btn( __( 'Add this group', 'hvacb' ), 'hve-btn--fam', ! $d[1] ) . '</div></form></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo '</div>';

        // Build your own audience: AND / OR builder, closed by default.
        echo '<details class="hve-fold"><summary>'
            . self::svg( '<path d="m9 6 6 6-6 6"/>' ) . '<span>' . esc_html__( 'Build your own audience', 'hvacb' ) . '</span> <small>' . esc_html__( 'match all or any of up to three rules', 'hvacb' ) . '</small></summary>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG.
            . '<div class="hve-fold__body"><p class="hve-note">'
            . esc_html__( 'Customers must always have agreed to offers, even when you choose "Match any rule".', 'hvacb' ) . '</p>'
            . '<details><summary class="hve-link" style="cursor:pointer">' . esc_html__( 'Tips for values', 'hvacb' ) . '</summary><p class="hve-note">'
            . esc_html__( 'For numbers use equals, more than or less than. Customer type is New or Returning, booking source is Online or Walk-in, and yes/no fields take yes or no. For a service or category, enter its number.', 'hvacb' ) . '</p></details>'
            . self::form_open( 'hvacb_audience_create_custom', 'hve-stack' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            . '<div class="hve-two"><div><label class="hve-label" for="hve-aud-name">' . esc_html__( 'Group name', 'hvacb' ) . '</label>'
            . '<input id="hve-aud-name" class="hve-input" type="text" name="audience_name" maxlength="80" required placeholder="' . esc_attr__( 'e.g. Regular customers with unused visits', 'hvacb' ) . '"></div>'
            . '<div><label class="hve-label" for="hve-aud-combine">' . esc_html__( 'Matching', 'hvacb' ) . '</label>'
            . '<select id="hve-aud-combine" class="hve-input" name="combine"><option value="AND">' . esc_html__( 'Match all rules', 'hvacb' ) . '</option><option value="OR">' . esc_html__( 'Match any rule', 'hvacb' ) . '</option></select></div></div>';
        $ops = array( 'equals' => __( 'Equals', 'hvacb' ), 'greater_than' => __( 'More than', 'hvacb' ), 'greater_than_or_equals' => __( 'At least', 'hvacb' ),
            'less_than' => __( 'Less than', 'hvacb' ), 'less_than_or_equals' => __( 'At most', 'hvacb' ), 'not_equals' => __( 'Is not', 'hvacb' ), 'contains' => __( 'Includes number', 'hvacb' ) );
        echo '<div class="hve-rulehead"><span>' . esc_html__( 'Field', 'hvacb' ) . '</span><span>' . esc_html__( 'Condition', 'hvacb' ) . '</span><span>' . esc_html__( 'Value', 'hvacb' ) . '</span></div>';
        for ( $i = 0; $i < 3; $i++ ) {
            echo '<div class="hve-rulerow">'
                . '<select class="hve-input" name="rules[' . $i . '][field]" aria-label="' . esc_attr( sprintf( /* translators: %d: rule number */ __( 'Field for rule %d', 'hvacb' ), $i + 1 ) ) . '"><option value="">' . esc_html__( 'Choose a field', 'hvacb' ) . '</option>';
            foreach ( AudienceEngine::allowed_fields() as $k => $label ) {
                echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
            }
            echo '</select><select class="hve-input" name="rules[' . $i . '][operator]" aria-label="' . esc_attr( sprintf( /* translators: %d: rule number */ __( 'Condition for rule %d', 'hvacb' ), $i + 1 ) ) . '">';
            foreach ( $ops as $k => $label ) {
                echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</option>';
            }
            echo '</select><input class="hve-input" type="text" maxlength="90" name="rules[' . $i . '][value]" placeholder="' . esc_attr__( 'Value', 'hvacb' ) . '" aria-label="' . esc_attr( sprintf( /* translators: %d: rule number */ __( 'Value for rule %d', 'hvacb' ), $i + 1 ) ) . '"></div>';
        }
        echo '<div>' . self::btn( __( 'Add this group', 'hvacb' ), 'hve-btn--fam' ) . '</div></form></div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

        // Groups the owner added.
        $defs = AudienceEngine::catalogue( $cfg );
        $own  = array_merge( (array) $cfg['facets'], array_keys( (array) $cfg['custom'] ) );
        $rows = array_values( array_filter( $own, static function ( $k ) use ( $defs ): bool { return isset( $defs[ $k ] ); } ) );
        if ( $rows ) {
            echo '<h3 class="hve-h3 hve-h3--black" style="margin:18px 0 6px;font-size:15px">' . esc_html__( 'Groups you added', 'hvacb' ) . '</h3>';
            foreach ( $rows as $key ) {
                echo '<div class="hve-listrow"><span>'
                    . esc_html( (string) $defs[ $key ]['title'] ) . '</span>' . self::form_open( 'hvacb_audience_remove', 'hve-inline' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                    . '<input type="hidden" name="audience_key" value="' . esc_attr( (string) $key ) . '">' . self::btn( __( 'Remove', 'hvacb' ), 'hve-btn--danger hve-btn--sm' ) . '</form></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
            echo '<p class="hve-note" style="margin-top:8px">' . esc_html__( 'Removing a group here does not delete a copy already saved in your email tool.', 'hvacb' ) . '</p>';
        }
        echo '</div>';
    }
}
