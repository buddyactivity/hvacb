<?php
namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * What people see and where they land, for everyone who is not a site administrator.
 *
 *  - No WordPress top bar, in the back office or on the website. Business Owner, Manager and Staff use the HVACB
 *    sidebar (which carries Log out); customers and CRM accounts have no business seeing the bar at all.
 *    Administrators keep it: the Technical view switch lives there.
 *  - Signing in from wp-login.php never lands a customer or a CRM-only account in wp-admin. A link the person was
 *    sent to on the website (redirect_to) is left alone; only a wp-admin destination is replaced by the website.
 *    The wp-admin gate itself is Admin\Shell::keep_customers_out().
 *
 * Registered on every request (the bar and the login screen are not admin requests).
 */
final class TeamChrome {

	public static function register(): void {
		add_filter( 'show_admin_bar', array( __CLASS__, 'show_bar' ), 99 );
		add_filter( 'login_redirect', array( __CLASS__, 'login_destination' ), 99, 3 );
	}

	/** @param mixed $show */
	public static function show_bar( $show ) {
		if ( ! is_user_logged_in() ) { return $show;
		}
		return current_user_can( 'manage_options' ) ? $show : false;
	}

	/**
	 * @param string           $to        Where WordPress is about to send the person.
	 * @param string           $requested The redirect_to they asked for.
	 * @param \WP_User|\WP_Error $user
	 */
	public static function login_destination( $to, $requested, $user ) {
		if ( ! $user instanceof \WP_User ) { return $to;
		}
		if ( user_can( $user, 'manage_options' ) || user_can( $user, 'hvacb_manage_bookings' ) || user_can( $user, 'edit_posts' ) ) { return $to;
		}
		$to = (string) $to;
		return 0 === strpos( $to, admin_url() ) ? home_url( '/' ) : $to;
	}
}
