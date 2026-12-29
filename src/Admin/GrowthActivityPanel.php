<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Bounded, read-only referral activity sourced from HVACB attribution,
 * native booking/order links and the existing growth/myCred award event.
 * No separate reward, customer, or order ledger is introduced here.
 */
final class GrowthActivityPanel {
    public static function render(): void {
        if ( ! current_user_can( 'hvacb_manage_rewards' ) ||
            (int) get_option( \HVACB\Database\Installer::OPTION, 0 ) < 15 ) { return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'hvacb_referral_attributions';
        $bookings = $wpdb->prefix . 'hvacb_bookings';
        $links = $wpdb->prefix . 'hvacb_order_links';
        $events = $wpdb->prefix . 'hvacb_growth_events';
        $redemptions = $wpdb->prefix . 'hvacb_growth_redemptions';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
        $page = min( 100, max( 1, absint( $_GET['growth_page'] ?? 1 ) ) );
        $limit = 20;
        $business_id = absint( get_option( 'hvacb_business_id', 1 ) );
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE business_id=%d", $business_id
        ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT r.id,r.booking_id,r.referrer_user_id,r.status,r.created_at,
                    r.qualified_at,r.rewarded_at,b.crm_contact_id,b.payment_state,
                    b.fulfilment_status,l.order_id,r.benefit_snapshot,
                    g.id AS award_event_id,g.points AS award_points,g.status AS award_status,
                    fg.id AS friend_event_id,fg.points AS friend_points,
                    rv.status AS referrer_voucher_status,fv.status AS friend_voucher_status
             FROM {$table} r
             LEFT JOIN {$bookings} b ON b.id=r.booking_id
             LEFT JOIN {$links} l ON l.booking_id=r.booking_id
             LEFT JOIN {$events} g
               ON g.business_id=r.business_id
              AND g.event_key=CONCAT('hvacb_referral_', r.id)
             LEFT JOIN {$events} fg ON fg.business_id=r.business_id
              AND fg.event_key=CONCAT('hvacb_referral_friend_', r.id)
             LEFT JOIN {$redemptions} rv ON rv.business_id=r.business_id
              AND rv.redemption_key=CONCAT('hvacb_referral_',r.id,'_voucher')
             LEFT JOIN {$redemptions} fv ON fv.business_id=r.business_id
              AND fv.redemption_key=CONCAT('hvacb_referral_friend_',r.id,'_voucher')
             WHERE r.business_id=%d ORDER BY r.id DESC LIMIT %d OFFSET %d",
            $business_id, $limit, ( $page - 1 ) * $limit
        ), ARRAY_A );
        echo '<section id="hvacb-referral-activity" class="hvacb-card" style="margin-top:22px">';
        echo '<h3>' . esc_html__( 'Refer & Reward activity', 'hvacb' ) . '</h3>';
        echo '<p class="description">' . esc_html__(
            'Track native booking, order, referee contact, referrer, points and exceptions together. Financial changes are managed in the original booking, order and points ledger.', 'hvacb'
        ) . '</p>';
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            echo '<p class="notice notice-error inline">' . esc_html__( 'Could not load referrals. No changes were made.', 'hvacb' ) . '</p></section>';
            return;
        }
        if ( ! $rows ) {
            echo '<p>' . esc_html__( 'No referrals yet. Valid referral-code bookings will appear here.', 'hvacb' ) . '</p></section>';
            return;
        }
        echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
        foreach ( array( 'Referral', 'Referrer', 'Customer / booking', 'Order', 'Referrer benefit', 'New customer benefit', 'Status / next step' ) as $head ) {
            echo '<th scope="col">' . esc_html( $head ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $r ) {
            $id = (int) $r['id'];
            $booking_id = (int) $r['booking_id'];
            $user_id = (int) $r['referrer_user_id'];
            $status = (string) $r['status'];
            $award = (int) ( $r['award_points'] ?? 0 );
            $event_id = (int) ( $r['award_event_id'] ?? 0 );
            $ledger_ready = \HVACB\Loyalty\MyCredLedger::history_available();
            $ledger = $ledger_ready ? new \HVACB\Loyalty\MyCredLedger() : null;
            $credit_confirmed = $ledger && $event_id > 0 && $award > 0 &&
                $ledger->has_entry( $user_id, 'hvacb_booking_milestone', $event_id );
            $reversal_confirmed = $ledger && $event_id > 0 &&
                $ledger->has_entry( $user_id, 'hvacb_referral_reversal', $event_id );
            $order = (int) ( $r['order_id'] ?? 0 );
            $booking_link = add_query_arg( array( 'page' => 'hvacb', 'booking' => $booking_id ), admin_url( 'admin.php' ) );
            echo '<tr><td><strong>#' . esc_html( (string) $id ) . '</strong><br><small>' . esc_html( (string) $r['created_at'] ) . '</small></td>';
            echo '<td>#' . esc_html( (string) $user_id ) . '</td>';
            echo '<td>';
            if ( $booking_id > 0 && current_user_can( 'hvacb_manage_bookings' ) ) {
                echo '<a href="' . esc_url( $booking_link ) . '">Booking #' . esc_html( (string) $booking_id ) . '</a>';
            } else {
                echo 'Booking #' . esc_html( (string) $booking_id );
            }
            echo '<br><small>CRM contact #' . esc_html( (string) absint( $r['crm_contact_id'] ?? 0 ) ) . '</small></td>';
            echo '<td>' . ( $order ? 'Order #' . esc_html( (string) $order ) : esc_html__( 'Not linked', 'hvacb' ) ) .
                '<br><small>' . esc_html( (string) ( $r['payment_state'] ?? '' ) ) . ' · ' .
                esc_html( (string) ( $r['fulfilment_status'] ?? '' ) ) . '</small></td>';
            $benefit_label = $award > 0
                ? (string) $award . ' points' : '—';
            $ledger_label = ! $ledger_ready ? 'Points history unavailable' :
                ( 'reversed' === $status
                    ? ( $reversal_confirmed ? 'Points reversal verified' : 'Reversal needs points verification' )
                    : ( $credit_confirmed ? 'Points credit verified' : 'Native credit not yet confirmed' ) );
            $snapshot = json_decode( (string) ( $r['benefit_snapshot'] ?? '' ), true );
            $snapshot = is_array( $snapshot ) ? $snapshot : array();
            $cfg = \HVACB\Growth\ReferralAttribution::settings();
            $referrer = is_array( $snapshot['referrer'] ?? null ) ? $snapshot['referrer'] : $cfg['referrer_benefit'];
            $friend = is_array( $snapshot['friend'] ?? null ) ? $snapshot['friend'] : $cfg['friend_benefit'];
            $referrer_kind = (string) ( $referrer['kind'] ?? 'points' );
            $friend_kind = (string) ( $friend['kind'] ?? 'percentage' );
            if ( 'points' !== $referrer_kind ) {
                $benefit_label = ucfirst( $referrer_kind ) . ' voucher';
                $ledger_label = (string) ( $r['referrer_voucher_status'] ?? 'Not issued' );
            }
            echo '<td>' . esc_html( $benefit_label ) .
                '<br><small>' . esc_html( $ledger_label ) . '</small></td>';
            $friend_label = 'points' === $friend_kind ? (string) absint( $r['friend_points'] ?? $friend['points'] ?? 0 ) . ' points'
                : ( 'free' === $friend_kind ? 'Complimentary service voucher'
                : ( 'amount' === $friend_kind ? 'First-order fixed discount' : 'First-order percentage discount' ) );
            $friend_status = 'points' === $friend_kind
                ? ( (int) ( $r['friend_event_id'] ?? 0 ) > 0 ? 'Points award event recorded' : 'Not awarded' )
                : ( 'free' === $friend_kind ? (string) ( $r['friend_voucher_status'] ?? 'Not issued' )
                    : 'Order benefit' );
            echo '<td>' . esc_html( $friend_label ) . '<br><small>' .
                esc_html( $friend_status ) . '</small></td>';
            echo '<td><strong>' . esc_html( str_replace( '_', ' ', ucfirst( $status ) ) ) . '</strong>';
            if ( in_array( $status, array( 'manual_review','partial_refund_review','refund_review' ), true ) ) {
                $review_url = add_query_arg( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'exceptions' ), admin_url( 'admin.php' ) );
                echo '<br><a href="' . esc_url( $review_url ) . '">' . esc_html__( 'Review exception', 'hvacb' ) . '</a>';
            } elseif ( 'pending' === $status ) {
                echo '<br><small>' . esc_html__( 'Waiting for completed and fully paid qualifying order', 'hvacb' ) . '</small>';
            } elseif ( 'reversed' === $status ) {
                echo '<br><small>' . esc_html__( 'Referral benefit reconciliation is recorded in the native reward/points ledgers', 'hvacb' ) . '</small>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ( $total > $limit ) {
            $max = max( 1, (int) ceil( $total / $limit ) );
            echo '<p class="description">Showing page ' . esc_html( (string) $page ) . ' of ' . esc_html( (string) $max ) . '. ';
            if ( $page > 1 ) {
                echo '<a href="' . esc_url( add_query_arg( 'growth_page', $page - 1 ) ) . '">Previous</a> ';
            }
            if ( $page < $max ) {
                echo '<a href="' . esc_url( add_query_arg( 'growth_page', $page + 1 ) ) . '">Next</a>';
            }
            echo '</p>';
        }
        echo '</section>';
    }
}
