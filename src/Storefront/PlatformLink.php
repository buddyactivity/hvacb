<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the tracked "Get This for Your Business" link. It carries the business's own referral
 * code and site name, so HVACB can see which storefront a visitor came from and credit the
 * business that referred them.
 */
final class PlatformLink {
	const DEFAULT_URL = 'https://hvacb.com/';

	public static function code( $seed ) {
		return strtoupper( substr( md5( 'hvacb|' . $seed ), 0, 8 ) );
	}

	public static function build( $base, $host, $code ) {
		$base = '' !== trim( (string) $base ) ? trim( (string) $base ) : self::DEFAULT_URL;
		$host = preg_replace( '/[^a-z0-9.\-]/i', '', (string) $host );
		$code = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $code ) );
		$args = array_filter( array( 'ref' => $code, 'utm_source' => $host, 'utm_medium' => 'storefront', 'utm_campaign' => 'powered-by' ), 'strlen' );
		$frag = '';
		if ( false !== ( $h = strpos( $base, '#' ) ) ) {
			$frag = substr( $base, $h );
			$base = substr( $base, 0, $h );
		}
		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . http_build_query( $args ) . $frag;
	}
}
