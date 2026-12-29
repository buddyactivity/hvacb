<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: shapes one FluentCart product into the card the storefront prints. All money is in
 * minor units. `original` is FluentCart's own compare price (the strike-through price), never
 * a second price held by HVACB, and is never lower than the price.
 */
final class ProductView {

	/**
	 * One pricing option.
	 *
	 * @param array $in id, product_id, title, price_minor, compare_minor, payment_type, in_stock, left (int|null),
	 *                  mode (fixed|estimate), duration, product_bookable, bundle (null, or
	 *                  {ok:bool, items:string[], worth_minor:int, left:int|null})
	 */
	public static function variant( array $in ) {
		$price    = max( 0, (int) $in['price_minor'] );
		$original = max( $price, (int) $in['compare_minor'] );
		$sub      = 'subscription' === (string) $in['payment_type'];
		$mode     = $sub ? 'subscription' : ( 'estimate' === $in['mode'] ? 'estimate' : 'fixed' );
		$bundle   = $in['bundle'];
		$bundle_ok = null === $bundle || ( ! empty( $bundle['ok'] ) && 'fixed' === $mode );
		$bookable = ! empty( $in['product_bookable'] ) && ! empty( $in['in_stock'] ) && $bundle_ok;
		$left     = $in['left'];
		if ( $bundle && isset( $bundle['left'] ) && null !== $bundle['left'] ) {
			$left = null === $left ? (int) $bundle['left'] : min( (int) $left, (int) $bundle['left'] );
		}
		return array(
			'id'            => (int) $in['id'],
			'cart_id'       => (int) $in['product_id'] . ':' . (int) $in['id'],
			'title'         => (string) $in['title'],
			'price'         => $price,
			'original'      => 'fixed' === $mode ? $original : $price,
			'duration'      => max( 5, (int) $in['duration'] ),
			'pricing_mode'  => $mode,
			// All active FluentCart recurring variations use this SAME HVACB checkout.
			'recurring'     => $sub,
			'interval'      => $sub ? (string) ( $in['repeat_interval'] ?? 'yearly' ) : '',
			'times'         => $sub ? max( 0, (int) ( $in['times'] ?? 0 ) ) : 0,
			'trial_days'    => $sub ? max( 0, (int) ( $in['trial_days'] ?? 0 ) ) : 0,
			'signup_fee'    => $sub ? max( 0, (int) ( $in['signup_fee'] ?? 0 ) ) : 0,
			'bookable'      => $bookable,
			'in_stock'      => ! empty( $in['in_stock'] ),
			'left'          => $left,
			'bundle_items'  => $bundle && $bundle_ok ? array_values( array_unique( (array) $bundle['items'] ) ) : array(),
			'worth'         => $bundle && $bundle_ok ? (int) $bundle['worth_minor'] : 0,
		);
	}


	/**
	 * The product card from its options (any order). The card shows the cheapest bookable option,
	 * or the cheapest option when none can be booked.
	 *
	 * @param array $p  id, name, description, image, category {name,slug}, bookable_product, native_type (simple|bundle|...)
	 * @return array|null null when the product has no option
	 */
	public static function product( array $p, array $variants ) {
		if ( ! $variants ) {
			return null;
		}
		usort( $variants, static function ( $a, $b ) { return $a['price'] <=> $b['price']; } );
		$first = $variants[0];
		foreach ( $variants as $v ) {
			if ( $v['bookable'] ) {
				$first = $v;
				break;
			}
		}
		$can_book = (bool) array_filter( $variants, static function ( $v ) { return $v['bookable']; } );
		$cat      = $p['category'];
		return array(
			'id'              => $first['cart_id'],
			'product_id'      => (int) $p['id'],
			'variant_id'      => $first['id'],
			'name'            => (string) $p['name'],
			'description'     => (string) $p['description'],
			'image'           => (string) $p['image'],
			'category'        => (string) $cat['name'],
			'category_slug'   => (string) $cat['slug'],
			'duration'        => $first['duration'],
			'price'           => $first['price'],
			'original'        => $first['original'],
			'pricing_mode'    => $first['pricing_mode'],
			'type'            => 'bundle' === $p['native_type'] ? 'combo' : 'service',
			'variants'        => $variants,
			'has_variants'    => count( $variants ) > 1,
			'bookable'        => $can_book,
		);
	}

	/** Only the options that can be booked, for the booking form. */
	public static function bookable_variants( array $product ) {
		return array_values( array_filter( $product['variants'], static function ( $v ) { return $v['bookable']; } ) );
	}
}
