<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Public FluentCart receipt page URL (no PDF; PDF needs FluentCart Pro). */
final class ReceiptLink {
	public static function url( $site_url, $order_hash ) {
		$hash = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $order_hash );
		if ( '' === $hash ) { return ''; }
		return rtrim( (string) $site_url, '/' ) . '/?fluent-cart=receipt&order_hash=' . $hash;
	}
}
