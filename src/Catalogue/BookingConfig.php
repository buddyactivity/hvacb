<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * What HVACB adds to a FluentCart product: is it bookable, how long does it take,
 * and which of its variations are priced as estimates. FluentCart stays the only
 * owner of name, price, stock and category. Stored in post meta _hvacb_booking.
 */
final class BookingConfig {
	const META = '_hvacb_booking';
	const MIN_MINUTES = 5;
	const MAX_MINUTES = 1440;

	/**
	 * Clean posted values. Unknown variations are refused, never silently kept.
	 *
	 * @param array $input     enabled, duration, estimate_variations (int[])
	 * @param int[] $variation_ids Variations that really belong to this product
	 * @return array{enabled:int,duration:int,estimate:int[]}
	 * @throws \InvalidArgumentException
	 */
	public static function sanitize( array $input, array $variation_ids ) {
		$enabled  = in_array( $input['enabled'] ?? false, array( true, 1, '1', 'yes', 'on' ), true ) ? 1 : 0;
		$duration = (int) ( $input['duration'] ?? 60 );
		$duration = max( self::MIN_MINUTES, min( self::MAX_MINUTES, $duration ) );
		$estimate = array();
		foreach ( (array) ( $input['estimate_variations'] ?? array() ) as $id ) {
			$id = (int) $id;
			if ( ! in_array( $id, $variation_ids, true ) ) {
				throw new \InvalidArgumentException( 'variation_not_in_product' );
			}
			$estimate[ $id ] = $id;
		}
		return array( 'enabled' => $enabled, 'duration' => $duration, 'estimate' => array_values( $estimate ) );
	}

	/** Pricing treatment of one variation: 'estimate' or 'fixed'. */
	public static function pricing_mode( array $config, $variation_id ) {
		return in_array( (int) $variation_id, array_map( 'intval', (array) ( $config['estimate'] ?? array() ) ), true ) ? 'estimate' : 'fixed';
	}

	/** Read a product's config with safe defaults (not bookable). */
	public static function get( $product_id ) {
		$v = get_post_meta( (int) $product_id, self::META, true );
		$v = is_array( $v ) ? $v : array();
		return array(
			'enabled'  => ! empty( $v['enabled'] ) ? 1 : 0,
			'duration' => max( self::MIN_MINUTES, (int) ( $v['duration'] ?? 60 ) ),
			'estimate' => array_map( 'intval', (array) ( $v['estimate'] ?? array() ) ),
		);
	}

	public static function save( $product_id, array $clean ) {
		update_post_meta( (int) $product_id, self::META, $clean );
	}
}
