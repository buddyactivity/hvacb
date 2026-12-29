<?php
/**
 * Exact conversion between HVACB amounts (decimal strings such as "1234.50") and FluentCart amounts
 * (integers in the currency's smallest unit). No floating point is used, so 19.99 can never become 1998.
 *
 * @package HVACB
 */

namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class Money {

	/**
	 * @param string|int|float $amount   Decimal amount in major units.
	 * @param int              $decimals Currency decimals (2 for INR, 0 for JPY).
	 * @throws \InvalidArgumentException When the value is not a plain decimal number or has too many decimals.
	 */
	public static function to_minor( $amount, int $decimals = 2 ): int {
		$text = is_float( $amount ) ? rtrim( rtrim( sprintf( '%.' . ( $decimals + 4 ) . 'F', $amount ), '0' ), '.' ) : trim( (string) $amount );
		if ( ! preg_match( '/^(-)?(\d+)(?:\.(\d+))?$/', $text, $m ) ) {
			throw new \InvalidArgumentException( 'Not a plain decimal amount: ' . $text );
		}
		$fraction = isset( $m[3] ) ? rtrim( $m[3], '0' ) : '';
		if ( strlen( $fraction ) > $decimals ) {
			throw new \InvalidArgumentException( 'Too many decimals for this currency: ' . $text );
		}
		$fraction = str_pad( $fraction, $decimals, '0' );
		$minor    = (int) ( $m[2] . $fraction );
		return '-' === $m[1] ? -$minor : $minor;
	}

	public static function to_decimal( int $minor, int $decimals = 2 ): string {
		$negative = $minor < 0;
		$digits   = str_pad( (string) abs( $minor ), $decimals + 1, '0', STR_PAD_LEFT );
		$whole    = $decimals > 0 ? substr( $digits, 0, -$decimals ) : $digits;
		$fraction = $decimals > 0 ? '.' . substr( $digits, -$decimals ) : '';
		return ( $negative ? '-' : '' ) . $whole . $fraction;
	}
}
