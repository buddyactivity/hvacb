<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the twelve storefront colour themes. A palette gives the colour roles; every other
 * shade (banner gradient, text on dark surfaces) is worked out from them by extras().
 * Palette 01 is the approved original look and the default.
 * Roles: accent (buttons, prices), sidebar (menu, banners), canvas (page), surface (cards),
 * text, muted, success, tabbar (mobile bar), and the design roles: skya / skyb (plan name bar
 * gradient), plantext (plan details text), planicon (plan detail icons), bundle (items inside a
 * combo) and glass (the blue of the rewards glass banner).
 */
final class Palettes {
	const DEFAULT_KEY = 'p01';

	public static function roles() {
		return array( 'accent', 'sidebar', 'canvas', 'surface', 'text', 'muted', 'success', 'tabbar', 'skya', 'skyb', 'plantext', 'planicon', 'bundle', 'glass' );
	}

	public static function all() {
		$row = static function ( $name, $a, $s, $c, $t, $m, $ok = '#1F9D6B' ) {
			$orig = '#0B2554' === strtoupper( $s );
			return array( 'name' => $name, 'colors' => array(
				'accent'   => $a,
				'sidebar'  => $s,
				'canvas'   => $c,
				'surface'  => '#FFFFFF',
				'text'     => $t,
				'muted'    => $m,
				'success'  => $ok,
				'tabbar'   => $s,
				// Design roles: the approved values for the original palette, worked out from the others for every other palette.
				'skya'     => $orig ? '#B7D0EB' : self::mix( $s, '#FFFFFF', .78 ),
				'skyb'     => $orig ? '#91B9E1' : self::mix( $s, '#FFFFFF', .62 ),
				'plantext' => $orig ? '#0B264E' : $t,
				'planicon' => $orig ? '#E95E11' : $a,
				'bundle'   => $orig ? '#8F4100' : self::mix( $a, '#000000', .45 ),
				'glass'    => $orig ? '#3B6BFF' : self::banner_default( $s, $a ),
			) );
		};
		return array(
			'p01' => $row( 'Navy & Ember',       '#F5780F', '#0B2554', '#E3E9F3', '#0F1B33', '#5B6B8A' ),
			'p02' => $row( 'Midnight & Gold',    '#D4A84B', '#101828', '#ECEDF1', '#111827', '#667085' ),
			'p03' => $row( 'Orchid & Plum',      '#E0457B', '#2B1530', '#F6EEF3', '#2A1426', '#7A6475' ),
			'p04' => $row( 'Noir & Rose Gold',   '#E29A86', '#141214', '#F3EFEE', '#1A1618', '#70666A' ),
			'p05' => $row( 'Emerald & Brass',    '#C8963E', '#0F3D3E', '#E6EFEC', '#0E2A2B', '#587371' ),
			'p06' => $row( 'Deep Teal & Aqua',   '#0EA5A4', '#0F2F2E', '#E4F0EF', '#0B2221', '#55726F', '#2E9E5B' ),
			'p07' => $row( 'Royal Violet',       '#7C5CFF', '#1B1536', '#ECE9F6', '#17112E', '#6B6485' ),
			'p08' => $row( 'Crimson & Graphite', '#E5312B', '#161A22', '#EBECEF', '#12151B', '#626A78' ),
			'p09' => $row( 'Ocean & Sky',        '#00A6D6', '#0A3347', '#E2EEF3', '#0A2230', '#4F6E7F' ),
			'p10' => $row( 'Forest & Lime',      '#7CB518', '#123524', '#E7EFE6', '#0F2417', '#5A7260' ),
			'p11' => $row( 'Espresso & Amber',   '#E58F2A', '#2C2118', '#F1ECE6', '#241A12', '#7A6B5C' ),
			'p12' => $row( 'Indigo & Coral',     '#FF6F61', '#2B2A4C', '#EAEAF3', '#1D1C38', '#66657F' ),
		);
	}

	public static function valid_key( $key ) {
		$key = strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $key ) );
		return isset( self::all()[ $key ] ) ? $key : self::DEFAULT_KEY;
	}

	public static function colors( $key ) {
		return self::all()[ self::valid_key( $key ) ]['colors'];
	}

	public static function name( $key ) {
		return self::all()[ self::valid_key( $key ) ]['name'];
	}

	public static function valid_hex( $v ) {
		return is_string( $v ) && (bool) preg_match( '/^#[0-9a-fA-F]{6}$/', $v );
	}

	/** Blend two #RRGGBB colours; $t is 0 (all $a) to 1 (all $b). */
	public static function mix( $a, $b, $t ) {
		$p = static function ( $s ) {
			$s = ltrim( $s, '#' );
			return array( hexdec( substr( $s, 0, 2 ) ), hexdec( substr( $s, 2, 2 ) ), hexdec( substr( $s, 4, 2 ) ) );
		};
		$x = $p( $a );
		$y = $p( $b );
		$o = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$o .= str_pad( dechex( (int) round( $x[ $i ] + ( $y[ $i ] - $x[ $i ] ) * $t ) ), 2, '0', STR_PAD_LEFT );
		}
		return strtoupper( $o );
	}

	/** Text colour that stays readable on the accent: dark ink on a light accent, white on a dark one. */
	public static function on_accent( $accent ) {
		$hex = ltrim( (string) $accent, '#' );
		if ( 6 !== strlen( $hex ) ) {
			return '#FFFFFF';
		}
		$lin = static function ( $c ) {
			$c = $c / 255;
			return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		};
		$lum = 0.2126 * $lin( hexdec( substr( $hex, 0, 2 ) ) ) + 0.7152 * $lin( hexdec( substr( $hex, 2, 2 ) ) ) + 0.0722 * $lin( hexdec( substr( $hex, 4, 2 ) ) );
		return $lum >= 0.2 ? '#2A1604' : '#FFFFFF';
	}

	/** Tokens worked out from the roles. With the original navy sidebar they equal the approved values. */
	public static function extras( array $c ) {
		$s    = strtoupper( $c['sidebar'] );
		$a    = strtoupper( $c['accent'] );
		$blue = '#0B2554' === $s ? self::mix( $s, '#3B6BFF', .38 ) : self::mix( self::mix( $s, '#FFFFFF', .10 ), $a, .22 );
		return array(
			'blue'       => $blue,
			'ink'        => self::mix( $s, '#FFFFFF', .84 ),
			'ink-soft'   => self::mix( $s, '#FFFFFF', .78 ),
			'ink-faint'  => self::mix( $s, '#FFFFFF', .70 ),
			'ink-mute'   => self::mix( $s, '#FFFFFF', .60 ),
			'ink-label'  => self::mix( $s, '#FFFFFF', .55 ),
			'pointvalue' => self::mix( $c['muted'], '#000000', .12 ),
		);
	}

	/** HSL helpers for banner_tokens(): h, s, l all 0..1. */
	private static function to_hsl( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		$r   = hexdec( substr( $hex, 0, 2 ) ) / 255;
		$g   = hexdec( substr( $hex, 2, 2 ) ) / 255;
		$b   = hexdec( substr( $hex, 4, 2 ) ) / 255;
		$max = max( $r, $g, $b );
		$min = min( $r, $g, $b );
		$l   = ( $max + $min ) / 2;
		$d   = $max - $min;
		if ( $d < 1e-9 ) {
			return array( 0.0, 0.0, $l );
		}
		$s = $l > 0.5 ? $d / ( 2 - $max - $min ) : $d / ( $max + $min );
		if ( $max === $r ) {
			$h = ( $g - $b ) / $d + ( $g < $b ? 6 : 0 );
		} elseif ( $max === $g ) {
			$h = ( $b - $r ) / $d + 2;
		} else {
			$h = ( $r - $g ) / $d + 4;
		}
		return array( $h / 6, $s, $l );
	}

	private static function from_hsl( $h, $s, $l ) {
		$q = $l < 0.5 ? $l * ( 1 + $s ) : $l + $s - $l * $s;
		$p = 2 * $l - $q;
		$f = static function ( $t ) use ( $p, $q ) {
			if ( $t < 0 ) {
				$t += 1;
			}
			if ( $t > 1 ) {
				$t -= 1;
			}
			if ( $t < 1 / 6 ) {
				return $p + ( $q - $p ) * 6 * $t;
			}
			if ( $t < 1 / 2 ) {
				return $q;
			}
			if ( $t < 2 / 3 ) {
				return $p + ( $q - $p ) * ( 2 / 3 - $t ) * 6;
			}
			return $p;
		};
		$o = '#';
		foreach ( array( $f( $h + 1 / 3 ), $f( $h ), $f( $h - 1 / 3 ) ) as $v ) {
			$o .= str_pad( dechex( (int) round( $v * 255 ) ), 2, '0', STR_PAD_LEFT );
		}
		return strtoupper( $o );
	}

	/** The banner colour a palette starts with, and the "Rewards slider colour" picker's default. Hue comes from the sidebar, or from the accent when the sidebar is near-grey. */
	public static function banner_default( $sidebar, $accent ) {
		list( $h, $s ) = self::to_hsl( $sidebar );
		$k = 1.0;
		if ( $s < 0.22 ) {
			list( $h ) = self::to_hsl( $accent );
			$k         = 0.6;
		}
		return self::from_hsl( $h, 0.58 * $k, 0.36 );
	}

	/**
	 * Colours for the rewards banner and the search halo on every palette except the original.
	 * The banner is built from the "Rewards slider colour" (glass): that colour is the middle of the gradient,
	 * darker towards the left, lighter towards the right, with matching glow and ticket tints. The original palette
	 * gets none: its CSS fallbacks are the approved look.
	 */
	public static function banner_tokens( array $c ) {
		list( $h, $s, $l ) = self::to_hsl( $c['glass'] );
		$sat = static function ( $r ) use ( $s ) {
			return min( 1.0, $s * $r );
		};
		$lum = static function ( $r, $cap = 0.95 ) use ( $l ) {
			return min( $cap, max( 0.08, $l * $r ) );
		};
		return array(
			'rwa'     => self::from_hsl( $h, $sat( 0.862 ), $lum( 0.5556 ) ),
			'rwb'     => self::from_hsl( $h, $sat( 0.948 ), $lum( 0.7778 ) ),
			'rwc'     => self::from_hsl( $h, $s, $l ),
			'rwd'     => self::from_hsl( $h, $sat( 1.069 ), $lum( 1.2778, 0.62 ) ),
			'rwglow'  => self::from_hsl( $h, $sat( 1.293 ), 0.74 ),
			'rwshade' => self::from_hsl( $h, $sat( 0.948 ), 0.45 ),
			'rwpaper' => self::from_hsl( $h, $sat( 0.948 ), 0.95 ),
			'rwfx'    => '0',
			'srchpct' => '0%',
			'srchb'   => '38%',
			'srchg'   => '30%',
		);
	}

	/** The `.hvx{...}` custom properties: every role, the on-accent colour and the derived tokens. */
	public static function css_vars( array $c ) {
		$css = '';
		foreach ( $c as $k => $v ) {
			$css .= '--hvx-' . $k . ':' . $v . ';';
		}
		$css .= '--hvx-on-accent:' . self::on_accent( $c['accent'] ) . ';';
		if ( '#0B2554' !== strtoupper( $c['sidebar'] ) ) {
			foreach ( self::extras( $c ) as $k => $v ) {
				$css .= '--hvx-' . $k . ':' . $v . ';';
			}
			foreach ( self::banner_tokens( $c ) as $k => $v ) {
				$css .= '--hvx-' . $k . ':' . $v . ';';
			}
		}
		return $css;
	}
}
