<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure UPI helpers: validate a UPI ID (VPA) and build the pay link a phone's UPI app opens.
 * No WordPress, no database. Method availability follows the business owner's setting;
 * the receiving UPI provider remains responsible for currency support.
 */
final class UpiRules {

	/** Lower-cased, trimmed UPI ID, or '' when it is not a valid one (name@bank). */
	public static function normalize_vpa( string $vpa ): string {
		$v = strtolower( trim( $vpa ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9._-]{1,63}@[a-z][a-z0-9]{1,31}$/', $v ) ? $v : '';
	}

	public static function supports_currency( string $currency ): bool {
		return 1 === preg_match( '/^[A-Z]{3}$/', strtoupper( trim( $currency ) ) );
	}

	/** Currency minor units into the amount string, respecting zero/three-decimal currencies. */
	public static function amount( int $minor, int $decimals = 2 ): string {
		$decimals = max( 0, min( 3, $decimals ) );
		return number_format( max( 0, $minor ) / ( 10 ** $decimals ), $decimals, '.', '' );
	}

	/** upi://pay link, or '' when the ID, amount or currency cannot be used. */
	public static function link( string $vpa, string $payee, int $minor, string $currency, string $note = '', int $decimals = 2 ): string {
		$vpa = self::normalize_vpa( $vpa );
		if ( '' === $vpa || $minor <= 0 || ! self::supports_currency( $currency ) ) {
			return '';
		}
		$args = array(
			'pa' => $vpa,
			'pn' => self::clean( $payee, 50 ),
			'am' => self::amount( $minor, $decimals ),
			'cu' => strtoupper( trim( $currency ) ),
		);
		$tn = self::clean( $note, 50 );
		if ( '' !== $tn ) {
			$args['tn'] = $tn;
		}
		if ( '' === $args['pn'] ) {
			unset( $args['pn'] );
		}
		$parts = array();
		foreach ( $args as $k => $val ) {
			$parts[] = $k . '=' . rawurlencode( $val );
		}
		return 'upi://pay?' . implode( '&', $parts );
	}

	private static function clean( string $s, int $max ): string {
		$s = trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $s ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}
}
