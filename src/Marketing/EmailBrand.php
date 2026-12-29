<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: the colour and facts an email is dressed with, and whether they are good enough to send. */
final class EmailBrand {
	const FALLBACK = '#5b3df5';

	public static function hex( $c ): string {
		$c = strtolower( trim( (string) $c ) );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $c, $m ) ) {
			$c = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return preg_match( '/^#[0-9a-f]{6}$/', $c ) ? $c : '';
	}

	private static function lum( string $hex ): float {
		$ch = array();
		foreach ( array( 1, 3, 5 ) as $i ) {
			$v    = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$ch[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $ch[0] + 0.7152 * $ch[1] + 0.0722 * $ch[2];
	}

	/** Text colour that reads on the given background: white or near-black, whichever contrasts more. */
	public static function on_color( string $bg ): string {
		$l     = self::lum( self::hex( $bg ) ?: self::FALLBACK );
		$white = 1.05 / ( $l + 0.05 );
		$dark  = ( $l + 0.05 ) / ( self::lum( '#111827' ) + 0.05 );
		return $white >= $dark ? '#ffffff' : '#111827';
	}

	/** A colour with almost no saturation (white, grey, black) makes a poor brand colour. */
	public static function neutral( string $hex ): bool {
		$hex = self::hex( $hex );
		if ( '' === $hex ) {
			return true;
		}
		$v = array( hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );
		return ( max( $v ) - min( $v ) ) < 24;
	}

	/**
	 * Owner's explicit email colour, else the storefront accent they chose, else the fallback.
	 *
	 * @return array{color:string,source:string} source: owner | storefront | fallback
	 */
	public static function resolve( $owner, $storefront ): array {
		$o = self::hex( $owner );
		if ( '' !== $o && ! self::neutral( $o ) ) {
			return array( 'color' => $o, 'source' => 'owner' );
		}
		$s = self::hex( $storefront );
		if ( '' !== $s && ! self::neutral( $s ) ) {
			return array( 'color' => $s, 'source' => 'storefront' );
		}
		return array( 'color' => self::FALLBACK, 'source' => 'fallback' );
	}

	/** Phone numbers that are obviously not real. */
	public static function placeholder_phone( $p ): bool {
		$d = preg_replace( '/\D+/', '', (string) $p );
		return '' !== $d && ( preg_match( '/^(\d)\1{6,}$/', $d ) || false !== strpos( $d, '1234567890' ) || false !== strpos( $d, '0123456789' ) );
	}
}
