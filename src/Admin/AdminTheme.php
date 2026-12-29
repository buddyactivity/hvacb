<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** The admin colours, worked out from the business's own palette (Storefront). Pure. */
final class AdminTheme {
	private static function rgb( string $hex ): array {
		$h = ltrim( $hex, '#' );
		if ( 3 === strlen( $h ) ) { $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
		}
		if ( 6 !== strlen( $h ) || ! ctype_xdigit( $h ) ) { $h = '2271B1';
		}
		return array( hexdec( substr( $h, 0, 2 ) ), hexdec( substr( $h, 2, 2 ) ), hexdec( substr( $h, 4, 2 ) ) );
	}

	public static function mix( string $a, string $b, float $t ): string {
		$x = self::rgb( $a );
		$y = self::rgb( $b );
		$o = '#';
		for ( $i = 0; $i < 3; $i++ ) { $o .= str_pad( dechex( (int) round( $x[ $i ] + ( $y[ $i ] - $x[ $i ] ) * $t ) ), 2, '0', STR_PAD_LEFT );
		}
		return strtoupper( $o );
	}

	/** Relative luminance, 0 (black) to 1 (white). */
	public static function luminance( string $hex ): float {
		$lin = static function ( $c ) { $c = $c / 255; return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ); };
		list( $r, $g, $b ) = self::rgb( $hex );
		return 0.2126 * $lin( $r ) + 0.7152 * $lin( $g ) + 0.0722 * $lin( $b );
	}

	/** WCAG contrast ratio between two colours, 1 to 21. */
	public static function contrast( string $a, string $b ): float {
		$x = self::luminance( $a );
		$y = self::luminance( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	/** The accent, darkened until it reads on white at 4.5:1 (links, active tab labels, row actions). */
	public static function accent_text( string $accent ): string {
		$c = self::mix( $accent, $accent, 0 );
		for ( $i = 0; $i < 14 && self::contrast( $c, '#FFFFFF' ) < 4.5; $i++ ) {
			$c = self::mix( $c, '#000000', 0.1 );
		}
		return $c;
	}

	/** Dark ink on a light colour, white on a dark one. */
	public static function on( string $hex ): string {
		return self::luminance( $hex ) >= 0.35 ? '#1D2327' : '#FFFFFF';
	}

	/**
	 * @param array $colors storefront colour roles (accent, sidebar)
	 * @return array<string,string> accent, on_accent, nav, nav_deep, nav_active, nav_text
	 */
	public static function tokens( array $colors ): array {
		$hex    = static function ( $v, $fallback ) { return is_string( $v ) && preg_match( '/^#?([0-9a-f]{6}|[0-9a-f]{3})$/i', $v ) ? '#' . ltrim( $v, '#' ) : $fallback; };
		$accent = $hex( $colors['accent'] ?? '', '#2271B1' );
		$side   = $hex( $colors['sidebar'] ?? '', '#1D2433' );
		$nav    = self::luminance( $side ) > 0.2 ? self::mix( $side, '#000000', 0.65 ) : strtoupper( $side ); // the menu is always dark, whatever the palette
		return array(
			'accent'     => strtoupper( $accent ),
			'on_accent'  => self::on( $accent ),
			'nav'        => $nav,
			'nav_deep'   => self::mix( $nav, '#000000', 0.22 ),
			'nav_active' => self::mix( $nav, '#FFFFFF', 0.16 ),
			'nav_text'   => self::mix( $nav, '#FFFFFF', 0.82 ),
		);
	}

	/** The custom properties the stylesheet reads. */
	public static function css_vars( array $colors ): string {
		$t = self::tokens( $colors );
		$o = '';
		foreach ( $t as $k => $v ) { $o .= '--hv-' . str_replace( '_', '-', $k ) . ':' . $v . ';';
		}
		$o .= '--hv-accent-text:' . self::accent_text( $t['accent'] ) . ';';
		return $o;
	}
}
