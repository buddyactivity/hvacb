<?php
namespace HVACB\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Turns "product + variation + quantity" into a trusted booking line, reading
 * FluentCart's own product and variation records. Never trusts a price,
 * name or id from the browser.
 */
class LineResolver {
	const MAX_QTY = 20;

	/**
	 * @param array $sel product_id, variant_id, quantity
	 * @return array|\WP_Error line: product_id, variant_id, name, sku, quantity, unit_minor, line_minor,
	 *                         duration_minutes, pricing_mode, components (null for an ordinary service)
	 */
	public function resolve( array $sel ) {
		$product_id = absint( $sel['product_id'] ?? 0 );
		$variant_id = absint( $sel['variant_id'] ?? 0 );
		$qty        = absint( $sel['quantity'] ?? 0 );
		if ( ! $product_id || ! $variant_id || $qty < 1 || $qty > self::MAX_QTY ) {
			return new \WP_Error( 'invalid_item', __( 'Choose an available option and quantity.', 'hvacb' ) );
		}
		if ( ! class_exists( '\FluentCart\App\Models\ProductVariation' ) || 'fluent-products' !== get_post_type( $product_id ) ) {
			return new \WP_Error( 'item_not_bookable', __( 'This service cannot be booked right now.', 'hvacb' ) );
		}
		$config = BookingConfig::get( $product_id );
		$var    = \FluentCart\App\Models\ProductVariation::with( 'product' )->where( 'post_id', $product_id )->find( $variant_id );
		if ( ! $config['enabled'] || ! $var || ! $var->product || 'publish' !== (string) $var->product->post_status
			|| 'active' !== (string) $var->item_status ) {
			return new \WP_Error( 'item_not_bookable', __( 'This service cannot be booked right now.', 'hvacb' ) );
		}
		$unit = (int) $var->item_price; // FluentCart stores minor units
		if ( $unit < 0 ) {
			return new \WP_Error( 'invalid_price', __( 'Unable to confirm this price.', 'hvacb' ) );
		}
		$components = null;
		// FluentCart's single-subscription admin-order processor must not be
		// fed a recurring bundle of child items disguised as one variation.
		if ( 'subscription' === (string) $var->payment_type && Bundles::is_bundle( $variant_id ) ) {
			return new \WP_Error( 'recurring_bundle_unavailable', __( 'Recurring bundles cannot be purchased through this checkout yet.', 'hvacb' ) );
		}
		if ( Bundles::is_bundle( $variant_id ) ) {
			$components = Bundles::components( $variant_id );
			if ( is_wp_error( $components ) ) {
				return $components;
			}
		}
		$name  = html_entity_decode( (string) get_the_title( $product_id ), ENT_QUOTES, 'UTF-8' );
		$title = trim( html_entity_decode( (string) $var->variation_title, ENT_QUOTES, 'UTF-8' ) );
		if ( '' !== $title && $title !== $name ) {
			$name .= ', ' . $title;
		}
		return array(
			'product_id' => $product_id, 'variant_id' => $variant_id, 'name' => $name, 'sku' => (string) $var->sku,
			'quantity' => $qty, 'unit_minor' => $unit, 'line_minor' => $unit * $qty,
			'duration_minutes' => $config['duration'], 'pricing_mode' => 'subscription' === (string) $var->payment_type ? 'subscription' : BookingConfig::pricing_mode( $config, $variant_id ),
			'components' => $components,
		);
	}
}
