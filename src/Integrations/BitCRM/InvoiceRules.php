<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure shaping of a FluentCart order into the read-only copy Bit CRM shows on the deal.
 * FluentCart owns the invoice, tax and payments; this only reshapes them. No WordPress, no Bit CRM calls.
 */
final class InvoiceRules {
	/** Stamped on the Bit CRM invoice and its payment rows so the copy is recognised and never offered for online payment. */
	const PROVIDER = 'fluentcart';

	/** FluentCart orders have no due date; the copy is due this many days after the order. */
	const DUE_DAYS = 7;

	/**
	 * Order lines as the shared CRM line shape (see CrmRules::deal_lines).
	 *
	 * Tax rate is read from FluentCart's own tax on the line, never assumed: tax / (price after discount).
	 * A line with no catalogue product (custom labour or part) carries no variation id.
	 *
	 * @param array[] $items FluentCart order items: object_id, post_id, post_title, title, quantity, unit_price, discount_total, tax_amount
	 * @param array   $skus  variation id => SKU
	 * @return array[] product_name, quantity, unit_minor, tax_rate, discount_percentage, and for catalogue lines variant_id + sku
	 */
	public static function lines( array $items, array $skus = array() ) {
		$out = array();
		foreach ( $items as $i ) {
			$vid    = (int) ( $i['object_id'] ?? 0 );
			$pid    = (int) ( $i['post_id'] ?? 0 );
			$custom = $vid < 1 || $pid < 1;
			$title  = trim( (string) ( $i['title'] ?? '' ) );
			$name   = trim( (string) ( $custom ? ( '' !== $title ? $title : ( $i['post_title'] ?? '' ) ) : ( $i['post_title'] ?? '' ) ) );
			if ( ! $custom && '' !== $title && $title !== $name ) {
				$name .= ' — ' . $title;
			}
			if ( '' === $name ) {
				$name = $title;
			}
			$qty      = max( 1, (int) ( $i['quantity'] ?? 1 ) );
			$unit     = max( 0, (int) ( $i['unit_price'] ?? 0 ) );
			$gross    = $unit * $qty;
			$discount = min( $gross, max( 0, (int) ( $i['discount_total'] ?? 0 ) ) );
			$base     = $gross - $discount;
			$row      = array(
				'product_name'        => $name,
				'quantity'            => $qty,
				'unit_minor'          => $unit,
				'tax_rate'            => $base > 0 ? round( (int) ( $i['tax_amount'] ?? 0 ) / $base * 100, 2 ) : 0.0,
				'discount_percentage' => $gross > 0 ? round( $discount / $gross * 100, 4 ) : 0.0,
			);
			if ( ! $custom ) {
				$row['variant_id'] = $vid;
				$row['sku']        = (string) ( $skus[ $vid ] ?? '' );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Payment rows for the Bit CRM ledger, one per successful FluentCart charge.
	 * Refunds are spread over the charges oldest first, so each row says how much of it came back.
	 *
	 * @param array[] $charges succeeded charges, oldest first: id, total (minor), payment_method, vendor_charge_id, created_at (UTC)
	 * @param int     $refund_total money refunded on the order (minor)
	 * @return array[] ref, minor, refunded_minor, method, reference, paid_at
	 */
	public static function payments( array $charges, $refund_total ) {
		$left = max( 0, (int) $refund_total );
		$out  = array();
		foreach ( $charges as $c ) {
			$amount = max( 0, (int) ( $c['total'] ?? 0 ) );
			$back   = min( $amount, $left );
			$left  -= $back;
			$out[]  = array(
				'ref'            => 'fct_txn_' . (int) $c['id'],
				'minor'          => $amount,
				'refunded_minor' => $back,
				'method'         => (string) ( $c['payment_method'] ?? '' ),
				'reference'      => (string) ( $c['vendor_charge_id'] ?? '' ),
				'paid_at'        => (string) ( $c['created_at'] ?? '' ),
			);
		}
		return $out;
	}

	/** Minor units to the 4-decimal string Bit CRM stores money in. */
	public static function money( $minor, $decimals ) {
		return number_format( (int) $minor / ( 10 ** (int) $decimals ), 4, '.', '' );
	}
}
