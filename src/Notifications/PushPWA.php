<?php
namespace HVACB\Notifications;

use HVACB\Core\PlatformBrand;
use HVACB\Storefront\Shell;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Installable customer and team app manifests and a common no-cache, push-only
 * service worker. The worker NEVER intercepts private network data. The team app
 * is offered on every team screen, not only the Inbox, and opens on the Inbox.
 */
final class PushPWA {
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'serve' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'storefront_head' ), 2 );
		add_action( 'admin_head', array( __CLASS__, 'admin_head' ), 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_storefront' ), 14 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ) );
	}

	public static function serve(): void {
		if ( isset( $_GET['hvacb_push_sw'] ) ) {
			// A root-path query URL gives the worker the correct origin scope
			// without copying a JS file into WordPress core or .htaccess.
			$asset = HVACB_PATH . 'assets/js/hvacb-push-sw.js';
			if ( ! is_ssl() || ! is_readable( $asset ) ) {
				status_header( 404 );
				exit;
			}
			header( 'Content-Type: text/javascript; charset=utf-8' );
			header( 'Cache-Control: no-store, max-age=0' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Service-Worker-Allowed: ' . ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' ) );
			readfile( $asset );
			exit;
		}
		if ( ! isset( $_GET['hvacb_app_manifest'] ) ) { return;
		}
		$who = sanitize_key( wp_unslash( $_GET['hvacb_app_manifest'] ) );
		if ( ! in_array( $who, array( 'customer', 'team' ), true ) ) {
			status_header( 404 );
			exit;
		}
		$branding = Brand::get();
		$business = sanitize_text_field( (string) ( $branding['name'] ?? 'Business' ) );
		$home = 'team' === $who ? \HVACB\Core\TeamApp::start_url() : Shell::home_url();
		$palette = \HVACB\Storefront\Settings::colors();
		$theme = \HVACB\Storefront\Palettes::valid_hex( $palette['sidebar'] ?? '' )
			? (string) $palette['sidebar'] : '#103b55';
		$manifest = array(
			'id' => home_url( '/?hvacb-app=' . $who ),
			'name' => $business . ( 'team' === $who ? ' · Team' : '' ),
			'short_name' => function_exists( 'mb_substr' ) ? mb_substr( $business, 0, 18 ) : substr( $business, 0, 18 ),
			'description' => 'team' === $who ? 'Team bookings and notifications' : 'Bookings, plans and rewards',
			'start_url' => $home,
			'scope' => home_url( '/' ),
			'display' => 'standalone',
			'background_color' => '#ffffff',
			'theme_color' => $theme,
			'icons' => self::icons( $who ),
		);
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * PNG icons: browsers need real raster sizes to offer an install. The team app always carries the platform
	 * brand (HVACB or Gatiy). The customer app carries the business's own Site Icon when it has one, else the platform brand.
	 */
	private static function icons( string $who ): array {
		$icons = array();
		$site  = 'customer' === $who ? get_site_icon_url( 512 ) : '';
		if ( $site ) {
			$small = get_site_icon_url( 192 ) ?: $site;
			$type  = wp_check_filetype( wp_parse_url( $site, PHP_URL_PATH ) ?: '' )['type'] ?: 'image/png';
			$icons[] = array( 'src' => $small, 'sizes' => '192x192', 'type' => $type, 'purpose' => 'any' );
			$icons[] = array( 'src' => $site, 'sizes' => '512x512', 'type' => $type, 'purpose' => 'any' );
			return $icons;
		}
		$icons[] = array( 'src' => PlatformBrand::image( 'pwa-192.png' ), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' );
		$icons[] = array( 'src' => PlatformBrand::image( 'pwa-512.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' );
		$icons[] = array( 'src' => PlatformBrand::image( 'pwa-maskable-512.png' ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' );
		return $icons;
	}

	/** The iPhone Home Screen icon, same rule as the manifest. */
	private static function touch_icon( string $who ): string {
		if ( 'customer' === $who ) {
			$site = get_site_icon_url( 180 );
			if ( $site ) {
				return $site;
			}
		}
		return PlatformBrand::image( 'apple-touch-icon.png' );
	}

	private static function manifest_url( string $who ): string {
		return add_query_arg( 'hvacb_app_manifest', $who, home_url( '/' ) );
	}

	private static function head_tags( string $who, string $theme ): void {
		echo '<link rel="manifest" href="' . esc_url( self::manifest_url( $who ) ) . '">';
		echo '<meta name="theme-color" content="' . esc_attr( $theme ) . '">';
		// iPhones ignore the manifest icon for the Home Screen and need their own.
		echo '<link rel="apple-touch-icon" href="' . esc_url( self::touch_icon( $who ) ) . '">';
	}

	public static function storefront_head(): void {
		if ( ! Shell::owns_request() ) { return;
		}
		$colors = \HVACB\Storefront\Settings::colors();
		self::head_tags( 'customer', (string) ( $colors['sidebar'] ?? '#103b55' ) );
	}

	public static function admin_head(): void {
		if ( ! TeamAlerts::is_team_page() ) { return;
		}
		self::head_tags( 'team', '#103b55' );
	}

	public static function enqueue_storefront(): void {
		if ( ! Shell::owns_request() ) { return;
		}
		self::enqueue( 'customer' );
	}

	public static function enqueue_admin( $hook ): void {
		if ( ! TeamAlerts::is_team_page() ) { return;
		}
		self::enqueue( 'team' );
	}

	private static function enqueue( string $audience ): void {
		$asset = 'assets/js/hvacb-push-client.js';
		$path = HVACB_PATH . $asset;
		wp_enqueue_script( 'hvacb-push-client', HVACB_URL . $asset, array(),
			is_readable( $path ) ? (string) filemtime( $path ) : HVACB_VERSION, true );
		$ready = PushConfiguration::status();
		wp_add_inline_script( 'hvacb-push-client', 'window.hvacbPushConfig=' . wp_json_encode( array(
			'api' => rest_url( HVACB_REST_NAMESPACE . '/notifications/push/' ),
			'inboxApi' => rest_url( HVACB_REST_NAMESPACE . '/notifications/threads' ),
			'prefApi' => rest_url( HVACB_REST_NAMESPACE . '/notifications/preferences' ),
			'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'audience' => $audience,
			'timezone' => wp_timezone_string() ?: 'UTC',
			'ready' => ! empty( $ready['ready'] ),
			'sw' => add_query_arg( 'hvacb_push_sw', '1', home_url( '/' ) ),
			'scope' => home_url( '/' ),
			'publicKey' => (string) $ready['public_key'],
		) ) . ';', 'before' );
		$pref = 'assets/js/hvacb-notice-preferences.js';
		wp_enqueue_script( 'hvacb-notice-preferences', HVACB_URL . $pref,
			array( 'hvacb-push-client' ),
			is_readable( HVACB_PATH . $pref ) ? (string) filemtime( HVACB_PATH . $pref ) : HVACB_VERSION, true );
	}
}
