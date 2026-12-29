<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || exit;

/**
 * myCred is only the points ledger. Its add-ons that move, sell, pay out or message points on their own
 * would bypass the owner's rules (cash-out, transfers, interest payouts, coupons, birthdays, paying with points,
 * its own emails), so they are always treated as switched off, however the site was set up.
 */
final class MyCredHardening {
	const BLOCKED = array( 'buy-creds', 'cash-creds', 'banking', 'coupons', 'gateway', 'transfer', 'woocommerce', 'sell-content', 'birthday', 'email-notices' );

	public static function register(): void {
		add_filter( 'option_mycred_pref_addons', array( __CLASS__, 'strip' ) );
	}

	public static function strip( $value ) {
		if ( ! is_array( $value ) || empty( $value['active'] ) || ! is_array( $value['active'] ) ) { return $value;
		}
		$value['active'] = array_values( array_diff( $value['active'], self::BLOCKED ) );
		return $value;
	}
}
