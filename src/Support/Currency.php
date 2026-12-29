<?php
namespace HVACB\Support;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * The one place that answers "which currency, what scale, how many digits, which symbol".
 * FluentCart's store currency is the only source, because FluentCart owns the order and its
 * amounts. No other currency is assumed: when the store has none, code() is empty.
 * Amount arithmetic lives in HVACB\Commerce\Money.
 *
 * SCALE vs DISPLAY (verified in FluentCart 2.2.0, app/Services/Money.php):
 * FluentCart stores EVERY currency x100, including zero-decimal ones (a 7,400 yen order is
 * stored 740000). Display digits (0, 2 or 3) decide only how an amount is shown. So all
 * arithmetic uses decimals() (always 2) and all presentation uses display_decimals().
 * Three-decimal currencies cannot round-trip through x100 storage and FluentCart refuses them
 * at its payment boundary, so HVACB treats them as unsupported for loyalty money.
 */
final class Currency {
	public static function code() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		$code  = '';
		$store = get_option( 'fluent_cart_store_settings' );
		if ( is_array( $store ) && ! empty( $store['currency'] ) ) {
			$code = strtoupper( sanitize_text_field( (string) $store['currency'] ) );
		}
		return $cached = preg_match( '/^[A-Z]{3}$/', $code ) ? $code : '';
	}

	/**
	 * Storage exponent: amounts are always held as major x 100 (FluentCart's rule for every currency).
	 * Use this for every conversion between major units and stored amounts. The argument is kept so
	 * existing callers still compile; the answer never depends on the currency.
	 */
	public static function decimals( $code = null ) {
		return 2;
	}

	/** Digits shown to people: 0, 2 or 3. FluentCart's own table is the source; a short list is the fallback. */
	public static function display_decimals( $code = null ) {
		$code = strtoupper( $code ?: self::code() );
		if ( class_exists( '\\FluentCart\\App\\Services\\Money' ) ) {
			try {
				return (int) \FluentCart\App\Services\Money::getDecimals( $code );
			} catch ( \Throwable $e ) {
				// fall through to the built-in list
			}
		}
		if ( in_array( $code, array( 'JPY', 'KRW', 'VND', 'CLP', 'ISK' ), true ) ) {
			return 0;
		}
		if ( self::is_three_decimal( $code ) ) {
			return 3;
		}
		return 2;
	}

	/** ISO 4217 three-decimal currencies: not representable in x100 storage, unsupported for loyalty money. */
	public static function is_three_decimal( $code = null ) {
		$code = strtoupper( $code ?: self::code() );
		return in_array( $code, array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' ), true );
	}

	/** Whether loyalty money (points value, rewards, discounts) can be used with this currency. */
	public static function loyalty_supported( $code = null ) {
		return ! self::is_three_decimal( $code );
	}

	/**
	 * A discount FluentCart will accept. A zero-decimal currency takes whole units only (multiples of 100
	 * stored); the amount is rounded DOWN so a customer is never given more than was earned.
	 *
	 * @param int $minor Stored amount (major x 100).
	 */
	public static function fit_discount( $minor, $code = null ) {
		$minor = max( 0, (int) $minor );
		return 0 === self::display_decimals( $code ) ? intdiv( $minor, 100 ) * 100 : $minor;
	}

	public static function symbol( $code = null ) {
		$code    = $code ?: self::code();
		$symbols = array(
			'INR' => "\xE2\x82\xB9", 'USD' => '$', 'EUR' => "\xE2\x82\xAC", 'GBP' => "\xC2\xA3", 'AUD' => 'A$', 'CAD' => 'C$',
			'AED' => 'AED ', 'NZD' => 'NZ$', 'SGD' => 'S$', 'JPY' => "\xC2\xA5", 'ZAR' => 'R ',
		);
		return $symbols[ $code ] ?? $code . ' ';
	}

	/** "1,250.00" style text from a stored amount, with the currency's own digits. */
	public static function format( $minor, $code = null ) {
		$code   = $code ?: self::code();
		$digits = self::is_three_decimal( $code ) ? 2 : self::display_decimals( $code );
		$neg    = (int) $minor < 0;
		$num    = number_format( abs( (int) $minor ) / 100, $digits, '.', ',' );
		return ( $neg ? '-' : '' ) . self::symbol( $code ) . $num;
	}

	/** Price for a card: no decimals for whole amounts, two otherwise; a zero-decimal currency never shows decimals. */
	public static function show( $minor, $code = null ) {
		$code    = $code ?: self::code();
		$display = self::display_decimals( $code );
		$whole   = 0 === ( (int) $minor % 100 );
		$digits  = ( 0 === $display || $whole ) ? 0 : 2;
		$num     = number_format( abs( (int) $minor ) / 100, $digits, '.', ',' );
		return ( (int) $minor < 0 ? '-' : '' ) . self::symbol( $code ) . $num;
	}
}
