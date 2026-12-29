<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Loyalty screens: Program settings / Points ledger / Exceptions.
 * The sidebar (Loyalty menu, see AdminNavigation) carries the navigation, so this page just
 * renders the tab asked for.
 *
 * Program settings is the setup wizard (LoyaltyPresetsPanel) followed by the reward catalogue
 * and milestones (RewardCatalogueEditor). The old long fine-tune form is no longer shown: its
 * redeem-share wording disagreed with how the server calculates, and the wizard now sets those values.
 *
 * The Points ledger tab is CustomerLedgerPage. The old Reward requests tab (address tab=redemptions)
 * shows the same screen: Approve and Reject now sit in its "Needs your decision" strip.
 */
final class RewardsHubPage {
    const PAGE = 'hvacb-rewards-settings';

    private static function tabs() {
        return array( 'overview' => 'Overview', 'presets' => 'Preset Library', 'offers' => 'My Rewards', 'growth' => 'Growth Programs', 'core' => 'Core Settings', 'activity' => 'Activity' );
    }

    public static function register() {
        // One owner-facing configuration handler. Legacy wizard/catalogue forms are retired.
        LoyaltyUnifiedPage::boot();
        LoyaltyPresetImport::boot();
        LoyaltyGrowthActiveSave::boot();
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 ); // after the top-level HVACB menu exists
        add_action( 'admin_post_hvacb_reward_decide', array( __CLASS__, 'handle_decision' ) );
    }

    public static function add_menu() {
        if ( ! current_user_can( 'hvacb_manage_rewards' ) ) { return;
        }
        if ( ! \HVACB\Core\BusinessConfiguration::enabled( 'loyalty' ) ) {
            $recovery = LoyaltyExceptionsPanel::counts();
            if ( ! LoyaltyExceptionsPanel::total( $recovery ) && LoyaltyExceptionsPanel::healthy() ) { return;
            }
        }
        add_submenu_page( 'hvacb', 'Loyalty', 'Loyalty', 'hvacb_manage_rewards', self::PAGE, array( __CLASS__, 'render' ) );
    }

    /** Approve or reject a pending reward (admin-post handler). */
    public static function handle_decision() {
        $id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
        if ( 'POST' !== (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ||
            ! current_user_can( 'hvacb_manage_rewards' ) || ! $id ) {
            wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'hvacb_reward_' . $id );
        $issuer = \HVACB\Loyalty\Services::issuer();
        $decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
        $ok = false;
        try {
            if ( 'reject' === $decision ) { $ok = $issuer->reject( $id );
            } elseif ( 'retry' === $decision ) { $ok = $issuer->retry_point_return( $id );
            } elseif ( 'approve' === $decision ) { $ok = $issuer->approve( $id );
            }
        } catch ( \Throwable $e ) {
            $ok = false; // The unresolved reward remains visible in the queue.
        }
        $return_to = isset( $_POST['return_to'] )
            ? sanitize_key( wp_unslash( $_POST['return_to'] ) ) : '';
        $tab = 'exceptions' === $return_to ? 'exceptions' : 'history';
        wp_safe_redirect( add_query_arg( array(
            'page' => self::PAGE, 'tab' => $tab,
            'reward_result' => $ok ? 'done' : 'attention',
        ), admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function render_ledger() {
        CustomerLedgerPage::render();
    }

    private static function overview(): void {
        $cfg = \HVACB\Growth\RewardsService::configuration();
        $growth = \HVACB\Growth\ReferralAttribution::settings();
        $rules = \HVACB\Loyalty\UnifiedRuleStore::all();
        $active = count( array_filter( $rules, static function ( $rule ) {
            return ! empty( $rule['active'] ) && empty( $rule['archived'] );
        } ) );
        $earning = 'percentage' === $cfg['earning_mode']
            ? ( (float) $cfg['earning_percentage'] > 0 ? (string) $cfg['earning_percentage'] . '% of eligible spending' : 'No regular booking points' )
            : (int) $cfg['booking_points'] . ' points per eligible booking';
        $engine_on = \HVACB\Growth\RewardsService::enabled();
        $points_on = $engine_on && (
            ( 'percentage' === $cfg['earning_mode'] && (float) $cfg['earning_percentage'] > 0 )
            || ( 'fixed' === $cfg['earning_mode'] && (int) $cfg['booking_points'] > 0 )
        );
        $growth_status = static function ( $enabled ) use ( $engine_on ) {
            return ! $enabled ? 'Paused' : ( $engine_on ? 'Enabled in settings' : 'Needs core enabled' );
        };
        $cards = array(
            array( 'Core Points', $earning, $points_on ? 'Enabled in settings' : 'Off', 'core', 'Manage points' ),
            array( 'My Rewards', $active . ' enabled of ' . count( $rules ) . ' saved rules',
                ! $active ? 'No active rules' : ( $engine_on ? 'Enabled in settings' : 'Needs core enabled' ), 'offers', 'Manage rewards' ),
            array( 'Refer & Reward', 'Reward both the referrer and their friend',
                $growth_status( ! empty( $growth['referral_enabled'] ) ), 'growth', 'Configure referrals' ),
            array( 'Win-Back', 'Invite eligible customers to return',
                $growth_status( ! empty( $growth['winback_enabled'] ) ), 'growth', 'Configure Win-Back' ),
        );
        echo '<div class="hvacb-loyalty-overview-grid">';
        foreach ( $cards as $card ) {
            $url = add_query_arg( array( 'page' => self::PAGE, 'tab' => $card[3] ), admin_url( 'admin.php' ) );
            echo '<section class="hvacb-loyalty-summary-card">';
            echo '<div class="hvacb-loyalty-summary-head"><h2>' . esc_html( $card[0] ) . '</h2><span class="hvacb-badge ' .
                ( 'Enabled in settings' === $card[2] ? 'hvacb-badge--success' : 'hvacb-badge--muted' ) . '">' .
                esc_html( $card[2] ) . '</span></div>';
            echo '<p>' . esc_html( $card[1] ) . '</p>';
            echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $card[4] ) . '</a>';
            echo '</section>';
        }
        if ( current_user_can( 'hvacb_issue_rewards' ) && \HVACB\Loyalty\RewardGrantService::enabled() ) {
            $hist = add_query_arg( array( 'page' => self::PAGE, 'tab' => 'history' ), admin_url( 'admin.php' ) );
            echo '<section class="hvacb-loyalty-summary-card"><div class="hvacb-loyalty-summary-head"><h2>' . esc_html__( 'Give a reward', 'hvacb' ) . '</h2></div>';
            echo '<p>' . esc_html__( 'Thank a customer or make up for a problem. Find the customer, open their ledger and press Give a reward.', 'hvacb' ) . '</p>';
            echo '<a class="button" href="' . esc_url( $hist ) . '">' . esc_html__( 'Find a customer', 'hvacb' ) . '</a> <a href="' . esc_url( add_query_arg( 'gifts', 1, $hist ) ) . '">' . esc_html__( 'See all gifts', 'hvacb' ) . '</a></section>';
        }
        echo '</div>';
        echo '<p class="description">Status describes saved configuration, not verified email delivery or reward issuance. Actual fulfilment also depends on booking eligibility and connected services.</p>';
        echo '<section class="hvacb-loyalty-next-step"><h2>Build your own reward strategy</h2>';
        echo '<p>Start with a preset, choose extra rewards from other presets, or create one from scratch. These strategies can run alongside both Growth Programs.</p>';
        echo '<a class="button button-primary" href="' .
            esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'presets' ), admin_url( 'admin.php' ) ) ) .
            '">Explore preset library</a> ';
        echo '<a class="button" href="' .
            esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'offers' ), admin_url( 'admin.php' ) ) ) .
            '">My Rewards</a></section>';
    }

    public static function render() {
        if ( ! current_user_can( 'hvacb_manage_rewards' ) ) { return;
        }
        $tabs = self::tabs();
        if ( current_user_can( 'hvacb_manage_challenges' ) ) { $tabs['challenges'] = 'Challenges';
        }
        $counts = LoyaltyExceptionsPanel::counts();
        $count = LoyaltyExceptionsPanel::total( $counts );
        if ( $count ) { $tabs['activity'] .= ' (' . number_format_i18n( $count ) . ')';
        }
        $allowed = array_merge( array_keys( $tabs ), array( 'redemptions', 'history', 'exceptions' ) );
        $requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
        if ( 'settings' === $requested ) {
            $notice = sanitize_key( (string) ( $_GET['notice'] ?? '' ) );
            $requested = isset( $_GET['preset'] ) ? 'presets'
                : ( 0 === strpos( $notice, 'growth_' ) ? 'growth'
                    : ( 0 === strpos( $notice, 'program_' ) || in_array( $notice, array( 'point_value_confirmation', 'invalid' ), true ) ? 'core' : 'overview' ) );
        }
        if ( 'redemptions' === $requested ) { $requested = 'history'; // Reward requests now live on the Points ledger screen.
        }
        $active = in_array( $requested, $allowed, true ) ? $requested : 'overview';

        $page_title = 'Rewards & Loyalty';
        echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html( $page_title ) . '</h1></div>';
        echo '<p class="hvacb-sub">Manage points, individual rewards, and growth programs together without interrupting another program.</p>';
        echo '<nav class="hvacb-views">';
        foreach ( $tabs as $k => $label ) {
            printf( '<a href="%s" class="%s">%s</a>', esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => $k ), admin_url( 'admin.php' ) ) ), $k === $active ? 'is-active' : '', esc_html( $label ) );
        }
        echo '</nav>';
        if ( 'exceptions' !== $active && 'activity' !== $active && 'history' !== $active ) { LoyaltyExceptionsPanel::summary( $counts );
        }
        if ( 'exceptions' === $active ) {
            LoyaltyExceptionsPanel::render( $counts );
        } elseif ( 'history' === $active ) {
            self::render_ledger();
        } elseif ( 'activity' === $active ) {
            echo '<h2>Reward activity</h2><p>Manage customer rewards and payments safely.</p>';
            foreach ( array( 'history' => 'Points ledger (earned, redeemed and reward requests)', 'exceptions' => 'Exceptions requiring attention' ) as $slug => $label ) {
                echo '<p><a class="button" href="' . esc_url( add_query_arg(
                    array( 'page' => self::PAGE, 'tab' => $slug ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a></p>';
            }
            LoyaltyExceptionsPanel::summary( $counts );
            GrowthActivityPanel::render();
        } elseif ( 'challenges' === $active ) {
            ChallengesPage::render();
        } elseif ( 'offers' === $active ) {
            LoyaltyUxSections::rewards();
        } elseif ( 'presets' === $active ) {
            LoyaltyUxSections::notice();
            LoyaltyPresetLibraryPage::render();
        } elseif ( 'growth' === $active ) {
            LoyaltyUxSections::growth();
        } elseif ( 'core' === $active ) {
            LoyaltyUxSections::core();
        } else {
            self::overview();
        }
        echo '</div>';
    }
}
