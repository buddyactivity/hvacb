<?php
namespace HVACB\Commerce;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Mirror native FluentCart order lines and subtotal onto the booking after
 * creation, direct native edits, and separately authorized extra work.
 * Open enquiries remain quotation-owned; converted quotations keep their
 * original versioned quote immutable while the native order becomes current.
 * Never writes a FluentCart order, tax or payment.
 */
final class OrderLineSync {
	public static function sync( array $booking, $order ): bool {
		if ( ! $order || ! empty( $booking['is_enquiry'] ) || 'success' !== (string) ( $booking['status'] ?? '' ) ) { return true;
		}
		$quote = \HVACB\Booking\QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( $quote && ( 'ordered' !== (string) $quote['status'] || (int) ( $quote['order_id'] ?? 0 ) !== (int) $order->id ) ) { return true;
		}
		if ( ( method_exists( $order, 'isSubscription' ) && $order->isSubscription() ) || (string) $order->type === 'refund' ) { return true;
		}
		$repo = new BookingRepository();
		$old = $repo->items( (int) $booking['id'] );
		$existing = array();
		foreach ( $old as $item ) {
			if ( (int) $item['variant_id'] > 0 ) { $existing[(int) $item['variant_id']] = $item;
			}
		}
		// A prepaid plan can price covered units down on the order itself; the booking keeps the list price (its
		// discount already counts the plan), so only a booking that really used a plan is treated this way.
		$plan_cover = ! empty( $booking['entitlement_id'] ) ? (int) ( $booking['plan_discount_minor'] ?? 0 ) : 0;
		$rows = $order->order_items;
		if ( ! $rows ) { $rows = $order->order_items()->get();
		}
		$next = array();
		foreach ( $rows as $item ) {
			$payment_type = (string) ( $item->payment_type ?? 'onetime' );
			if ( 'subscription' === $payment_type || 'adjustment' === $payment_type || 'refund' === $payment_type ) { return true;
			}
			$vid = (int) ( $item->object_id ?? 0 );
			$pid = (int) ( $item->post_id ?? 0 );
			$is_custom = $vid < 1 || $pid < 1;
			$name = trim( (string) ( $is_custom ? ( $item->title ?: $item->post_title ) : $item->post_title ) );
			$variation_label = trim( (string) ( $item->title ?? '' ) );
			if ( ! $is_custom && '' !== $variation_label && $variation_label !== $name ) { $name .= ' — ' . $variation_label;
			}
			if ( '' === $name ) { $name = $variation_label;
			}
			$qty = (int) $item->quantity;
			if ( $qty < 1 || $qty > 999 || (int) $item->subtotal < 0 || '' === $name ) { return false;
			}
			$source = $existing[$vid] ?? array();
			// The order only knows the product name. A free first-booking line keeps the label that says why it costs nothing.
			if ( $source && 0 === (int) $item->unit_price && \HVACB\Loyalty\RewardLabels::is_free( $source ) ) {
				$name = (string) $source['product_name'];
			}
			$unit = (int) $item->unit_price;
				$line = (int) $item->subtotal;
				if ( $source && $plan_cover > 0 && ! \HVACB\Loyalty\RewardLabels::is_free( $source )
					&& (int) $source['quantity'] === $qty && (int) $source['unit_minor'] > $unit ) {
					$list = (int) $source['unit_minor'];
					$name = \HVACB\Loyalty\RewardLabels::covered_name( $name, ( $list - $unit ) * $qty );
					$unit = $list;
					$line = $list * $qty;
				}
				$next[] = array(
				'product_id' => $is_custom ? 0 : $pid, 'variant_id' => $is_custom ? 0 : $vid,
				'name' => $name, 'sku' => (string) ( $source['sku'] ?? '' ),
				'quantity' => $qty, 'unit_minor' => $unit,
				'line_minor' => $line,
				'duration_minutes' => (int) ( $source['duration_minutes'] ?? 0 ),
				'pricing_mode' => (string) ( $source['pricing_mode'] ?? 'fixed' ),
				'components' => ! empty( $source['components'] ) ? json_decode( (string) $source['components'], true ) : null,
			);
		}
		if ( ! $next ) { return false;
		}
		$normalized_old = array();
		foreach ( $old as $item ) {
			$normalized_old[] = array(
				(int) $item['product_id'], (int) $item['variant_id'], (string) $item['product_name'],
				(int) $item['quantity'], (int) $item['unit_minor'], (int) $item['line_minor'],
			);
		}
		$normalized_new = array();
		foreach ( $next as $item ) {
			$normalized_new[] = array(
				(int) $item['product_id'], (int) $item['variant_id'], (string) $item['name'],
				(int) $item['quantity'], (int) $item['unit_minor'], (int) $item['line_minor'],
			);
		}
		// The booking subtotal is the list price. Units a plan priced down are missing from the order subtotal; they are
		// exactly what the booking's discount holds beyond the discount left on the order.
		$gross = (int) $order->subtotal;
		if ( $plan_cover > 0 ) {
			$on_order = (int) ( $order->manual_discount_total ?? 0 ) + (int) ( $order->coupon_discount_total ?? 0 );
			$gross += min( $plan_cover, max( 0, (int) ( $booking['discount_minor'] ?? 0 ) - $on_order ) );
		}
		$changed = $normalized_old !== $normalized_new || (int) $booking['subtotal_minor'] !== $gross;
		if ( $normalized_old !== $normalized_new ) {
			if ( ! $repo->replace_items( (int) $booking['id'], $next ) ) { return false;
			}
		}
		if ( (int) $booking['subtotal_minor'] !== $gross &&
			! $repo->update( (int) $booking['id'], array( 'subtotal_minor' => $gross ) ) ) { return false;
		}
		if ( $changed ) {
			$latest = $repo->find( (int) $booking['id'] );
			if ( $latest ) { do_action( 'hvacb_booking_products_updated', $latest );
			}
		}
		return true;
	}
}
