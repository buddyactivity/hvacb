<?php
namespace HVACB\Admin;

use HVACB\Booking\BookingRules;
use HVACB\Marketing\CustomerEmailsView;
use HVACB\Marketing\EligibilityRules;
use HVACB\Marketing\EngagementPanel;
use HVACB\Marketing\MarketingSwitches;
use HVACB\Marketing\MarketingSync;

defined( 'ABSPATH' ) || exit;

/** HVACB > Customer engagement: customer emails, customer groups and promotional campaigns, with a bar for what needs the owner. */
final class MarketingPage {
	const PAGE  = 'hvacb-marketing';
	const CAP   = 'hvacb_manage_campaigns';
	const NONCE = 'hvacb_marketing';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 25 );
		add_action( 'admin_post_hvacb_marketing_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_marketing_sync', array( __CLASS__, 'sync' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		\HVACB\Notifications\EmailStudio::register();
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Customer engagement', 'hvacb' ), __( 'Customer engagement', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Load the Customer engagement design on every tab, and the older message styles on the emails tab. */
	public static function assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'transactional';
		if ( self::PAGE !== $page ) { return;
		}
		wp_enqueue_style( 'hvacb-engagement', \HVACB\Support\Assets::url( 'assets/css/hvacb-engagement.css' ), array( 'hvacb-admin' ), \HVACB\Support\Assets::version( 'assets/css/hvacb-engagement.css' ) );
		wp_enqueue_script( 'hvacb-engagement', \HVACB\Support\Assets::url( 'assets/js/hvacb-engagement.js' ), array(), \HVACB\Support\Assets::version( 'assets/js/hvacb-engagement.js' ), true );
		if ( ! in_array( $tab, array( 'transactional', 'engagement' ), true ) ) { return;
		}
		$messages = HVACB_PATH . 'assets/css/messages.css';
		$studio = HVACB_PATH . 'assets/css/email-studio.css';
		wp_enqueue_style( 'hvacb-messages', \HVACB\Support\Assets::url( 'assets/css/messages.css' ), array( 'hvacb-admin' ), file_exists( $messages ) ? (string) filemtime( $messages ) : HVACB_VERSION );
		wp_enqueue_style( 'hvacb-email-studio', \HVACB\Support\Assets::url( 'assets/css/email-studio.css' ), array( 'hvacb-messages' ), file_exists( $studio ) ? (string) filemtime( $studio ) : HVACB_VERSION );
	}

	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
	}

	public static function save(): void {
		self::guard();
		update_option( MarketingSync::SWITCHES, MarketingSwitches::from_form( wp_unslash( $_POST ) ), false );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'campaigns', 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Refresh one customer now instead of waiting. */
	public static function sync(): void {
		self::guard();
		$email = strtolower( trim( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) ) );
		if ( is_email( $email ) ) {
			MarketingSync::refresh( $email );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'campaigns', 'email' => rawurlencode( $email ), 'synced' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** What we know about one address, in the shape EligibilityRules expects. */
	private static function facts( string $email ): array {
		global $wpdb;
		$row   = $wpdb->get_row( $wpdb->prepare(
			'SELECT COUNT(*) AS n, MAX(email_verified) AS v, MAX(marketing_opt_in) AS o FROM ' . $wpdb->prefix . "hvacb_bookings WHERE customer_email = %s AND is_test = 0 AND status = 'success'", $email
		), ARRAY_A ) ?: array();
		$state = MarketingSync::state_for( $email );
		return array(
			'real_booking' => (int) ( $row['n'] ?? 0 ) > 0 && ! BookingRules::is_sentinel( $email ), 'sync_on' => MarketingSync::active(),
			'ticked' => ! empty( $row['o'] ), 'verified' => ! empty( $row['v'] ) || ! empty( $state['verified'] ),
			'in_mailerpress' => ! empty( $state['exists'] ), 'status' => (string) ( $state['status'] ?? '' ),
		);
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// The first tab is the one an owner uses most: the emails customers get.
		$tab = sanitize_key( (string) ( $_GET['tab'] ?? 'transactional' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $tab, array( 'audiences', 'advanced' ), true ) ) { $tab = 'intelligence';
		}
		// The engagement summary used to be its own page; it is a bar on every tab now.
		if ( 'engagement' === $tab ) { $tab = 'transactional';
		}
		if ( ! in_array( $tab, array( 'programs', 'intelligence', 'transactional', 'campaigns' ), true ) ) { $tab = 'transactional';
		}
		$programs_url = add_query_arg( array( 'page' => self::PAGE, 'tab' => 'programs' ), admin_url( 'admin.php' ) );
		$intelligence_url = add_query_arg( array( 'page' => self::PAGE, 'tab' => 'intelligence' ), admin_url( 'admin.php' ) );
		$transactional_url = add_query_arg( array( 'page' => self::PAGE, 'tab' => 'transactional' ), admin_url( 'admin.php' ) );
		$ico = array(
			'transactional' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>',
			'intelligence'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 3-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.3c2 .7 3.5 2.6 3.5 5.7"/></svg>',
			'programs'      => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11v2a1 1 0 0 0 1 1h2l6 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M16 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12"/></svg>',
		);
		$tabs = array(
			array( 'transactional', 'emails', __( 'Customer emails', 'hvacb' ), $transactional_url ),
			array( 'intelligence', 'groups', __( 'Customer groups', 'hvacb' ), $intelligence_url ),
			array( 'programs', 'campaigns', __( 'Promotional campaigns', 'hvacb' ), $programs_url ),
		);
		echo '<div class="wrap hvacb-admin hvacb-eng"><div class="hvacb-page-head"><h1 class="hve-title">' . esc_html__( 'Customer engagement', 'hvacb' ) . '</h1></div>';
		echo '<nav class="hve-tabs" aria-label="' . esc_attr__( 'Customer engagement areas', 'hvacb' ) . '">';
		foreach ( $tabs as $t ) {
			echo '<a class="hve-tab hve-tab--' . esc_attr( $t[1] ) . ( $t[0] === $tab ? ' is-active' : '' ) . '" href="' . esc_url( $t[3] ) . '"' . ( $t[0] === $tab ? ' aria-current="page"' : '' ) . '>'
				. $ico[ $t[0] ] . esc_html( $t[2] ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG markup above.
		}
		echo '</nav>';
		if ( in_array( $tab, array( 'transactional', 'intelligence', 'programs' ), true ) ) {
			EngagementPanel::render_bar();
		}
		if ( 'programs' === $tab ) {
			\HVACB\Marketing\CampaignsView::render();
			echo '</div>';
			return;
		}
		if ( 'intelligence' === $tab ) {
			\HVACB\Marketing\CustomerGroupsView::render();
			echo '</div>';
			return;
		}
		if ( 'transactional' === $tab ) {
			echo '<div class="hvacb-msgs">';
			if ( isset( $_GET['saved'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['saved'] ) ) ) {
				echo '<div class="hve-notice hve-notice--ok" role="status"><span class="hve-notice__text">' . esc_html__( 'Transactional email preferences saved.', 'hvacb' ) . '</span></div>';
			}
			$test = isset( $_GET['test'] ) ? sanitize_key( wp_unslash( $_GET['test'] ) ) : '';
			if ( 'ok' === $test ) {
				echo '<div class="hve-notice hve-notice--ok" role="status"><span class="hve-notice__text">' . esc_html__( 'The test message was accepted by WordPress. Check your inbox and spam folder; delivery is not confirmed.', 'hvacb' ) . '</span></div>';
			} elseif ( 'fail' === $test ) {
				echo '<div class="hve-notice hve-notice--bad" role="status"><span class="hve-notice__text">' . esc_html__( 'The site could not submit the test email. Review the sending configuration.', 'hvacb' ) . '</span></div>';
			}
			CustomerEmailsView::render();
			$delivery = isset( $_GET['panel'] ) && 'delivery' === sanitize_key( wp_unslash( $_GET['panel'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<p id="hvacb-delivery" class="hve-help">';
			if ( $delivery ) {
				echo esc_html__( 'Delivery check', 'hvacb' ) . ' &middot; <a href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'transactional' ), admin_url( 'admin.php' ) ) ) . '" class="hve-link">' . esc_html__( 'Close', 'hvacb' ) . '</a></p>';
				\HVACB\Admin\NotificationsPage::render_email_health();
			} else {
				echo esc_html__( 'Email not arriving?', 'hvacb' ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'transactional', 'panel' => 'delivery' ), admin_url( 'admin.php' ) ) . '#hvacb-delivery' ) . '" class="hve-link">' . esc_html__( 'Run a delivery check', 'hvacb' ) . '</a></p>';
			}
			echo '</div></div>';
			return;
		}
		// Preserved technical controls for an operator; never used by the owner program selector.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( ! MarketingSync::available() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Marketing is not switched on or not installed, so nothing is sent to it. The settings below apply once it is.', 'hvacb' ) . '</p></div>';
		}
		$on = MarketingSync::switches();
		echo '<p class="hvacb-sub">' . esc_html__( 'Your booking system tells Marketing who your customers are. You write and send the campaigns in Marketing. Only customers who agreed to offers receive them.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_marketing_save">';
		wp_nonce_field( self::NONCE );
		foreach ( MarketingSwitches::KEYS as $k => $m ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $k ) . '" value="1"' . checked( ! empty( $on[ $k ] ), true, false ) . '> <strong>' . esc_html( __( $m[0], 'hvacb' ) ) . '</strong></label><br><span class="description">' . esc_html( __( $m[1], 'hvacb' ) ) . '</span></p>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';

		$email = strtolower( trim( sanitize_email( rawurldecode( wp_unslash( $_GET['email'] ?? '' ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$engagement = \HVACB\Marketing\EngagementCoordinator::report();
		echo '<div class="hvacb-card"><h2>Connected delivery</h2><p>Reward eligibility and account messages are managed by HVACB. Marketing receives customer segmentation and delivers only marketing campaigns specifically selected and approved in Grow Your Business.</p>';
		foreach ( array( 'Win-Back marketing' => 'winback', 'Referral marketing' => 'referrals' ) as $label => $key ) {
			$check = $engagement['triggers'][ $key ] ?? array();
			echo '<p><strong>' . esc_html( $label ) . ':</strong> ' .
				esc_html( ! empty( $check['ready'] ) ? 'Approved workflow active' : 'No approved sending workflow' ) . '</p>';
		}
		echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'tab' => 'programs' ), admin_url( 'admin.php' ) ) ) . '">Open Grow Your Business</a></p></div>';
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Would this customer get a campaign?', 'hvacb' ) . '</h2><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="email" name="email" class="regular-text" required placeholder="' . esc_attr__( 'Customer email', 'hvacb' ) . '" value="' . esc_attr( $email ) . '"> <button class="button">' . esc_html__( 'Check', 'hvacb' ) . '</button></form>';
		if ( is_email( $email ) ) {
			$r = EligibilityRules::explain( self::facts( $email ) );
			$tone = array( 'yes' => 'success', 'waiting' => 'warning', 'no' => 'error' )[ $r['state'] ];
			echo '<div class="notice notice-' . esc_attr( $tone ) . ' inline"><p><strong>' . esc_html( __( $r['summary'], 'hvacb' ) ) . '</strong></p></div><ul>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			$mark = array( 'ok' => '✔', 'warn' => '…', 'no' => '✖', 'info' => '·' );
			foreach ( $r['lines'] as $l ) {
				echo '<li>' . esc_html( $mark[ $l[0] ] . ' ' . __( $l[1], 'hvacb' ) ) . '</li>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			}
			echo '</ul>';
			if ( isset( $_GET['synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				echo '<p class="description">' . esc_html__( 'Refreshed just now.', 'hvacb' ) . '</p>';
			}
			if ( MarketingSync::active() ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_marketing_sync"><input type="hidden" name="email" value="' . esc_attr( $email ) . '">';
				wp_nonce_field( self::NONCE );
				echo '<button class="button">' . esc_html__( 'Sync now', 'hvacb' ) . '</button></form>';
			}
		}
		echo '</div></div>';
	}


}
