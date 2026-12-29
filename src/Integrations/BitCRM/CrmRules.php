<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure decisions for the Bit CRM sync. No WordPress, no Bit CRM calls. */
final class CrmRules {
	/** The product source Bit CRM Pro's own FluentCart picker stores on a line (FluentCartProductService::MODULE_NAME). */
	const FLUENTCART_SOURCE = 'fluent_cart_product';

	/**
	 * Who owns the CRM records for a booking.
	 *   deal    = the staff member assigned to this booking right now (when "assign to booking staff" is on);
	 *             with nobody assigned, the account owner; with no account owner either, the contact's current owner.
	 *             It follows the booking every time it syncs, because HVACB is the only writer.
	 *   contact = by default the account owner, set once on a contact that has no owner. It never follows a booking
	 *             and is never a staff member: a contact outlives any one job, and each deal names who did the work.
	 *             When the owner keeps returning customers with their usual team member, the contact is owned by that
	 *             team member instead: the one who first looked after the customer, even if a visit went to someone else.
	 *
	 * @param int  $account_owner_id WordPress user accountable for customers (business owner or manager), 0 = none set
	 * @param bool $keep_usual       the "usual team member" option is on
	 * @param int  $usual_user_id    WordPress user of the customer's usual team member, 0 = none yet
	 * @return array{contact:int,deal:int}
	 */
	public static function owners( $assign_staff, $staff_user_id, $account_owner_id, $current_contact_owner, $keep_usual = false, $usual_user_id = 0 ) {
		$staff   = abs( (int) $staff_user_id );
		$account = abs( (int) $account_owner_id );
		$current = abs( (int) $current_contact_owner );
		$usual   = abs( (int) $usual_user_id );
		$deal    = ( $assign_staff && $staff ) ? $staff : ( $account ?: $current );
		if ( $keep_usual ) {
			// No team member has looked after them yet: leave the contact unowned until one does.
			$want    = $usual ?: ( $current ? 0 : $staff );
			$contact = ( $want && $want !== $current ) ? $want : 0;
		} else {
			$contact = $current ? 0 : $account;
		}
		return array( 'contact' => (int) $contact, 'deal' => (int) $deal );
	}

	/**
	 * Which contact a booking attaches to.
	 *   booking_contact : an id already stored on this booking is trusted (retries);
	 *   email_contact   : found by email; only a VERIFIED customer may claim it;
	 *   phone alone is never enough to claim someone's identity.
	 *
	 * @return array{action:string,contact_id:int} action = reuse | create
	 */
	public static function contact( $verified, $booking_contact_id, $email_contact_id ) {
		if ( (int) $booking_contact_id > 0 ) {
			return array( 'action' => 'reuse', 'contact_id' => (int) $booking_contact_id );
		}
		if ( $verified && (int) $email_contact_id > 0 ) {
			return array( 'action' => 'reuse', 'contact_id' => (int) $email_contact_id );
		}
		return array( 'action' => 'create', 'contact_id' => 0 );
	}

	/**
	 * Bit CRM needs a last name. A single name gets a zero-width last name on
	 * create, then the field is cleared so staff do not see a placeholder.
	 *
	 * @return array{first:string,last:string,single:bool}
	 */
	public static function split_name( $name ) {
		$parts = array_values( array_filter( preg_split( '/\s+/', trim( (string) $name ) ) ) );
		if ( ! $parts ) {
			return array( 'first' => '', 'last' => '', 'single' => false );
		}
		if ( 1 === count( $parts ) ) {
			return array( 'first' => $parts[0], 'last' => '', 'single' => true );
		}
		return array( 'first' => $parts[0], 'last' => implode( ' ', array_slice( $parts, 1 ) ), 'single' => false );
	}

	/**
	 * Mark the estimate-priced lines of an OPEN enquiry (no quote sent yet) as not priced.
	 * Only an enquiry is unpriced: an estimate line on a normal booking was accepted at its listed
	 * price and has an order, so it stays a real price. Lines of a sent or approved quote are
	 * real prices too and never pass through here.
	 *
	 * @param array $lines booking lines (pricing_mode: fixed|estimate)
	 * @return array the same lines, estimate ones flagged estimate_pending
	 */
	public static function mark_estimates( array $lines ) {
		foreach ( $lines as $i => $l ) {
			if ( 'estimate' === (string) ( $l['pricing_mode'] ?? 'fixed' ) ) {
				$lines[ $i ]['estimate_pending'] = true;
			}
		}
		return $lines;
	}

	/** Minor-unit total of the lines that have a real price (estimate_pending lines count as nothing). */
	public static function fixed_total( array $lines ) {
		$sum = 0;
		foreach ( $lines as $l ) {
			if ( ! empty( $l['estimate_pending'] ) ) {
				continue;
			}
			$sum += (int) $l['unit_minor'] * max( 1, (int) $l['quantity'] );
		}
		return $sum;
	}

	/**
	 * Deal line rows from an order summary to Bit CRM's shape.
	 *
	 * A line backed by a FluentCart variation is written exactly as Bit CRM's own FluentCart product
	 * picker writes it: product_id = the variation id, product_code = the SKU, source = fluent_cart_product.
	 * That is what lets the CRM show the real product and report on it. The variation id is
	 * `variant_id` on booking lines and `variation_id` on quote lines. A quote's custom labour or
	 * part line has no variation, so it stays a plain named line and claims no product identity.
	 *
	 * An estimate_pending line is sent at 0 with a description that says so, and keeps the listed
	 * price in the words only, so the CRM never counts an unconfirmed price as money.
	 *
	 * A line taken from a FluentCart order (InvoiceRules::lines) also carries its real tax_rate and
	 * discount_percentage, which pass straight through so the CRM's line totals match FluentCart's.
	 *
	 * @param array $lines [{product_name|name, quantity, unit_minor, variant_id|variation_id, sku, estimate_pending, tax_rate, discount_percentage}]
	 */
	public static function deal_lines( array $lines, $decimals ) {
		$out = array();
		$div = 10 ** (int) $decimals;
		foreach ( $lines as $l ) {
			$pending = ! empty( $l['estimate_pending'] );
			$row     = array(
				'product_name' => (string) ( $l['product_name'] ?? $l['name'] ?? '' ),
				'unit_price'   => $pending ? 0 : round( (int) $l['unit_minor'] / $div, (int) $decimals ),
				'quantity'     => max( 1, (int) $l['quantity'] ),
			);
			if ( $pending ) {
				$row['description'] = 'Estimate: final price confirmed after inspection. Listed from ' . number_format( (int) $l['unit_minor'] / $div, (int) $decimals ) . '.';
			}
			if ( isset( $l['tax_rate'] ) ) {
				$row['tax_rate'] = (float) $l['tax_rate'];
			}
			if ( isset( $l['discount_percentage'] ) ) {
				$row['discount_percentage'] = (float) $l['discount_percentage'];
			}
			$variation = (int) ( $l['variation_id'] ?? $l['variant_id'] ?? 0 );
			if ( $variation > 0 ) {
				$row['product_id']     = (string) $variation;
				$row['product_code']   = (string) ( $l['sku'] ?? '' );
				$row['product_source'] = self::FLUENTCART_SOURCE;
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Seconds to wait before the next try after $attempts failures; 0 = give up (a person looks). */
	public static function retry_delay( $attempts ) {
		$steps = array( 1 => 60, 2 => 300, 3 => 1800, 4 => 7200 );
		return $steps[ (int) $attempts ] ?? 0;
	}
}
