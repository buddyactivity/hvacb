<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * How installed plugins present themselves inside the business view. Only supported hooks are used;
 * nothing is hidden by editing a plugin and nothing is blocked (every page is still reachable by address).
 */
final class PluginChrome {
	public static function register(): void {
		add_filter( 'fluent_cart/global_admin_menu_items', array( __CLASS__, 'cart_items' ), 100 );
		add_filter( 'fluent_cart/global_admin_menu_more_items', array( __CLASS__, 'cart_more' ), 100 );
	}

	public static function cart_items( $items ) {
		return is_array( $items ) && Shell::business_view() ? PluginChromeRules::cart_items( $items ) : $items;
	}

	public static function cart_more( $items ) {
		return is_array( $items ) && Shell::business_view() ? PluginChromeRules::cart_more( $items ) : $items;
	}
}
