<?php
namespace HVACB\Admin;

use HVACB\Admin\Bookings\Scope;
use HVACB\Booking\BookingRepository;
use HVACB\Reputation\Cases;
use HVACB\Reputation\ChoiceLibrary;
use HVACB\Reputation\Events;
use HVACB\Reputation\Feedback;
use HVACB\Reputation\Settings;

defined( 'ABSPATH' ) || exit;

/** Reputation Growth: daily overview, transparent review activity, private service cases, simple setup. */
final class ReputationPage {
    const PAGE = 'hvacb-reputation';
    const CAP = 'hvacb_manage_settings';
    const NONCE = 'hvacb_reputation_v2';

    public static function register(): void {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 25 );
        ReputationQuestionsPage::register();
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
        add_action( 'admin_post_hvacb_reputation_save', array( __CLASS__, 'save' ) );
        add_action( 'admin_post_hvacb_reputation_case', array( __CLASS__, 'case_action' ) );
    }

    public static function menu(): void {
        add_submenu_page( Menu::SLUG, __( 'Reputation', 'hvacb' ), __( 'Reputation', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
    }

    public static function assets(): void {
        if ( ! is_admin() || sanitize_key( (string) ( $_GET['page'] ?? '' ) ) !== self::PAGE ) { return;
        }
        wp_enqueue_style( 'hvacb-reputation-admin', \HVACB\Support\Assets::url( 'assets/css/reputation-admin.css' ), array( 'hvacb-admin' ),
            is_file( HVACB_PATH . 'assets/css/reputation-admin.css' ) ? (string) filemtime( HVACB_PATH . 'assets/css/reputation-admin.css' ) : HVACB_VERSION );
        if ( sanitize_key( (string) ( $_GET['tab'] ?? '' ) ) === 'assistant' ) {
            wp_enqueue_script( 'hvacb-hybrid-review', \HVACB\Support\Assets::url( 'assets/js/hybrid-review.js' ), array(),
                is_file( HVACB_PATH . 'assets/js/hybrid-review.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/hybrid-review.js' ) : HVACB_VERSION, true );
            wp_enqueue_script( 'hvacb-hybrid-owner', \HVACB\Support\Assets::url( 'assets/js/hybrid-owner.js' ), array( 'hvacb-hybrid-review' ),
                is_file( HVACB_PATH . 'assets/js/hybrid-owner.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/hybrid-owner.js' ) : HVACB_VERSION, true );
            wp_enqueue_script( 'hvacb-reputation-studio', \HVACB\Support\Assets::url( 'assets/js/reputation-studio.js' ), array(), is_file( HVACB_PATH . 'assets/js/reputation-studio.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/reputation-studio.js' ) : HVACB_VERSION, true );
            if ( sanitize_key( (string) ( $_GET['section'] ?? '' ) ) === 'feedback' ) {
                wp_enqueue_script( 'hvacb-reputation-admin', \HVACB\Support\Assets::url( 'assets/js/reputation-admin.js' ), array(), is_file( HVACB_PATH . 'assets/js/reputation-admin.js' ) ? (string) filemtime( HVACB_PATH . 'assets/js/reputation-admin.js' ) : HVACB_VERSION, true );
            }
        }
    }

    private static function guard(): void {
        if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( self::NONCE );
    }

    private static function url( string $tab = 'overview', array $extra = array() ): string {
        return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $extra ), admin_url( 'admin.php' ) );
    }

    public static function save(): void {
        self::guard();
        $raw = wp_unslash( $_POST );
        $url = trim( (string) ( $raw['google_url'] ?? '' ) );
        if ( '' !== $url && ! Settings::valid_google_url( $url ) ) {
            wp_safe_redirect( self::url( 'setup', array( 'invalid_google' => 1 ) ) ); exit;
        }
        if ( ! empty( $raw['enabled'] ) && '' === $url ) {
            wp_safe_redirect( self::url( 'setup', array( 'missing_google' => 1 ) ) ); exit;
        }
        if ( ! Settings::save_google_url( $url ) ) {
            wp_safe_redirect( self::url( 'setup', array( 'save_failed' => 1 ) ) ); exit;
        }
        update_option( Settings::OPTION, array(
            'enabled' => ! empty( $raw['enabled'] ) ? 1 : 0,
        ), false );
        wp_safe_redirect( self::url( 'setup', array( 'saved' => 1 ) ) ); exit;
    }

    public static function case_action(): void {
        self::guard();
        $id = absint( $_POST['case_id'] ?? 0 );
        $next = sanitize_key( (string) wp_unslash( $_POST['status'] ?? '' ) );
        $ok = Cases::update_status( $id, $next );
        wp_safe_redirect( self::url( 'cases', array( 'case' => $id, 'case_updated' => $ok ? 1 : 0 ) ) ); exit;
    }

    public static function render(): void {
        if ( ! current_user_can( self::CAP ) ) { return;
        }
        $tab = sanitize_key( (string) ( $_GET['tab'] ?? 'overview' ) );
        if ( ! in_array( $tab, array( 'overview', 'requests', 'cases', 'assistant', 'setup' ), true ) ) { $tab = 'overview';
        }
        $tabs = array(
            'overview' => __( 'Overview', 'hvacb' ),
            'requests' => __( 'Review requests', 'hvacb' ),
            'cases' => __( 'Customer issues', 'hvacb' ),
            'assistant' => __( 'Review Assistant', 'hvacb' ),
            'setup' => __( 'Setup', 'hvacb' ),
        );
        echo '<div class="wrap hvacb-admin hvacb-reputation-admin"><div class="hvacb-page-head"><h1>' .
            esc_html__( 'Reputation', 'hvacb' ) . '</h1></div><p class="hvacb-sub">' .
            esc_html__( 'Make it easier for customers to share genuine experiences, and resolve service concerns quickly.', 'hvacb' ) . '</p>';
        echo '<nav class="hvacb-rep-tabs" aria-label="' . esc_attr__( 'Reputation sections', 'hvacb' ) . '">';
        foreach ( $tabs as $key => $name ) {
            echo '<a href="' . esc_url( self::url( $key ) ) . '" class="' . esc_attr( $tab === $key ? 'is-active' : '' ) . '" ' .
                ( $tab === $key ? 'aria-current="page"' : '' ) . '>' . esc_html( $name ) . '</a>';
        }
        echo '</nav>';
        if ( 'overview' === $tab ) { self::overview();
        }
        if ( 'requests' === $tab ) { self::requests();
        }
        if ( 'cases' === $tab ) { self::cases();
        }
        if ( 'assistant' === $tab ) { ReputationQuestionsPage::render();
        }
        if ( 'setup' === $tab ) { self::setup();
        }
        echo '</div>';
    }

    private static function overview(): void {
        $events = Events::summary();
        $issues = Cases::summary();
        $url = Settings::google_url();
        $on = Settings::get()['enabled'];
        if ( ! $url || ! $on ) {
            echo '<div class="hvacb-rep-callout"><h2>' . esc_html__( 'Finish reputation setup', 'hvacb' ) . '</h2><p>' .
                esc_html__( 'Connect your Google review link and enable neutral invitations after completed services.', 'hvacb' ) .
                '</p><a class="button button-primary" href="' . esc_url( self::url( 'setup' ) ) . '">' . esc_html__( 'Open setup', 'hvacb' ) . '</a></div>';
        }
        echo '<div class="hvacb-rep-stats">';
        self::metric( __( 'Review page visits', 'hvacb' ), (int) $events['invite_shown'] );
        self::metric( __( 'Assistant opened', 'hvacb' ), (int) $events['assistant_opened'] );
        self::metric( __( 'Google link clicks', 'hvacb' ), (int) $events['google_opened'] );
        self::metric( __( 'Cases needing attention', 'hvacb' ), (int) $issues['open'] );
        echo '</div><div class="hvacb-rep-two">';
        echo '<section class="hvacb-card"><h2>' . esc_html__( 'Review experience', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Two equal choices: write about the experience in the customer’s own words with optional neutral prompts, or go straight to Google. Private service concerns remain independent.', 'hvacb' ) .
            '</p><p><a href="' . esc_url( self::url( 'requests' ) ) . '">' . esc_html__( 'View review requests', 'hvacb' ) . '</a></p></section>';
        echo '<section class="hvacb-card"><h2>' . esc_html__( 'Customer resolution', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Service concerns become booking-linked cases. Team members can handle their authorized cases from the existing Inbox.', 'hvacb' ) .
            '</p><p><a href="' . esc_url( self::url( 'cases' ) ) . '">' . esc_html__( 'View customer issues', 'hvacb' ) . '</a></p></section></div>';
        echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customize invitations, writing prompts and private feedback', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Customize your customer experience and preview the journey safely using a service. No bookings, emails or published reviews are changed.', 'hvacb' ) .
            '</p><a class="button button-primary" href="' . esc_url( self::url( 'assistant' ) ) . '">' .
            esc_html__( 'Preview customer experience', 'hvacb' ) . '</a></div>';
        echo '<p class="description">' . esc_html__( 'Link clicks are not confirmed Google reviews. HVACB does not publish reviews on customers’ behalf.', 'hvacb' ) . '</p>';
    }

    private static function metric( string $label, int $value ): void {
        echo '<div class="hvacb-rep-stat"><span>' . esc_html( $label ) . '</span><strong>' . (int) $value . '</strong></div>';
    }

    private static function requests(): void {
        global $wpdb;
        $bid = (int) \HVACB\Core\BusinessContext::business_id();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT e.event_type, e.created_at, b.booking_id AS booking_reference, b.id AS local_booking_id
             FROM {$wpdb->prefix}hvacb_reputation_events e
             INNER JOIN {$wpdb->prefix}hvacb_bookings b ON b.id = e.booking_id AND b.business_id = e.business_id
             WHERE e.business_id = %d ORDER BY e.id DESC LIMIT 80", $bid
        ), ARRAY_A ) ?: array();
        $labels = array(
            'invite_shown' => __( 'Customer review page opened', 'hvacb' ),
            'assistant_opened' => __( 'Review Assistant opened', 'hvacb' ),
            'google_opened' => __( 'Google review link clicked', 'hvacb' ),
            'draft_copied' => __( 'Customer copied review text', 'hvacb' ),
            'case_opened' => __( 'Private service case submitted', 'hvacb' ),
        );
        echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customer review activity', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Each event is counted once per booking. These are customer actions within HVACB, not proof that a review was posted on Google.', 'hvacb' ) . '</p>';
        if ( ! $rows ) {
            echo '<p>' . esc_html__( 'No review activity recorded yet.', 'hvacb' ) . '</p></div>'; return;
        }
        echo '<div class="hvacb-rep-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Booking', 'hvacb' ) .
            '</th><th>' . esc_html__( 'Activity', 'hvacb' ) . '</th><th>' . esc_html__( 'Date', 'hvacb' ) . '</th></tr></thead><tbody>';
        foreach ( $rows as $r ) {
            echo '<tr><td><a href="' . esc_url( Scope::detail_url( (int) $r['local_booking_id'] ) ) . '">' .
                esc_html( (string) $r['booking_reference'] ) . '</a></td><td>' .
                esc_html( (string) ( $labels[ $r['event_type'] ] ?? $r['event_type'] ) ) . '</td><td>' .
                esc_html( get_date_from_gmt( (string) $r['created_at'], 'M j, Y g:i a' ) ) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    private static function cases(): void {
        $id = absint( $_GET['case'] ?? 0 );
        if ( $id ) {
            $case = Cases::find( $id );
            if ( ! $case || ! Cases::can_manage( $case ) ) {
                echo '<div class="hvacb-card"><p>' . esc_html__( 'Case not found or not available.', 'hvacb' ) . '</p></div>'; return;
            }
            $labels = Cases::issue_labels( $case );
            echo '<p><a href="' . esc_url( self::url( 'cases' ) ) . '">&larr; ' . esc_html__( 'All customer issues', 'hvacb' ) . '</a></p>';
            echo '<div class="hvacb-card"><h2>' . esc_html( sprintf( __( 'Resolution case #%d', 'hvacb' ), $id ) ) . '</h2><p>' .
                esc_html__( 'Status:', 'hvacb' ) . ' <strong>' . esc_html( ucfirst( str_replace( '_', ' ', $case['status'] ) ) ) . '</strong></p>';
            echo '<p><a href="' . esc_url( Scope::detail_url( (int) $case['booking_id'] ) ) . '">' . esc_html__( 'Open linked booking', 'hvacb' ) . '</a></p>';
            // Make it right: a service-recovery gift for this customer, linked to this booking, reason already chosen.
            if ( current_user_can( 'hvacb_issue_rewards' ) && \HVACB\Loyalty\RewardGrantService::enabled() ) {
                $b   = ( new \HVACB\Booking\BookingRepository() )->find( (int) $case['booking_id'] );
                $cid = is_array( $b ) ? (int) ( $b['crm_contact_id'] ?? 0 ) : 0;
                if ( $cid > 0 ) {
                    echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'hvacb-rewards-settings', 'tab' => 'history', 'customer' => $cid, 'gift_booking' => (int) $case['booking_id'], 'gift_reason' => 'service_recovery' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Make it right: give a reward', 'hvacb' ) . '</a></p>';
                }
            }
            echo '<h3>' . esc_html__( 'Customer-selected concerns', 'hvacb' ) . '</h3><ul>';
            foreach ( $labels as $label ) { echo '<li>' . esc_html( $label ) . '</li>';
            }
            echo '</ul>';
            if ( trim( (string) $case['note'] ) ) { echo '<h3>' . esc_html__( 'Optional customer note', 'hvacb' ) . '</h3><p>' . nl2br( esc_html( $case['note'] ) ) . '</p>';
            }
            echo '<p>' . ( ! empty( $case['contact_requested'] ) ? esc_html__( 'Customer requested a follow-up contact.', 'hvacb' ) : esc_html__( 'Customer did not request contact; review the concern privately.', 'hvacb' ) ) . '</p>';

            $history = Cases::history( $id );
            if ( $history ) {
                echo '<h3>' . esc_html__( 'Case timeline', 'hvacb' ) . '</h3><ol>';
                foreach ( $history as $entry ) {
                    echo '<li>' . esc_html( ucfirst( str_replace( '_', ' ', $entry['event_type'] ) ) ) . ' — ' .
                        esc_html( get_date_from_gmt( $entry['created_at'], 'M j, Y g:i a' ) ) . '</li>';
                }
                echo '</ol>';
            }
            if ( isset( $_GET['case_updated'] ) ) { echo '<p role="status">' . ( $_GET['case_updated'] ? esc_html__( 'Case updated.', 'hvacb' ) : esc_html__( 'No case change was made.', 'hvacb' ) ) . '</p>';
            }
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_reputation_case"><input type="hidden" name="case_id" value="' . $id . '">';
            wp_nonce_field( self::NONCE );
            echo '<label for="rep-next-state">' . esc_html__( 'Move case to', 'hvacb' ) . '</label> <select id="rep-next-state" name="status">';
            foreach ( array( 'open', 'in_progress', 'resolved', 'reopened' ) as $next ) {
                if ( ! in_array( $next, array( 'open' => array( 'in_progress', 'resolved' ), 'in_progress' => array( 'open', 'resolved' ), 'resolved' => array( 'reopened' ), 'reopened' => array( 'in_progress', 'resolved' ) )[ (string) $case['status'] ] ?? array(), true ) ) { continue;
                }
                echo '<option value="' . esc_attr( $next ) . '">' . esc_html( ucfirst( str_replace( '_', ' ', $next ) ) ) . '</option>';
            }
            echo '</select> <button class="button button-primary" type="submit">' . esc_html__( 'Update case', 'hvacb' ) . '</button></form></div>';
            return;
        }
        $rows = Cases::listing( 100, false );
        echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customer resolution cases', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Cases are linked to bookings. Authorized staff also see actionable cases in their existing Inbox.', 'hvacb' ) . '</p>';
        if ( ! $rows ) {
            echo '<p>' . esc_html__( 'No customer issues have been submitted.', 'hvacb' ) . '</p></div>';return;
        }
        echo '<div class="hvacb-rep-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Booking', 'hvacb' ) .
            '</th><th>' . esc_html__( 'Customer', 'hvacb' ) . '</th><th>' . esc_html__( 'Status', 'hvacb' ) .
            '</th><th>' . esc_html__( 'Updated', 'hvacb' ) . '</th><th>' . esc_html__( 'Action', 'hvacb' ) . '</th></tr></thead><tbody>';
        foreach ( $rows as $row ) {
            echo '<tr><td>' . esc_html( $row['booking_reference'] ) . '</td><td>' . esc_html( $row['customer_name'] ) . '</td><td>' .
                esc_html( ucfirst( str_replace( '_', ' ', $row['status'] ) ) ) . '</td><td>' .
                esc_html( get_date_from_gmt( $row['updated_at'], 'M j, Y' ) ) . '</td><td><a class="button" href="' .
                esc_url( self::url( 'cases', array( 'case' => (int) $row['id'] ) ) ) . '">' .
                esc_html__( 'View case', 'hvacb' ) . '</a></td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    private static function setup(): void {
        $s = Settings::get();
        if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Reputation setup saved.', 'hvacb' ) . '</p></div>';
        }
        if ( isset( $_GET['missing_google'] ) ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Add a Google review link before enabling invitations.', 'hvacb' ) . '</p></div>';
        }
        if ( isset( $_GET['invalid_google'] ) ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Enter a secure Google review URL from your Google Business Profile.', 'hvacb' ) . '</p></div>';
        }
        if ( isset( $_GET['save_failed'] ) ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The Google link could not be saved. Check your business profile.', 'hvacb' ) . '</p></div>';
        }
        echo '<div class="hvacb-card"><h2>' . esc_html__( 'Review invitations', 'hvacb' ) . '</h2><p>' .
            esc_html__( 'Edit honest review invitation messages and optional service-specific writing prompts in the Customer Experience Studio. Customers always control what they say in public.', 'hvacb' ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_reputation_save">';
        wp_nonce_field( self::NONCE );
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked( $s['enabled'], 1, false ) . '> ' .
            esc_html__( 'Invite eligible customers after their verified booking is completed', 'hvacb' ) . '</label></p>';
        echo '<p class="description">' . esc_html__( 'Every eligible customer gets the same neutral invitation; we never collect private stars or restrict unhappy customers.', 'hvacb' ) . '</p>';
        echo '<p><label for="hvacb-rep-google"><strong>' . esc_html__( 'Google review link', 'hvacb' ) . '</strong></label><br><input id="hvacb-rep-google" class="large-text" type="url" name="google_url" placeholder="https://g.page/r/.../review" value="' .
            esc_attr( Settings::google_url() ) . '"></p>';
        echo '<p class="description">' . esc_html__( 'This updates the same Google link used by your Business Profile; it is not a separate setting.', 'hvacb' ) . '</p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save reputation setup', 'hvacb' ) . '</button></p></form>';
        echo '<p><a class="button" href="' . esc_url( self::url( 'assistant' ) ) . '">' .
            esc_html__( 'Edit templates and preview the customer journey', 'hvacb' ) . '</a></p>';
        echo '<p class="description">' . esc_html__( 'Notifications are delivered through the existing completed-service email; notification preferences remain in HVACB → Notifications.', 'hvacb' ) . '</p></div>';
    }
}