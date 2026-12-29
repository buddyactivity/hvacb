<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The team app (Business Owner, Manager, Staff) as an installed phone app.
 *
 * An installed app has no browser bar and, on iPhone, no back button, so every screen must offer a way out.
 *  - Start: the app opens through /?hvacb_app_start=team, which sends a signed-in team member to a screen their role can
 *    open (never a fixed page they might not be allowed to see) and a signed-out person to sign in first.
 *  - Bar: inside the installed app only, every back-office screen shows a small bottom bar (Back, Home, Refresh).
 *    It is plain HTML, so it also appears on a screen whose own content failed to draw.
 *  - Errors: a "you are not allowed" or "something went wrong" page gets the same Back and Home buttons.
 * Nothing here changes who may open what; it only makes sure nobody is left stranded. Customers are not affected.
 */
final class TeamApp {
	const START = 'hvacb_app_start';

	/** @var string Markup for the recovery bar, built before output buffering starts (WordPress is still fully loaded then). */
	private static $recovery = '';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'start' ), 1 );
		add_filter( 'wp_die_handler', array( __CLASS__, 'die_handler' ), 99 );
		add_action( 'admin_footer', array( __CLASS__, 'app_bar' ), 100 );
		add_action( 'login_footer', array( __CLASS__, 'remember_login' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'mobile_css' ), 1001 );
		add_action( 'admin_footer', array( __CLASS__, 'mobile_js' ), 101 );
	}

	/** The address the installed team app opens. */
	public static function start_url(): string {
		return add_query_arg( self::START, 'team', home_url( '/' ) );
	}

	/** A screen this person can open: the Dashboard for the team, WordPress's own for an administrator, the website otherwise. */
	public static function landing_url(): string {
		if ( current_user_can( 'hvacb_manage_bookings' ) && class_exists( '\HVACB\Admin\DashboardPage' ) ) {
			return \HVACB\Admin\DashboardPage::url();
		}
		if ( current_user_can( 'hvacb_manage_bookings' ) ) {
			return admin_url( 'admin.php?page=hvacb' );
		}
		return current_user_can( 'manage_options' ) ? admin_url() : home_url( '/' );
	}

	public static function start(): void {
		if ( ! isset( $_GET[ self::START ] ) || wp_doing_ajax() || wp_doing_cron() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::start_url() ) );
			exit;
		}
		wp_safe_redirect( self::landing_url() );
		exit;
	}

	/** Phone only: tables that have column headings show each row as a labelled card (the labels are copied from the headings). */
	public static function mobile_js(): void {
		if ( ! self::team_view() || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			return;
		}
		echo '<script>';
		echo <<<'HVJS'
(function(){
if(!window.matchMedia||!window.matchMedia("(max-width:782px)").matches)return;
var skip=".hvacb-bookings-table,.hvacb-team-table,.hvacb-narrow,.hvacb-bp-table,.hvacb-lines,.form-table";
document.querySelectorAll(".hvacb-admin table").forEach(function(t){
if(t.matches(skip)||t.closest(".hvacb-bp"))return;
var hr=t.querySelector("thead tr");if(!hr)return;
var heads=[].map.call(hr.children,function(c){return (c.textContent||"").replace(/\s+/g," ").trim();});
if(heads.length<2)return;
t.classList.add("hvacb-m-cards");
t.querySelectorAll("tbody tr").forEach(function(r){
var cells=r.children;if(cells.length!==heads.length)return;
[].forEach.call(cells,function(c,i){
if(heads[i]&&!c.hasAttribute("data-label")){c.setAttribute("data-label",heads[i]);}
if(c.querySelector("input[type=checkbox],input[type=radio]")&&(c.textContent||"").trim().length<3){c.classList.add("hvm-inline");}
});
});
});
})();
HVJS;
		echo '</script>';
	}

	/** Phone layouts for the back-office screens (one stylesheet, one section per screen). Phones only, team business view only. */
	public static function mobile_css(): void {
		$f = HVACB_PATH . 'assets/css/admin-mobile.css';
		if ( ! self::team_view() || ! is_readable( $f ) ) {
			return;
		}
		wp_enqueue_style( 'hvacb-admin-mobile', HVACB_URL . 'assets/css/admin-mobile.css', array(), (string) filemtime( $f ), 'screen and (max-width: 782px)' );
	}

	/**
	 * The installed app signs in from the login page. Without "Remember me" the browser forgets the sign-in when the app is closed,
	 * so every opening showed the login page. Tick it there (the person can still untick it).
	 */
	public static function remember_login(): void {
		$to = isset( $_REQUEST['redirect_to'] ) ? (string) wp_unslash( $_REQUEST['redirect_to'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		if ( false === strpos( $to, self::START ) ) {
			return;
		}
		echo '<script>(function(){var c=document.getElementById("rememberme");if(c){c.checked=true;}})();</script>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Is this a team member looking at a back-office screen (not an administrator in the technical view)? */
	private static function team_view(): bool {
		return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) && ! ( current_user_can( 'manage_options' ) && '1' === (string) get_user_meta( get_current_user_id(), \HVACB\Admin\Shell::TECH_META, true ) );
	}

	private static function css(): string {
		return '.hvacb-appbar{position:fixed;left:0;right:0;bottom:0;z-index:100000;display:flex;gap:8px;padding:8px 10px calc(8px + env(safe-area-inset-bottom));background:#fff;border-top:1px solid #d7dde3;box-shadow:0 -4px 14px rgba(16,24,40,.08)}'
			. '.hvacb-appbar a,.hvacb-appbar button{flex:1 1 0;min-height:46px;display:flex;align-items:center;justify-content:center;font:600 15px/1.2 system-ui,-apple-system,sans-serif;color:#103b55;background:#f3f6f9;border:1px solid #c9d3dc;border-radius:10px;text-decoration:none;cursor:pointer;padding:0 10px}'
			. '.hvacb-appbar a:focus-visible,.hvacb-appbar button:focus-visible{outline:3px solid #2774d8;outline-offset:2px}'
			. '.hvacb-appbar[hidden]{display:none}';
	}

	/** Back, Home, Refresh. Back falls back to Home when there is nothing to go back to. */
	private static function bar_html( bool $hidden ): string {
		$home = esc_url( self::landing_url() );
		return '<nav class="hvacb-appbar" id="hvacb-appbar"' . ( $hidden ? ' hidden' : '' ) . ' aria-label="' . esc_attr__( 'App navigation', 'hvacb' ) . '">'
			. '<a href="' . $home . '" data-hvacb-back>&larr; ' . esc_html__( 'Back', 'hvacb' ) . '</a>'
			. '<a href="' . $home . '">' . esc_html__( 'Home', 'hvacb' ) . '</a>'
			. '<button type="button" data-hvacb-reload>' . esc_html__( 'Refresh', 'hvacb' ) . '</button></nav>';
	}

	private static function bar_js(): string {
		return 'var b=document.getElementById("hvacb-appbar");if(b){var bk=b.querySelector("[data-hvacb-back]"),rl=b.querySelector("[data-hvacb-reload]");'
			. 'if(bk)bk.addEventListener("click",function(e){if(window.history.length>1){e.preventDefault();window.history.back();}});'
			. 'if(rl)rl.addEventListener("click",function(){window.location.reload();});}';
	}

	/** The three screens every team member opens most. Current one is marked. */
	private static function tabs(): array {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cur  = '';
		if ( 'hvacb-dashboard' === $page ) {
			$cur = 'today';
		} elseif ( 'hvacb-inbox' === $page ) {
			$cur = 'inbox';
		} elseif ( 'hvacb' === $page || 0 === strpos( $page, 'hvacb-booking' ) ) {
			$cur = 'bookings';
		}
		$n = array( 'requests' => 0, 'attention' => 0 );
		if ( method_exists( '\HVACB\Admin\Shell', 'nav_counts' ) ) {
			$n = \HVACB\Admin\Shell::nav_counts();
		}
		return array(
			array( 'today', __( 'Today', 'hvacb' ), \HVACB\Admin\DashboardPage::url(), 'dashicons-calendar-alt', 'today' === $cur, 0 ),
			array( 'bookings', __( 'Bookings', 'hvacb' ), admin_url( 'admin.php?page=hvacb' ), 'dashicons-list-view', 'bookings' === $cur, (int) $n['requests'] ),
			array( 'inbox', __( 'Inbox', 'hvacb' ), admin_url( 'admin.php?page=hvacb-inbox' ), 'dashicons-email-alt', 'inbox' === $cur, (int) $n['attention'] ),
		);
	}

	private static function tabbar_css(): string {
		return <<<'CSS'
.hvacb-tabbar{display:none}
@media (max-width:782px),(min-width:783px) and (max-width:1400px) and (pointer:coarse),(min-width:783px) and (max-width:1400px) and (display-mode:standalone){
.hvacb-tabbar{display:flex;position:fixed;left:0;right:0;bottom:0;z-index:99990;background:#fff;border-top:1px solid #d7dde3;box-shadow:0 -4px 14px rgba(16,24,40,.08);padding:4px 4px calc(4px + env(safe-area-inset-bottom))}
.hvacb-tabbar .hvacb-tab{flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:54px;padding:2px;border:0;background:none;border-radius:10px;font:600 12px/1.2 system-ui,-apple-system,sans-serif;color:#50575e;text-decoration:none;cursor:pointer}
.hvacb-tabbar .hvacb-tab[hidden]{display:none}
.hvacb-tabbar .dashicons{width:24px;height:24px;font-size:24px}
.hvacb-tabbar .hvacb-tab.is-on{color:var(--hv-accent,#2271B1);background:rgba(34,113,177,.08)}
.hvacb-tabbar .hvacb-tab{position:relative}
.hvacb-tabbar .hvacb-tab.is-loading .dashicons{visibility:hidden}
.hvacb-tabbar .hvacb-tab.is-loading:before{content:"";position:absolute;top:9px;left:50%;width:18px;height:18px;margin-left:-9px;box-sizing:border-box;border:3px solid rgba(34,113,177,.25);border-top-color:var(--hv-accent,#2271B1);border-radius:50%;animation:hvspin .7s linear infinite}
@keyframes hvspin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.hvacb-tabbar .hvacb-tab.is-loading:before{animation:none}}
body.hvacb-tab-busy #wpbody{opacity:.55;transition:opacity .15s}
.hvacb-tabbar .hvacb-tab-badge{position:absolute;top:2px;left:calc(50% + 6px);min-width:18px;height:18px;padding:0 5px;box-sizing:border-box;border-radius:9px;background:#d63638;color:#fff;font:700 11px/18px system-ui,-apple-system,sans-serif;text-align:center}
.hvacb-tabbar .hvacb-tab:focus-visible{outline:3px solid #2774d8;outline-offset:-2px}
body.hvacb-has-tabbar #wpwrap{padding-bottom:calc(64px + env(safe-area-inset-bottom))}
body.hvacb-has-tabbar #adminmenuwrap{padding-bottom:90px}
}
/* on a tablet the sidebar is already on screen, so the More button (which opens it) is not needed */
@media (min-width:783px){.hvacb-tabbar .hvacb-tab[data-hvacb-more]{display:none}}
CSS;
	}

	private static function tabbar_js(): string {
		return <<<'JS'
(function(){if(window.top!==window.self)return;var b=document.getElementById("hvacb-tabbar");if(!b)return;document.body.classList.add("hvacb-has-tabbar");
var s=(window.matchMedia&&window.matchMedia("(display-mode: standalone)").matches)||window.navigator.standalone===true;
var bk=b.querySelector("[data-hvacb-back]");if(bk&&s){bk.hidden=false;bk.addEventListener("click",function(e){if(window.history.length>1){e.preventDefault();window.history.back();}});}
var m=b.querySelector("[data-hvacb-more]"),w=document.getElementById("wpwrap");
if(m&&w){m.addEventListener("click",function(e){e.preventDefault();var t=document.getElementById("wp-admin-bar-menu-toggle")||document.getElementById("hvacb-menu-toggle");var was=w.classList.contains("wp-responsive-open");if(t){(t.querySelector("a")||t).click();}else{w.classList.toggle("wp-responsive-open");}setTimeout(function(){if(t&&w.classList.contains("wp-responsive-open")===was){w.classList.toggle("wp-responsive-open");}m.setAttribute("aria-expanded",w.classList.contains("wp-responsive-open")?"true":"false");},60);});}
var tl=b.querySelectorAll("a.hvacb-tab");function clr(){var l=b.querySelectorAll(".is-loading");for(var i=0;i<l.length;i++){l[i].classList.remove("is-loading");}document.body.classList.remove("hvacb-tab-busy");}
for(var j=0;j<tl.length;j++){(function(a){a.addEventListener("click",function(e){if(e.metaKey||e.ctrlKey||e.shiftKey||e.button>0)return;clr();a.classList.add("is-loading");document.body.classList.add("hvacb-tab-busy");setTimeout(clr,15000);});})(tl[j]);}
window.addEventListener("pageshow",clr);
})();
JS;
	}

	private static function tabbar_html(): string {
		$html = '<nav class="hvacb-tabbar" id="hvacb-tabbar" aria-label="' . esc_attr__( 'App navigation', 'hvacb' ) . '">';
		$html .= '<a class="hvacb-tab" href="' . esc_url( self::landing_url() ) . '" data-hvacb-back hidden><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span>' . esc_html__( 'Back', 'hvacb' ) . '</span></a>';
		foreach ( self::tabs() as $t ) {
			$html .= '<a class="hvacb-tab' . ( $t[4] ? ' is-on' : '' ) . '" href="' . esc_url( $t[2] ) . '"' . ( $t[4] ? ' aria-current="page"' : '' ) . '><span class="dashicons ' . esc_attr( $t[3] ) . '" aria-hidden="true"></span><span>' . esc_html( $t[1] ) . '</span>' . ( ! empty( $t[5] ) ? '<span class="hvacb-tab-badge">' . ( $t[5] > 99 ? '99+' : (string) (int) $t[5] ) . '</span>' : '' ) . '</a>';
		}
		$html .= '<button type="button" class="hvacb-tab" data-hvacb-more aria-expanded="false"><span class="dashicons dashicons-menu" aria-hidden="true"></span><span>' . esc_html__( 'More', 'hvacb' ) . '</span></button></nav>';
		return $html;
	}

	/** On a phone, every back-office screen carries one bottom bar: Back (installed app only), Today, Bookings, Inbox, More (opens the full menu). */
	public static function app_bar(): void {
		if ( ! self::team_view() || wp_doing_ajax() || ( defined( 'IFRAME_REQUEST' ) && IFRAME_REQUEST ) || ! class_exists( '\HVACB\Admin\DashboardPage' ) ) {
			return;
		}
		echo '<style id="hvacb-tabbar-css">' . self::tabbar_css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::tabbar_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		echo '<script>' . self::tabbar_js() . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Wraps WordPress's error screen so a signed-in team member always gets Back and Home. The markup is prepared now;
	 * the output callback only inserts it before </body>.
	 *
	 * @param callable|string $handler The handler WordPress was going to use.
	 */
	public static function die_handler( $handler ) {
		return static function ( $message, $title = '', $args = array() ) use ( $handler ) {
			try {
				if ( function_exists( 'is_user_logged_in' ) && function_exists( 'current_user_can' ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
					&& ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) && is_user_logged_in() && ( current_user_can( 'hvacb_manage_bookings' ) || ( function_exists( 'is_admin' ) && is_admin() ) ) ) {
					self::$recovery = '<style id="hvacb-recover-css">' . self::css() . 'body{padding-bottom:90px!important}</style>' . self::bar_html( false )
						. '<script>(function(){' . self::bar_js() . '})();</script>';
					ob_start( array( __CLASS__, 'add_recovery' ) );
				}
			} catch ( \Throwable $e ) {
				self::$recovery = '';
			}
			return call_user_func( $handler, $message, $title, $args );
		};
	}

	/** Output callback: insert the prepared bar before the last </body>. Never throws, never calls WordPress. */
	public static function add_recovery( $html ) {
		if ( ! is_string( $html ) || '' === self::$recovery || false !== strpos( $html, 'id="hvacb-appbar"' ) ) { return $html;
		}
		$pos = strripos( $html, '</body>' );
		return false === $pos ? $html : substr( $html, 0, $pos ) . self::$recovery . substr( $html, $pos );
	}
}
