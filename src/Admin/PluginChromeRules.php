<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Which of FluentCart's own header menu entries the business sees. Pure. */
final class PluginChromeRules {
	/** The main header. Customers live under our Customers tab (Bit CRM) and the dashboard under Today. */
	public static function cart_items( array $items ): array {
		foreach ( array( 'dashboard', 'customers' ) as $drop ) { unset( $items[ $drop ] );
		}
		return $items;
	}

	/** The "More" list: coupons, taxes and categories stay; integrations, logs, brands and the like go. */
	public static function cart_more( array $items ): array {
		return array_intersect_key( $items, array_flip( array( 'coupons', 'taxes', 'categories' ) ) );
	}
}
