<?php
namespace HVACB\Admin;

use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as StorefrontSettings;

defined( 'ABSPATH' ) || exit;

/**
 * The admin shell. For everyone on the team (administrators included, unless they switch to the technical
 * view) wp-admin shows one sidebar of sections in the business's own words, with the business's logo and
 * colours, and none of the products underneath: Bit CRM, FluentCart, MailerPress and myCred pages appear
 * as tabs of our sections. Nothing is removed or blocked: screens keep registering where they always did
 * (so every link and permission check still works) and the plugins' own menus are only left out of the
 * sidebar once WordPress has checked access to the page.
 */
final class Shell {
	const SEC_PREFIX = 'hvacb-sec-';
	const TECH_META  = 'hvacb_technical_view';
	const TECH_NONCE = 'hvacb_technical_view';

	/** @var array<string,array{label:string,icon:string,landing:string,tabs:array<string,string>}> */
	private static $visible = array();

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'build' ), 1000 );
		if ( class_exists( OwnerBridge::class ) ) { OwnerBridge::register();
		}
		add_action( 'admin_init', array( __CLASS__, 'keep_customers_out' ), 1 );
		add_action( 'admin_footer', array( __CLASS__, 'menu_button' ), 98 );
		add_action( 'admin_init', array( __CLASS__, 'open_dashboard' ), 2 );
		add_action( 'admin_head', array( __CLASS__, 'trim_sidebar' ), 1 );
		add_action( 'in_admin_header', array( __CLASS__, 'quiet_notices' ), 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_action( 'wp_before_admin_bar_render', array( __CLASS__, 'tidy_bar' ), PHP_INT_MAX );
		add_action( 'admin_footer', array( __CLASS__, 'mark_hash_tab' ), 99 );
		add_action( 'admin_post_hvacb_technical_view', array( __CLASS__, 'toggle_technical' ) );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ), 99 );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ), 99 );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'admin_title', array( __CLASS__, 'title' ), 99, 2 );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ), 99 );
		add_filter( 'update_footer', array( __CLASS__, 'footer_text' ), 99 );
	}

	// ---- who sees what ----------------------------------------------------

	private static function is_team(): bool {
		return current_user_can( 'hvacb_manage_bookings' ) || current_user_can( 'manage_options' );
	}

	private static function is_technical(): bool {
		return current_user_can( 'manage_options' ) && '1' === (string) get_user_meta( get_current_user_id(), self::TECH_META, true );
	}

	public static function business_view(): bool {
		return ShellRules::business_view( self::is_team(), current_user_can( 'manage_options' ), self::is_technical() );
	}

	/** Customers have no use for wp-admin: send them to the site. */
	public static function keep_customers_out(): void {
		global $pagenow;
		if ( ! is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() || in_array( $pagenow, array( 'admin-post.php', 'admin-ajax.php', 'async-upload.php' ), true ) ) { return;
		}
		if ( self::is_team() || current_user_can( 'edit_posts' ) ) { return;
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * wp-admin opens on the HVACB Dashboard, not WordPress's own. This covers /wp-admin/ typed in, a bookmark, and the
	 * page sign-in lands on. Only the plain WordPress dashboard (index.php) is redirected, so every other link, and any
	 * screen a plugin hangs under index.php (?page=...), is untouched. Someone who chose the technical view, or who
	 * cannot open the Dashboard, keeps WordPress's own dashboard.
	 */
	public static function open_dashboard(): void {
		global $pagenow;
		if ( 'index.php' !== $pagenow || ! is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() ) { return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method || isset( $_GET['page'] ) ) { return; // phpcs:ignore WordPress.Security.NonceVerification
		}		if ( ! current_user_can( 'hvacb_manage_bookings' ) || ! self::business_view() ) { return;
		}
		wp_safe_redirect( DashboardPage::url() );
		exit;
	}

	// ---- the sidebar --------------------------------------------------------

	/** Is the plugin page (a top-level menu of an installed plugin) there for this user? */
	private static function plugin_page_open( string $page ): bool {
		if ( class_exists( OwnerBridge::class ) && OwnerBridge::opens( $page ) ) { return true;
		}
		global $menu;
		foreach ( (array) $menu as $item ) {
			if ( isset( $item[2], $item[1] ) && $page === $item[2] ) { return current_user_can( $item[1] ) || current_user_can( 'manage_options' );
			}
		}
		return false;
	}

	/**
	 * The two numbers worth a glance without opening the Dashboard: bookings waiting for a yes, and items that need a
	 * person. They are the Dashboard's own counts (so they agree with it, and a team member sees only their own), kept
	 * for a minute so the sidebar costs almost nothing on every screen. A count can never break wp-admin.
	 *
	 * @return array{requests:int,attention:int}
	 */
	public static function nav_counts(): array {
		$key    = 'hvacb_nav_counts_' . get_current_user_id();
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['requests'], $cached['attention'] ) ) { return $cached;
		}
		$counts = array( 'requests' => 0, 'attention' => 0 );
		try {
			if ( \HVACB\Admin\Bookings\Scope::staff_id() ) {
				$counts = self::team_counts();
			} else {
				$facts  = DashboardPage::facts();
				$counts = array( 'requests' => (int) ( $facts['requests'] ?? 0 ), 'attention' => (int) ( $facts['attention'] ?? 0 ) );
			}
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] sidebar counts unavailable: ' . $e->getMessage() );
		}
		set_transient( $key, $counts, MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * A team member's own numbers, never the business-wide ones. Bookings: their jobs that need them to act (confirmed work
	 * to start, in progress, finished with a balance to collect, and in the shared queue the ones nobody has yet).
	 * Inbox: what their own Inbox lists under "Needs you".
	 *
	 * @return array{requests:int,attention:int}
	 */
	private static function team_counts(): array {
		global $wpdb;
		$scope = (int) \HVACB\Admin\Bookings\Scope::staff_id();
		if ( $scope < 1 || PHP_INT_MAX === $scope ) { return array( 'requests' => 0, 'attention' => 0 );
		}
		$table = $wpdb->prefix . 'hvacb_bookings';
		$today = current_time( 'Y-m-d' );
		$free  = "( b.staff_id IS NULL OR b.staff_id = 0 OR b.staff_source = 'suggested' )";
		$work  = $wpdb->prepare( "( b.staff_id = %d AND ( b.staff_source IS NULL OR b.staff_source <> 'suggested' ) AND ( ( b.fulfilment_status = 'not_started' AND ( b.appointment_date IS NULL OR b.appointment_date <= %s ) ) OR b.fulfilment_status = 'in_progress' OR ( b.fulfilment_status = 'completed' AND b.total_minor > b.paid_minor AND b.payment_state IN ( 'partial', 'unpaid' ) ) ) )", $scope, $today ); // phpcs:ignore WordPress.DB.PreparedSQL
		$take  = \HVACB\Admin\Bookings\Scope::shares_queue() ? " OR ( {$free} AND b.fulfilment_status = 'not_started' )" : '';
		$jobs  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} b WHERE b.is_test = 0 AND b.status = 'success' AND b.cancelled_at IS NULL AND b.is_enquiry = 0 AND b.confirmation_status = 'confirmed' AND ( {$work}{$take} )" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$needs = 0;
		try {
			$page  = \HVACB\Notifications\InboxQuery::page( get_current_user_id() );
			$needs = (int) ( $page['counts']['needs'] ?? 0 );
		} catch ( \Throwable $e ) {
			$needs = 0;
		}
		return array( 'requests' => $jobs, 'attention' => $needs );
	}

	/** A small count pill after a label; nothing at all when there is nothing to count. */
	private static function badge( int $n ): string {
		return $n > 0 ? ' <span class="hvacb-badge">' . ( $n > 99 ? '99+' : (string) $n ) . '</span>' : '';
	}

	/** Add one link-only sidebar entry per section. The pages themselves stay where they were registered. */
	public static function build(): void {
		if ( ! self::business_view() ) { return;
		}
		global $menu, $submenu;
		$openable = array();
		foreach ( (array) ( $submenu[ Menu::SLUG ] ?? array() ) as $item ) {
			if ( current_user_can( $item[1] ) ) { $openable[] = $item[2];
			}
		}
		foreach ( ShellRules::external() as $key => $e ) {
			if ( self::plugin_page_open( $e['page'] ) && ( current_user_can( $e['cap'] ) || current_user_can( 'manage_options' ) ) ) { $openable[] = $key;
			}
		}
		self::$visible = ShellRules::visible( $openable );
		$counts  = self::nav_counts();
		// Team members have no top bar, so signing out is the last item of the sidebar.
		$menu['1.99'] = array( esc_html__( 'Log out', 'hvacb' ), 'read', wp_logout_url(), esc_html__( 'Log out', 'hvacb' ), 'menu-top hvacb-logout', 'menu-hvacb-logout', 'dashicons-exit' );
		$tab_n   = array( 'hvacb' => $counts['requests'], 'hvacb-notifications' => $counts['attention'] ); // Bookings: waiting for a yes; Messages & alerts: needs a person
		$current = self::current_section();
		$n = 0;
		foreach ( self::$visible as $key => $sec ) {
			$slug = self::SEC_PREFIX . $key;
			$n++;
			$sum = 0;
			foreach ( $sec['tabs'] as $tab => $label ) { $sum += (int) ( $tab_n[ $tab ] ?? 0 );
			}
			// the section the screen belongs to is marked in the page itself, so the sidebar is right from the first paint
			$class = $key === $current ? 'menu-top hvacb-active' : 'menu-top';
			$menu[ '1.' . $n ] = array( esc_html( $sec['label'] ) . self::badge( $sum ), 'read', $slug, esc_html( $sec['label'] ), $class, 'menu-' . $slug, $sec['icon'] );
			$subs = array();
			foreach ( $sec['tabs'] as $tab => $label ) {
				$subs[] = array( esc_html( $label ) . self::badge( (int) ( $tab_n[ $tab ] ?? 0 ) ), 'read', ShellRules::tab_url( $tab, $key ) );
			}
			$submenu[ $slug ] = $subs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	/** Once access to the page is checked, leave every other top-level menu out of the sidebar. */
	public static function trim_sidebar(): void {
		if ( ! self::business_view() ) { return;
		}
		global $menu;
		foreach ( (array) $menu as $item ) {
			if ( isset( $item[2] ) && 0 !== strpos( (string) $item[2], self::SEC_PREFIX ) && 'menu-hvacb-logout' !== ( $item[5] ?? '' ) ) { remove_menu_page( $item[2] );
			}
		}
	}

	private static function current_page(): string {
		return isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** The section the screen being shown belongs to, '' when none. */
	private static function current_section(): string {
		$page = self::current_page();
		$key  = ShellRules::section_of( $page );
		if ( '' !== $key ) { return $key;
		}
		$hint = isset( $_GET['hvsec'] ) ? sanitize_key( wp_unslash( $_GET['hvsec'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return ShellRules::section_for_page( $page, $hint );
	}

	public static function parent_file( $parent ) {
		$key = self::current_section();
		return ( '' !== $key && isset( self::$visible[ $key ] ) && self::business_view() ) ? self::SEC_PREFIX . $key : $parent;
	}

	public static function submenu_file( $file ) {
		$key = self::current_section();
		if ( '' === $key || ! isset( self::$visible[ $key ] ) || ! self::business_view() ) { return $file;
		}
		$page = self::current_page();
		$tab  = isset( self::$visible[ $key ]['tabs'][ $page ] ) ? $page : ShellRules::tab_for_page( $page, $key );
		return '' !== $tab ? ShellRules::tab_url( $tab, $key ) : $file;
	}

	/** Plugin pages change screen with a #route, which WordPress cannot see: light up the matching entry in the browser. */
	public static function mark_hash_tab(): void {
		if ( ! self::business_view() || '' === self::current_section() || '' !== ShellRules::section_of( self::current_page() ) ) { return;
		}
		echo '<script id="hvacb-hash-tab">(function(){var m=document.querySelector("#adminmenu li.wp-has-current-submenu .wp-submenu, #adminmenu li.hvacb-active .wp-submenu");if(!m)return;function mark(){var h=location.hash||"",best=null,bl=-1;m.querySelectorAll("li a").forEach(function(a){var i=a.href.indexOf("#");if(i<0)return;var t=a.href.slice(i);if(h.indexOf(t)!==0||t.length<=bl)return;best=a;bl=t.length;});if(!best)return;m.querySelectorAll("li").forEach(function(li){li.classList.remove("current");});m.querySelectorAll("a").forEach(function(a){a.classList.remove("current");});best.classList.add("current");best.parentNode.classList.add("current");}mark();window.addEventListener("hashchange",mark);})();</script>';
	}

	// ---- look and feel ------------------------------------------------------

	public static function body_class( $classes ) {
		if ( ! self::business_view() ) { return $classes;
		}
		return $classes . ' hvacb-business-admin' . ( is_admin_bar_showing() ? '' : ' hvacb-no-bar' );
	}

	public static function assets(): void {
		if ( ! self::business_view() ) { return;
		}
		$file = HVACB_PATH . 'assets/css/admin-shell.css';
		wp_enqueue_style( 'hvacb-admin-shell', \HVACB\Support\Assets::url( 'assets/css/admin-shell.css' ), array(), file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION );
		$js = HVACB_PATH . 'assets/js/admin-shell.js';
		wp_enqueue_script( 'hvacb-admin-shell', \HVACB\Support\Assets::url( 'assets/js/admin-shell.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : HVACB_VERSION, true );
		$nav = HVACB_PATH . 'assets/js/admin-nav.js';
		wp_enqueue_script( 'hvacb-admin-nav', \HVACB\Support\Assets::url( 'assets/js/admin-nav.js' ), array(), file_exists( $nav ) ? (string) filemtime( $nav ) : HVACB_VERSION, true );
		$brand = Brand::get();
		$vars  = AdminTheme::css_vars( StorefrontSettings::colors() );
		$name  = addcslashes( $brand['name'], "\"\\\n\r" );
		$css   = 'body.hvacb-business-admin,body.hvacb-business-admin .hvacb-admin{' . $vars . '}'; // our own screens read --hv-accent too
		// Top-left of the sidebar is the platform's own mark, not the customer's business (the business name stays in the browser tab).
		// Open sidebar: the full Gatiy logo (white version, for the dark sidebar). Folded sidebar is too narrow for it, so it shows nothing there.
		// White-label installs can change the logo with this filter.
		$mark = (array) apply_filters( 'hvacb_admin_mark', array( 'url' => HVACB_URL . 'assets/images/gatiy-logo-white.svg' ) );
		$mark = array( 'url' => (string) ( $mark['url'] ?? '' ) );
		if ( '' !== $mark['url'] ) {
			$css .= 'body.hvacb-business-admin #adminmenu:before{content:"";display:block;box-sizing:border-box;height:46px;margin:14px 14px 12px;background-image:url("' . esc_url_raw( $mark['url'] ) . '");background-repeat:no-repeat;background-size:contain;background-position:left center}';
			$css .= 'body.hvacb-business-admin.folded #adminmenu:before{background-image:none;height:12px;margin:8px 0}';
		}
		wp_add_inline_style( 'hvacb-admin-shell', $css );
	}

	/** Browser tab: "Page ‹ Business name", never the name of a product underneath. */
	public static function title( $admin_title, $title ) {
		if ( ! self::business_view() ) { return $admin_title;
		}
		$name = Brand::get()['name'];
		return ( $title ? $title . ' ‹ ' : '' ) . $name;
	}

	public static function footer_text( $text ) {
		return self::business_view() ? '' : $text;
	}

	/** Upgrade banners and licence nags from the other plugins have no place in the business's screens. */
	public static function quiet_notices(): void {
		if ( ! self::business_view() ) { return;
		}
		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' ) as $hook ) { remove_all_actions( $hook );
		}
	}

	/** The top bar keeps only the menu button on phones, a link to the site and the account menu. */
	public static function tidy_bar(): void {
		global $wp_admin_bar;
		if ( ! $wp_admin_bar instanceof \WP_Admin_Bar ) { return;
		}
		$admin = current_user_can( 'manage_options' );
		if ( $admin ) {
			$on = self::is_technical();
			$wp_admin_bar->add_node( array(
				'id' => 'hvacb-technical', 'parent' => 'user-actions',
				'title' => $on ? esc_html__( 'Back to business view', 'hvacb' ) : esc_html__( 'Technical view', 'hvacb' ),
				'href' => wp_nonce_url( admin_url( 'admin-post.php?action=hvacb_technical_view' ), self::TECH_NONCE ),
			) );
		}
		if ( ! is_admin() || ! self::business_view() ) { return;
		}
		$keep = array( 'root-default', 'menu-toggle', 'top-secondary', 'my-account', 'user-actions', 'user-info', 'edit-profile', 'logout', 'hvacb-technical', 'hvacb-site' );
		foreach ( $wp_admin_bar->get_nodes() as $node ) {
			if ( ! in_array( $node->id, $keep, true ) ) { $wp_admin_bar->remove_node( $node->id );
			}
		}
		$wp_admin_bar->add_node( array( 'id' => 'hvacb-site', 'parent' => 'top-secondary', 'title' => esc_html__( 'Visit website', 'hvacb' ), 'href' => home_url( '/' ), 'meta' => array( 'target' => '_blank', 'rel' => 'noopener' ) ) );
		$me = $wp_admin_bar->get_node( 'my-account' );
		if ( $me ) {
			$wp_admin_bar->add_node( array( 'id' => 'my-account', 'title' => '<span class="display-name">' . esc_html( wp_get_current_user()->display_name ) . '</span>' . get_avatar( get_current_user_id(), 26 ) ) );
		}
	}

	/** With no top bar there is no WordPress menu button on phones, so this one does the same job (opens and closes the sidebar). */
	public static function menu_button(): void {
		if ( ! self::business_view() || is_admin_bar_showing() ) { return;
		}
		echo '<button type="button" id="hvacb-menu-toggle" aria-controls="adminmenumain" aria-expanded="false"><span class="screen-reader-text">' . esc_html__( 'Menu', 'hvacb' ) . '</span><span class="dashicons dashicons-menu" aria-hidden="true"></span></button>';
		echo '<script>(function(){var b=document.getElementById("hvacb-menu-toggle"),w=document.getElementById("wpwrap");if(!b||!w)return;b.addEventListener("click",function(){var o=w.classList.toggle("wp-responsive-open");b.setAttribute("aria-expanded",o?"true":"false");});})();</script>';
	}

	public static function toggle_technical(): void {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::TECH_NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		update_user_meta( get_current_user_id(), self::TECH_META, self::is_technical() ? '0' : '1' );
		wp_safe_redirect( admin_url( self::is_technical() ? 'index.php' : 'admin.php?page=' . DashboardPage::PAGE ) );
		exit;
	}
}
