<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the Business Owner (and only the Business Owner) the FluentCart screens (orders, subscriptions, products, payment
 * methods) and the MailerPress Email Designer inside the business sidebar. The Manager keeps the HVACB screens.
 *
 * FluentCart's free edition has no per-user roles: its own permission check is "can manage_options". So for the Business Owner
 * only, and only while a FluentCart request is running (its admin page, its REST routes, its admin-ajax actions), that one
 * capability is reported as granted. Everywhere else in wp-admin nothing changes. This is a full FluentCart access, including
 * its settings: it is the owner's own business. MailerPress has its own capabilities, so those are granted directly.
 * Nothing is stored: remove this class (or its register() call in Shell) and the access is gone.
 */
final class OwnerBridge {
	const ROLE   = 'hvacb_business_owner';
	const MP_CAP = array( 'mailerpress_manage_settings', 'mailerpress_manage_campaigns', 'mailerpress_manage_contacts', 'mailerpress_manage_templates', 'mailerpress_manage_automations' );

	public static function register(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant' ), 10, 4 );
		add_filter( 'show_admin_bar', array( __CLASS__, 'no_bar' ), PHP_INT_MAX );
	}

	private static function is_owner( $user ): bool {
		if ( ! $user instanceof \WP_User ) { return false;
		}
		$roles = (array) $user->roles;
		return in_array( self::ROLE, $roles, true ) && ! in_array( 'administrator', $roles, true );
	}

	/** The sidebar may show the FluentCart tabs to the Business Owner. */
	public static function opens( string $page ): bool {
		return 'fluent-cart' === $page && self::is_owner( wp_get_current_user() );
	}

	/** Is this request FluentCart's own (its admin page, REST routes or admin-ajax actions)? */
	private static function fluentcart_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			return 0 === strpos( $action, 'fluent_cart' ) || 0 === strpos( $action, 'fluentcart' );
		}
		if ( is_admin() ) {
			return isset( $_GET['page'] ) && 'fluent-cart' === sanitize_text_field( wp_unslash( $_GET['page'] ) );
		}
		$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		if ( 0 === strpos( $route, '/fluent-cart/' ) ) { return true;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/' . rest_get_url_prefix() . '/fluent-cart/' );
		// phpcs:enable
	}

	public static function grant( $allcaps, $caps, $args, $user ) {
		if ( ! self::is_owner( $user ) ) { return $allcaps;
		}
		foreach ( self::MP_CAP as $cap ) { $allcaps[ $cap ] = true;
		}
		if ( self::fluentcart_request() ) { $allcaps['manage_options'] = true;
		}
		return $allcaps;
	}

	/** The Business Owner never gets the WordPress top bar, even on the one screen where manage_options is reported. */
	public static function no_bar( $show ) {
		return self::is_owner( wp_get_current_user() ) ? false : $show;
	}
}