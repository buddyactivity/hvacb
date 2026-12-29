<?php
namespace HVACB\Admin;

use HVACB\Admin\Bookings\BookingsPage;
use HVACB\Admin\Bookings\BookingActions;
use HVACB\Admin\Bookings\BookingsTools;
use HVACB\Admin\Bookings\Scope;

defined( 'ABSPATH' ) || exit;

/** The HVACB top-level menu and the shared admin stylesheet. Other screens add their own submenus. */
final class Menu {
	const SLUG = 'hvacb';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menus' ), 9 ); // before submenu screens that attach to it
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( BookingsPage::class, 'assets' ) ); // the All Bookings list only
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'design_system' ), 999 ); // last, so it has the final say
		add_action( 'admin_menu', array( __CLASS__, 'order' ), 999 ); // after every screen has added itself
		BookingActions::register();
		BookingsTools::register(); // confirm from the list, bulk actions, CSV export
	}

	/** Day-to-day work first, set-up last. Anything not listed keeps its place at the end. */
	const ORDER = array( 'hvacb-dashboard', 'hvacb', 'hvacb-inbox', 'hvacb-notifications', 'hvacb-my-hours', 'hvacb-catalogue', 'hvacb-team', 'hvacb-rewards-settings', 'hvacb-plans', 'hvacb-marketing', 'hvacb-reputation', 'hvacb-storefront', 'hvacb-booking-rules', 'hvacb-business', 'hvacb-terminology' );

	public static function order() {
		global $submenu;
		if ( empty( $submenu[ self::SLUG ] ) ) { return;
		}
		$rank = array_flip( self::ORDER );
		$items = $submenu[ self::SLUG ];
		usort( $items, static function ( $a, $b ) use ( $rank ) {
			return ( $rank[ $a[2] ] ?? 99 ) <=> ( $rank[ $b[2] ] ?? 99 );
		} );
		$submenu[ self::SLUG ] = $items; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	}

	public static function add_menus() {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) { return;
		}
		add_menu_page( __( 'HVACB', 'hvacb' ), __( 'HVACB', 'hvacb' ), 'hvacb_manage_bookings', self::SLUG, array( BookingsPage::class, 'render' ), 'dashicons-calendar-alt', 26 );
		$label = Scope::staff_id() ? __( 'My bookings', 'hvacb' ) : __( 'All Bookings', 'hvacb' ); // a team member sees only their own
		add_submenu_page( self::SLUG, $label, $label, 'hvacb_manage_bookings', self::SLUG, array( BookingsPage::class, 'render' ) );
	}

	/**
	 * The shared design system (tokens, buttons, fields, tables, tabs, cards). Loaded after every
	 * per-screen stylesheet on HVACB screens, and in the business view so the shell matches.
	 */
	public static function design_system( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) && ! Shell::business_view() ) { return;
		}
		$file = HVACB_PATH . 'assets/css/hvacb-ui.css';
		wp_enqueue_style( 'hvacb-ui', \HVACB\Support\Assets::url( 'assets/css/hvacb-ui.css' ), array(), file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION );
	}

	/** Load the stylesheet only on HVACB screens. */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) { return;
		}
		$file = HVACB_PATH . 'assets/css/admin.css';
		wp_enqueue_style( 'hvacb-admin', \HVACB\Support\Assets::url( 'assets/css/admin.css' ), array(), file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION );
	}
}
