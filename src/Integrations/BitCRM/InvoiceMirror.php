<?php
namespace HVACB\Integrations\BitCRM;

use HVACB\Booking\BookingRepository;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a read-only copy of a booking's FluentCart order on its Bit CRM deal.
 *
 * FluentCart is the invoice: it owns the number, tax, payments and refunds. This reads the order and
 * hands a copy to BitCRMInvoiceGateway, so an owner who opens the deal sees what was invoiced, what was
 * paid and what came back. Nothing flows back to FluentCart, and nothing is emailed.
 *
 * It runs after every successful deal sync. Those already fire on order creation, payment, refund and
 * on products added to or removed from the order, so the copy follows all of them without its own triggers.
 * Any failure is logged and swallowed: the copy must never fail a booking's CRM sync.
 */
final class InvoiceMirror {

	public static function register() {
		add_action( 'hvacb_crm_synced', array( __CLASS__, 'on_synced' ), 10, 2 );
	}

	public static function on_synced( $booking_id, $result ) {
		try {
			self::sync( (int) $booking_id, (int) ( is_array( $result ) ? ( $result['deal_id'] ?? 0 ) : 0 ) );
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] Bit CRM invoice copy failed for booking ' . (int) $booking_id . ': ' . $e->getMessage() );
		}
	}

	public static function sync( int $booking_id, int $deal_id ) {
		if ( $deal_id < 1 || ! BitCRMGateway::available() ) {
			return;
		}
		$booking = ( new BookingRepository() )->find( $booking_id );
		if ( ! $booking || ! empty( $booking['is_test'] ) ) {
			return;
		}
		$doc = self::document( $booking );
		if ( ! $doc ) {
			return;
		}
		$res = BitCRMInvoiceGateway::mirror( $deal_id, array(
			'order_id'    => $doc['order_id'],
			'number'      => $doc['number'],
			'currency'    => $doc['currency'],
			'decimals'    => $doc['decimals'],
			'total_minor' => $doc['total_minor'],
			'issued_at'   => $doc['issued_at'],
			'lines'       => CrmRules::deal_lines( $doc['lines'], $doc['decimals'] ),
			'payments'    => $doc['payments'],
		) );
		if ( empty( $res['ok'] ) ) {
			error_log( '[HVACB] Bit CRM invoice copy failed for booking ' . $booking_id . ': ' . (string) ( $res['error'] ?? 'unknown' ) );
		} elseif ( ! empty( $res['mismatch'] ) ) {
			error_log( '[HVACB] Bit CRM invoice copy for booking ' . $booking_id . ' totals ' . $res['amount'] . ' but FluentCart order #' . $doc['order_id'] . ' totals ' . $doc['total_minor'] . ' minor. Check discounts, fees or shipping on the order.' );
		}
	}

	/**
	 * The booking's FluentCart order as plain data, or null when there is no ordinary one-time order yet
	 * (an open enquiry, a plan order, a refund order, a link that needs attention).
	 *
	 * @return array|null order_id, number, currency, decimals, total_minor, issued_at, lines, payments
	 */
	public static function document( array $booking ) {
		if ( ! class_exists( '\FluentCart\App\Models\Order' ) ) {
			return null;
		}
		$repo = new BookingRepository();
		$link = $repo->order_link( (int) $booking['id'] );
		if ( ! $link || ! in_array( (string) $link['state'], array( 'created', 'ready' ), true ) || (int) ( $link['order_id'] ?? 0 ) < 1 ) {
			return null;
		}
		$order = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $link['order_id'] );
		if ( ! $order || 'refund' === (string) $order->type || ( method_exists( $order, 'isSubscription' ) && $order->isSubscription() ) ) {
			return null;
		}
		$items = array();
		$vids  = array();
		foreach ( $order->order_items as $it ) {
			if ( in_array( (string) ( $it->payment_type ?? 'onetime' ), array( 'subscription', 'adjustment', 'refund' ), true ) ) {
				return null;
			}
			$items[] = array(
				'object_id'      => (int) $it->object_id,
				'post_id'        => (int) $it->post_id,
				'post_title'     => (string) $it->post_title,
				'title'          => (string) $it->title,
				'quantity'       => (int) $it->quantity,
				'unit_price'     => (int) $it->unit_price,
				'discount_total' => (int) $it->discount_total,
				'tax_amount'     => (int) $it->tax_amount,
			);
			if ( (int) $it->object_id > 0 ) {
				$vids[] = (int) $it->object_id;
			}
		}
		if ( ! $items ) {
			return null;
		}
		$skus = array();
		if ( $vids && class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			foreach ( \FluentCart\App\Models\ProductVariation::query()->whereIn( 'id', $vids )->get() as $v ) {
				$skus[ (int) $v->id ] = (string) ( $v->sku ?? '' );
			}
		}
		$charges = array();
		if ( class_exists( '\FluentCart\App\Models\OrderTransaction' ) ) {
			$rows = \FluentCart\App\Models\OrderTransaction::query()
				->where( 'order_id', (int) $order->id )->where( 'transaction_type', 'charge' )->where( 'status', 'succeeded' )
				->orderBy( 'id' )->get();
			foreach ( $rows as $t ) {
				$charges[] = array(
					'id'               => (int) $t->id,
					'total'            => (int) $t->total,
					'payment_method'   => (string) $t->payment_method,
					'vendor_charge_id' => (string) ( $t->vendor_charge_id ?? '' ),
					'created_at'       => (string) $t->created_at,
				);
			}
		}
		$lines = InvoiceRules::lines( $items, $skus );

		// The order only knows a free line's product name. Keep the booking's label that says why it is free.
		$by_variant = array();
		foreach ( $repo->items( (int) $booking['id'] ) as $row ) {
			if ( (int) $row['variant_id'] > 0 ) {
				$by_variant[ (int) $row['variant_id'] ] = $row;
			}
		}
		foreach ( $lines as $i => $line ) {
			$source = isset( $line['variant_id'] ) ? ( $by_variant[ (int) $line['variant_id'] ] ?? null ) : null;
			if ( $source && (int) $line['unit_minor'] < (int) $source['unit_minor'] && \HVACB\Loyalty\RewardLabels::is_covered( $source ) ) {
				$lines[ $i ]['product_name'] = (string) $source['product_name'];
				continue;
			}
			if ( $source && 0 === (int) $line['unit_minor'] && \HVACB\Loyalty\RewardLabels::is_free( $source ) ) {
				$lines[ $i ]['product_name'] = (string) $source['product_name'];
			}
		}

		return array(
			'order_id'    => (int) $order->id,
			'number'      => '' !== (string) $order->invoice_no ? (string) $order->invoice_no : '#' . (int) $order->id,
			'currency'    => (string) $order->currency,
			'decimals'    => Currency::decimals( (string) $order->currency ),
			'total_minor' => (int) $order->total_amount,
			'issued_at'   => (string) $order->created_at,
			'lines'       => $lines,
			'payments'    => InvoiceRules::payments( $charges, (int) $order->total_refund ),
		);
	}
}
