<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only pricing preview using FluentCart's own admin order-pricing and tax
 * services. A preview is NOT a payable order and never writes to FluentCart.
 * All money amounts use integer currency minor units (as FluentCart expects).
 */
final class QuotePricing {
	public static function preview( array $booking, array $lines, array $billing = array() ) {
		$price_class = '\FluentCart\App\Services\AdminOrderPricing';
		$tax_class = '\FluentCart\App\Services\Tax\AdminOrderTaxService';
		$tax_module = '\FluentCart\App\Modules\Tax\TaxModule';
		if ( ! class_exists( $price_class ) || ! class_exists( $tax_class ) || ! class_exists( $tax_module ) ) {
			return new \WP_Error( 'fluentcart_quote_unavailable', __( 'Quotation pricing is unavailable.', 'hvacb' ) );
		}
		$currency = strtoupper( (string) ( $booking['currency'] ?? '' ) );
		if ( ! preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return new \WP_Error( 'quote_currency_invalid', __( 'The booking currency is invalid.', 'hvacb' ) );
		}
		$items = array();
		$catalogue_lines = array();
		$custom_lines = array();
		$custom_total = 0;
		foreach ( $lines as $line ) {
			$vid = (int) ( $line['variation_id'] ?? 0 );
			$qty = (int) ( $line['quantity'] ?? 0 );
			$unit = (int) ( $line['unit_minor'] ?? -1 );
			if ( $qty < 1 || $unit < 0 || $unit > 9000000000000000 ) {
				return new \WP_Error( 'quote_line_invalid', __( 'Quotation contains an invalid quantity or price.', 'hvacb' ) );
			}
			if ( 'custom' === (string) ( $line['kind'] ?? '' ) ) {
				if ( $unit < 1 || '' === (string) ( $line['name'] ?? '' ) ||
					$unit > (int) floor( ( 9000000000000000 - $custom_total ) / $qty ) ) {
					return new \WP_Error( 'quote_custom_invalid', __( 'Invalid custom charge amount.', 'hvacb' ) );
				}
				$custom_total += $unit * $qty;
				$custom_lines[] = $line;
				continue;
			}
			if ( $vid < 1 || (int) ( $line['product_id'] ?? 0 ) < 1 ) {
				return new \WP_Error( 'quote_product_invalid', __( 'Quotation requires a native catalogue product.', 'hvacb' ) );
			}
			$catalogue_lines[] = $line;
			$items[] = array( 'object_id' => $vid, 'post_id' => (int) $line['product_id'],
				'quantity' => $qty, 'has_custom_price' => true, 'unit_price' => $unit );
		}
		$variation_class = '\FluentCart\App\Models\ProductVariation';
		if ( ! class_exists( $variation_class ) ) { return new \WP_Error( 'quote_product_model_unavailable', __( 'Product catalogue cannot be verified.', 'hvacb' ) );
		}
		$ids = array_values( array_unique( array_map( static function ( $x ) { return (int) $x['object_id']; }, $items ) ) );
		$variations = $variation_class::query()->whereIn( 'id', $ids )->get();
		if ( count( $variations ) !== count( $ids ) ) { return new \WP_Error( 'quote_item_missing', __( 'A quoted product is no longer available.', 'hvacb' ) );
		}
		foreach ( $variations as $variation ) {
			if ( 'active' !== (string) $variation->item_status ||
				'publish' !== get_post_status( (int) $variation->post_id ) ||
				'subscription' === (string) $variation->payment_type ) {
				return new \WP_Error( 'quote_item_unavailable', __( 'A quoted product is inactive or no longer a one-time purchase.', 'hvacb' ) );
			}
		}
		if ( ! $items ) { return new \WP_Error( 'quote_empty', __( 'Add at least one catalogue product or service.', 'hvacb' ) );
		}
		try {
			$native = $price_class::price( array( 'currency' => $currency, 'order_items' => $items, 'discount' => array( 'value' => 0 ) ), (string) ( $booking['customer_email'] ?? '' ) );
			if ( is_wp_error( $native ) ) { return $native;
			}
			if ( ! is_array( $native ) || ! isset( $native['subtotal'], $native['quote_revision'] ) ) {
				return new \WP_Error( 'quote_native_invalid', __( 'The store did not provide a valid pricing preview.', 'hvacb' ) );
			}
			if ( $currency !== strtoupper( (string) ( $native['quote']['currency'] ?? '' ) ) ) {
				return new \WP_Error( 'quote_currency_mismatch', __( 'The store and booking currencies must agree before quoting.', 'hvacb' ) );
			}
			$subtotal = (int) $native['subtotal'];
			$discount = (int) ( $native['manual_discount_total'] ?? 0 ) + (int) ( $native['coupon_discount_total'] ?? 0 );
			$base = (int) $native['total'] + $custom_total;
			if ( $base < 0 || $base > 9000000000000000 ) { return new \WP_Error( 'quote_overflow', __( 'Quotation exceeds supported financial limits.', 'hvacb' ) );
			}
			$tax_enabled = $tax_module::isTaxEnabled();
			$tax = 0;
			$exclusive = 0;
			$tax_status = $tax_enabled ? 'address_required' : 'not_applicable';
			$tax_details = array();
			if ( $tax_enabled ) {
				$tax_settings = ( new $tax_module() )->getSettings();
				$basis = (string) ( $tax_settings['tax_calculation_basis'] ?? 'shipping' );
				$service = json_decode( (string) ( $booking['service_address'] ?? '' ), true );
				$shipping = is_array( $service ) ? array(
					'country' => $service['country'] ?? '',
					'state' => $service['state'] ?? '',
					'city' => $service['city'] ?? '',
					'postcode' => $service['postal_code'] ?? '',
				) : array();
				$address = $tax_class::resolveAddressForBasis( $basis, $billing, $shipping );
				$country = strtoupper( trim( (string) ( $address['country'] ?? '' ) ) );
				$state = trim( (string) ( $address['state'] ?? '' ) );
				$postcode = trim( (string) ( $address['postcode'] ?? '' ) );
				if ( '' !== $country && ! ( in_array( $country, array( 'US', 'IN' ), true ) && ( '' === $state || '' === $postcode ) ) ) {
				$tax_input = array();
				foreach ( (array) $native['items'] as $index => $item ) {
					$tax_input[] = array(
						'post_id' => (int) ( $catalogue_lines[$index]['product_id'] ?? 0 ),
						'object_id' => (int) ( $catalogue_lines[$index]['variation_id'] ?? 0 ),
						'qty' => (int) ( $item['quantity'] ?? 0 ),
						'subtotal' => (int) ( $item['subtotal'] ?? 0 ),
						'discount_total' => (int) ( $item['discount_total'] ?? 0 ) + (int) ( $item['manual_discount'] ?? 0 ),
						'other_info' => (array) ( $item['other_info'] ?? array() ),
					);
				}
				foreach ( $custom_lines as $custom ) {
					$tax_input[] = array( 'is_fee' => true, 'title' => (string) $custom['name'],
						'qty' => 1, 'quantity' => 1,
						'subtotal' => (int) $custom['unit_minor'] * (int) $custom['quantity'],
						'discount_total' => 0 );
				}
				$tax_details = $tax_class::calculate( $tax_input, $address, $tax_settings );
				if ( ! is_array( $tax_details ) ) {
					return new \WP_Error( 'quote_tax_unavailable', __( 'The store could not calculate tax for this address.', 'hvacb' ) );
				}
				$tax = (int) ( $tax_details['tax_total'] ?? 0 );
				$exclusive = (int) ( $tax_details['exclusive_tax_total'] ?? $tax );
				$tax_status = 'calculated';
				}
			}
			return array(
				'currency' => $currency,
				'subtotal_minor' => $subtotal + $custom_total,
				'custom_minor' => $custom_total,
				'discount_minor' => $discount,
				'tax_minor' => $tax,
				'exclusive_tax_minor' => $exclusive,
				'total_minor' => $base + $exclusive,
				'tax_status' => $tax_status,
				'native_revision' => (string) $native['quote_revision'],
				'tax_country' => (string) ( $tax_details['tax_country'] ?? ( $country ?? '' ) ),
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'quote_pricing_failed', __( 'Native quotation pricing could not be calculated. Review the catalogue and tax settings.', 'hvacb' ) );
		}
	}
}
