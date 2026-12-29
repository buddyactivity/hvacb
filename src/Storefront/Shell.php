<?php
namespace HVACB\Storefront;

use HVACB\Frontend\BookingForm;

defined( 'ABSPATH' ) || exit;

/**
 * Storefront bootstrap: the [hvacb_storefront] shortcode, the full-canvas page template (no theme
 * header, footer or sidebar), styles and script, and the menus shared by the desktop sidebar and
 * the phone tab bar.
 */
final class Shell {
	const SHORTCODE = 'hvacb_storefront';

	private static $owns    = null;
	private static $printed = false;

	public static function boot(): void {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ), 99 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 11 );
		Pages::boot();
		Home::boot();
		MemberController::boot();
	}

	/** True when the current front-end request is a page that carries the storefront shortcode. */
	public static function owns_request(): bool {
		if ( null !== self::$owns ) {
			return self::$owns;
		}
		if ( is_admin() || ! did_action( 'wp' ) ) {
			return false; // too early to know; do not remember a negative answer
		}
		self::$owns = false;
		if ( is_singular( 'page' ) ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post && has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
				self::$owns = true;
			}
		}
		return self::$owns;
	}

	public static function template_include( $template ) {
		if ( self::owns_request() ) {
			$file = HVACB_PATH . 'templates/storefront/canvas.php';
			if ( is_readable( $file ) ) {
				return $file;
			}
		}
		return $template;
	}

	public static function body_class( $classes ) {
		if ( ! self::owns_request() ) {
			return $classes;
		}
		$classes[] = 'hvx-body';
		if ( ! empty( Brand::get()['logo_wide'] ) ) {
			$classes[] = 'hvx-wide-logo'; // a wide wordmark logo is shown on its own, without the name beside it
		}
		return $classes;
	}

	/** Plugin version plus the file's modified time, so a changed file is never served from an old cache. */
	private static function version( string $relative ): string {
		$path = HVACB_PATH . $relative;
		return HVACB_VERSION . ( is_readable( $path ) ? '.' . (int) filemtime( $path ) : '' );
	}

	public static function enqueue(): void {
		if ( ! self::owns_request() ) {
			return;
		}
		// FluentCart's own buttons (retail and subscription items) need its scripts loaded before wp_head.
		if ( class_exists( '\FluentCart\App\Modules\Templating\AssetLoader' ) ) {
			\FluentCart\App\Modules\Templating\AssetLoader::loadSingleProductAssets();
		}
		BookingForm::enqueue();
		wp_enqueue_style( 'hvacb-storefront', \HVACB\Support\Assets::url( 'assets/css/storefront.css' ), array(), self::version( 'assets/css/storefront.css' ) );
		wp_add_inline_style( 'hvacb-storefront', '.hvx{' . Palettes::css_vars( Settings::colors() ) . '}' );
		wp_enqueue_script( 'hvacb-storefront', \HVACB\Support\Assets::url( 'assets/js/storefront.js' ), array(), self::version( 'assets/js/storefront.js' ), true );
		wp_localize_script( 'hvacb-storefront', 'hvxConfig', array(
			'api'       => esc_url_raw( rest_url( HVACB_REST_NAMESPACE . '/' ) ),
			'nonce'     => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'earnPct'   => (float) Rewards::earn_pct(), // percent of a booking earned as points (0 = not per amount); drives the cart bar hint
			'pointWord' => Rewards::enabled() ? Rewards::pointword() : 'pts',
			'scratchOn' => Rewards::enabled() && \HVACB\Loyalty\ScratchService::in_use(),
			'i18n'      => self::script_strings(),
		) );
	}

	/** Interface text the script prints, so it is translated like the rest of the plugin. */
	private static function script_strings(): array {
		return array(
			'goodMorning'   => __( 'Good morning', 'hvacb' ),
			'goodAfternoon' => __( 'Good afternoon', 'hvacb' ),
			'goodEvening'   => __( 'Good evening', 'hvacb' ),
			'whatToday'     => __( 'What do you need today?', 'hvacb' ),
			'yourRewards'   => __( 'YOUR REWARDS', 'hvacb' ),
			'startEarning'  => __( 'START EARNING TODAY', 'hvacb' ),
			'noPlans'       => __( 'You do not have any yet.', 'hvacb' ),
			'recent'        => __( 'Recent activity', 'hvacb' ),
			'myRewards'     => __( 'Your rewards', 'hvacb' ),
			'noRewards'     => __( 'Rewards you claim will show here.', 'hvacb' ),
			'pointsActivity' => __( 'Points activity', 'hvacb' ),
			'noActivity'    => __( 'Your points activity will show here after your first visit.', 'hvacb' ),
			'code'          => __( 'Code', 'hvacb' ),
			'openRewards'   => __( 'Open my rewards', 'hvacb' ),
			'useUpTo'       => __( 'Use up to', 'hvacb' ),
			'onNextOrder'   => __( 'on your next order', 'hvacb' ),
			'toUnlock'      => __( 'to unlock', 'hvacb' ),
			'topReward'     => __( 'You have reached every reward.', 'hvacb' ),
			'your'          => __( 'YOUR', 'hvacb' ),
			'worth'         => __( 'worth', 'hvacb' ),
			'to'            => __( 'to', 'hvacb' ),
			'of'            => __( 'of', 'hvacb' ),
			'left'          => __( 'left', 'hvacb' ),
			'until'         => __( 'Until', 'hvacb' ),
			'expired'       => __( 'Expired', 'hvacb' ),
			'endsToday'     => __( 'Ends today', 'hvacb' ),
			'endsInDay'     => __( 'Ends in 1 day', 'hvacb' ),
			/* translators: %d: number of days */
			'endsInDays'    => __( 'Ends in %d days', 'hvacb' ),
			'linkCopied'    => __( 'Link copied.', 'hvacb' ),
			'earnHint'      => __( 'earn', 'hvacb' ),
			'viewCart'      => __( 'View cart', 'hvacb' ),
		);
	}

	public static function home_url(): string {
		$u = Settings::page_url( 'home' );
		return $u ? $u : home_url( '/' );
	}

	/** Where Sign in leads: the client portal, unless a site filters it. */
	public static function signin_url(): string {
		return (string) apply_filters( 'hvacb_storefront_signin_url', home_url( '/bit-crm/portal/' ) );
	}

	public static function shortcode( $atts = array() ): string {
		if ( self::$printed ) {
			return ''; // one storefront per page
		}
		self::$printed = true;
		$brand = Brand::get();
		$menu  = self::menu();
		$more  = self::more_links();
		$body  = (string) apply_filters( 'hvacb_storefront_body', '', is_array( $atts ) ? $atts : array() );
		$side  = array(
			'hours'   => Hours::status(),
			'guest'   => Rewards::enabled() ? Rewards::guest_card() : null,
			'rewards' => Settings::page_url( 'rewards' ),
			'signin'  => self::signin_url(),
		);
		$cart = BookingForm::sheet();
		ob_start();
		include HVACB_PATH . 'templates/storefront/shell.php';
		return (string) ob_get_clean();
	}

	/** Navigation shared by the desktop sidebar and the phone tab bar. An entry with neither a page nor an action is left out. */
	public static function menu(): array {
		$page  = static function ( $key, $fallback ) {
			$u = Settings::page_url( $key );
			return $u ? $u : $fallback;
		};
		$items = array(
			array( 'key' => 'home', 'label' => __( 'Home', 'hvacb' ), 'url' => $page( 'home', home_url( '/' ) ) ),
			array( 'key' => 'about', 'label' => __( 'About us', 'hvacb' ), 'url' => $page( 'about', '' ) ),
			array( 'key' => 'rate', 'label' => __( 'Rate Us', 'hvacb' ), 'url' => Brand::get()['review_url'] ),
			array( 'key' => 'rewards', 'label' => __( 'Rewards', 'hvacb' ), 'url' => $page( 'rewards', '' ) ),
			array( 'key' => 'more', 'label' => __( 'More', 'hvacb' ), 'url' => '', 'action' => 'more' ),
		);
		if ( ! Rewards::enabled() ) {
			$items = array_values( array_filter( $items, static function ( $i ) { return 'rewards' !== $i['key']; } ) );
		}
		return array_values( array_filter( $items, static function ( $i ) {
			return ! empty( $i['url'] ) || ! empty( $i['action'] );
		} ) );
	}

	/** The More panel: Contact Us, Refer Us, Client Portal, Business Login and the "Get This for Your Business" link that promotes HVACB. */
	public static function more_links(): array {
		$s     = Settings::all();
		$links = array(
			array( 'key' => 'contact', 'label' => __( 'Contact Us', 'hvacb' ), 'url' => Settings::page_url( 'contact' ) ),
			array( 'key' => 'plans', 'label' => \HVACB\Core\TerminologyRegistry::plural( 'plan' ), 'url' => \HVACB\Plans\PlanService::enabled() ? Settings::page_url( 'plans' ) : '' ),
			array( 'key' => 'refer', 'label' => __( 'Refer Us', 'hvacb' ), 'url' => '', 'action' => 'refer' ),
			array( 'key' => 'portal', 'label' => 'publish' === get_post_status( (int) get_option( \HVACB\Account\Account::OPTION, 0 ) ) ? __( 'My account', 'hvacb' ) : __( 'Client Portal', 'hvacb' ), 'url' => self::signin_url() ),
			// Someone already signed in is offered the way out, never another way in.
			is_user_logged_in()
				? array( 'key' => 'logout', 'label' => __( 'Log out', 'hvacb' ), 'url' => wp_logout_url( self::home_url() ) )
				: array( 'key' => 'login', 'label' => __( 'Business Login', 'hvacb' ), 'url' => wp_login_url() ),
		);
		$platform = Settings::platform_link();
		if ( '' !== $platform ) {
			$links[] = array( 'key' => 'platform', 'label' => $s['platform_label'], 'url' => $platform );
		}
		return array_values( array_filter( $links, static function ( $l ) {
			return ! empty( $l['url'] ) || ! empty( $l['action'] );
		} ) );
	}
}
