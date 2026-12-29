<?php
namespace HVACB\Booking;

use HVACB\Commerce\OrderAdapter;
use HVACB\Commerce\OrderException;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Commerce\OrderRequest;

defined( 'ABSPATH' ) || exit;

/**
 * One-way conversion of an EXACT customer-approved quote to a native order.
 * The approved lines, prices and tax preview are ALWAYS reread server-side.
 */
final class QuoteOrders {
	public static function convert( array $booking, int $actor ) {
		global $wpdb;
		if ( ! current_user_can( 'hvacb_manage_settings' ) || $actor < 1 ) {
			return new \WP_Error( 'quote_order_denied', __( 'Only an authorized manager may create an approved quotation order.', 'hvacb' ) );
		}
		if ( 'success' !== (string) $booking['status'] || empty( $booking['is_enquiry'] ) ) {
			return new \WP_Error( 'quote_order_invalid', __( 'This booking is not an open enquiry.', 'hvacb' ) );
		}
		$repo = new BookingRepository();
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( ! $quote || 'approved' !== (string) $quote['status'] || (int) $quote['version'] !== (int) $quote['decision_version'] || ( '' === (string) $quote['signed_name'] && ! QuoteFlow::has_verbal_approval( $quote ) ) ) {
			return new \WP_Error( 'quote_order_unapproved', __( 'The customer must authorize the current quotation before order creation.', 'hvacb' ) );
		}
		if ( $repo->order_link( (int) $booking['id'] ) ) {
			return new \WP_Error( 'quote_order_existing', __( 'An order already exists or requires reconciliation. Never create a duplicate.', 'hvacb' ) );
		}
		$option = QuoteOptions::choice( $quote );
		if ( ! $option || ( QuoteOptions::enabled( $quote )
			&& ! QuoteOptions::valid_selection( $quote, (string) $quote['selected_option_key'] ) ) ) {
			return new \WP_Error( 'quote_option_unapproved', __( 'No valid approved quotation option was recorded.', 'hvacb' ) );
		}
		$lines = (array) $option['lines'];
		$billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$billing = is_array( $billing ) ? $billing : array();
		$preview = QuotePricing::preview( $booking, $lines, $billing );
		if ( is_wp_error( $preview ) ) { return $preview;
		}
		$accepted = (array) $option['pricing'];
		if ( 'address_required' === $preview['tax_status'] ||
			! isset( $accepted['native_revision'] ) ||
			! hash_equals( (string) $accepted['native_revision'], (string) $preview['native_revision'] ) ||
			(int) ( $accepted['total_minor'] ?? -1 ) !== (int) $preview['total_minor'] ) {
			return new \WP_Error( 'quote_order_repriced', __( 'Prices or tax conditions changed since approval. Prepare and reapprove a revised quote.', 'hvacb' ) );
		}
		$service = json_decode( (string) ( $booking['service_address'] ?? '' ), true );
		$service = is_array( $service ) ? $service : array();
		$address = array(
			'line1' => $service['address_line1'] ?? '', 'line2' => $service['address_line2'] ?? '',
			'city' => $service['city'] ?? '', 'state' => $service['state'] ?? '',
			'postcode' => $service['postal_code'] ?? '', 'country' => $service['country'] ?? '',
		);
		$order_lines = array();
		foreach ( $lines as $line ) {
			if ( 'custom' === (string) ( $line['kind'] ?? '' ) ) { continue;
			}
			$order_lines[] = array( 'variation_id' => (int) $line['variation_id'], 'quantity' => (int) $line['quantity'], 'free' => false );
		}
		try {
			$request = OrderRequest::from_array( array(
				'booking_id' => (int) $booking['id'],
				'request_key' => (string) $booking['booking_id'],
				'approved_quote_id' => (int) $quote['id'],
				'actor_user_id' => $actor,
				'customer' => array(
					'email' => (string) $booking['customer_email'],
					'name' => (string) $booking['customer_name'],
					'phone' => (string) $booking['customer_phone'],
					'service_location' => (string) $booking['service_location'],
					'address' => $address, 'billing_address' => $billing,
					'billing_same_as_service' => false,
				),
				'lines' => $order_lines,
				'discount_minor' => 0,
				'note' => 'Customer-approved booking ' . $booking['booking_id'] . ' quote v' . (int) $quote['version'] . ', option: ' . (string) $option['title'],
			) );
			$created = ( new OrderAdapter( new OrderLinkStore() ) )->create( $request );
		} catch ( OrderException $e ) {
			return new \WP_Error( $e->error_code(), __( 'The native order could not be created. Inspect the order link before retrying.', 'hvacb' ) );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'quote_order_failed', __( 'The native order could not be created. Inspect the order link before retrying.', 'hvacb' ) );
		}
		$order_id = (int) ( $created['order_id'] ?? 0 );
		// The native custom-item endpoint requires an existing order. Append
		// approved one-off labour/parts BEFORE payment is made available.
		$custom_helper = '\\FluentCart\\App\\Helpers\\OrderItemHelper';
		foreach ( $lines as $line ) {
			if ( 'custom' !== (string) ( $line['kind'] ?? '' ) ) { continue;
			}
			try {
				if ( ! class_exists( $custom_helper ) ) { throw new \RuntimeException( 'native_custom_unavailable' );
				}
				( new $custom_helper() )->processCustom( array(
					'title' => (string) $line['name'],
					'quantity' => (int) $line['quantity'],
					'price' => (int) $line['unit_minor'],
					// Preserve the staff-selected nature of this one-off charge.
					'fulfillment_type' => 'labour' === (string) ( $line['custom_type'] ?? 'part' ) ? 'digital' : 'physical',
				), $order_id );
			} catch ( \Throwable $e ) {
				$wpdb->update( $wpdb->prefix . 'hvacb_quotes',
					array( 'status' => 'attention', 'order_id' => $order_id ),
					array( 'id' => (int) $quote['id'], 'status' => 'approved' ) );
				return new \WP_Error( 'quote_custom_add_attention',
					__( 'Order was created but adding an approved custom item failed. Payment is blocked until reviewed.', 'hvacb' ) );
			}
		}
		$class = '\FluentCart\App\Models\Order';
		$order = class_exists( $class ) && $order_id > 0 ? $class::query()->find( $order_id ) : null;
		$table = $wpdb->prefix . 'hvacb_quotes';
		if ( ! $order || (int) $order->total_amount !== (int) $accepted['total_minor']
			|| strtoupper( (string) $order->currency ) !== strtoupper( (string) $booking['currency'] ) ) {
			$wpdb->update( $table, array( 'status' => 'attention', 'order_id' => $order_id ), array( 'id' => (int) $quote['id'], 'status' => 'approved' ) );
			return new \WP_Error( 'quote_order_total_mismatch', __( 'Native order was created but its final amount differs from the approved quote. Payment is blocked until reviewed.', 'hvacb' ) );
		}
		$current = $repo->items( (int) $booking['id'] );
		$old = array();
		foreach ( $current as $item ) { $old[ (int) $item['variant_id'] ] = $item;
		}
		$items = array();
		foreach ( $lines as $line ) {
			$qty = (int) $line['quantity'];
			$vid = (int) $line['variation_id'];
			$items[] = array(
				'product_id' => (int) $line['product_id'], 'variant_id' => $vid,
				'name' => (string) $line['name'], 'sku' => (string) ( $line['sku'] ?? '' ),
				'quantity' => $qty, 'unit_minor' => (int) $line['unit_minor'],
				'line_minor' => $qty * (int) $line['unit_minor'],
				'duration_minutes' => (int) ( $old[$vid]['duration_minutes'] ?? 0 ),
				'pricing_mode' => 'estimate',
			);
		}
		if ( ! $repo->replace_items( (int) $booking['id'], $items ) ) {
			$wpdb->update( $table, array( 'status' => 'attention', 'order_id' => $order_id ), array( 'id' => (int) $quote['id'], 'status' => 'approved' ) );
			return new \WP_Error( 'quote_order_items_unsynced', __( 'Order exists but booking items require reconciliation. No payment invitation was sent.', 'hvacb' ) );
		}
		if ( ! $repo->update( (int) $booking['id'], array(
			'is_enquiry' => 0, 'has_estimate' => 1,
			'subtotal_minor' => (int) $order->subtotal,
			'tax_minor' => (int) $order->tax_total,
			'total_minor' => (int) $order->total_amount,
			'payment_state' => 'unpaid', 'paid_minor' => (int) $order->total_paid,
		) ) ) {
			$wpdb->update( $table, array( 'status' => 'attention', 'order_id' => $order_id ), array( 'id' => (int) $quote['id'], 'status' => 'approved' ) );
			return new \WP_Error( 'quote_order_booking_unsynced', __( 'Order exists but booking synchronization requires manual attention.', 'hvacb' ) );
		}
		$marked = $wpdb->update( $table, array(
			'status' => 'ordered', 'order_id' => $order_id,
			'updated_by' => $actor, 'updated_at' => current_time( 'mysql', true ),
		), array( 'id' => (int) $quote['id'], 'status' => 'approved', 'version' => (int) $quote['version'] ) );
		if ( 1 !== (int) $marked ) {
			return new \WP_Error( 'quote_order_finalize_attention', __( 'Order created but quote finalization requires attention. Do not duplicate the order.', 'hvacb' ) );
		}
		$final = $repo->find( (int) $booking['id'] );
		do_action( 'hvacb_enquiry_ordered', $final );
		do_action( 'hvacb_quote_ordered', $final, $order_id, (int) $quote['id'] );
		return $final;
	}
}
