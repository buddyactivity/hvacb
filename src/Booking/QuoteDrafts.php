<?php
namespace HVACB\Booking;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Quotation draft storage. A quote belongs to exactly one booking. Each save
 * creates an immutable version; no payment, catalogue price or order is changed.
 * A quoted price is expressed in the booking currency's minor units.
 */
final class QuoteDrafts {
	private static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_' . $suffix;
	}

	public static function for_booking( int $booking_id ) {
		global $wpdb;
		$table = self::table( 'quotes' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d LIMIT 1", $booking_id ), ARRAY_A );
	}

	public static function lines( array $quote ): array {
		$lines = json_decode( (string) ( $quote['lines_json'] ?? '' ), true );
		return is_array( $lines ) ? $lines : array();
	}

	private static function eligible( array $booking ): bool {
		return 'success' === (string) $booking['status'] && ! empty( $booking['is_enquiry'] )
			&& ! ( new BookingRepository() )->order_link( (int) $booking['id'] );
	}

	public static function start( array $booking, int $actor ) {
		global $wpdb;
		if ( ! self::eligible( $booking ) ) {
			return new \WP_Error( 'quote_not_allowed', __( 'This booking is not an open price enquiry.', 'hvacb' ) );
		}
		$prior = self::for_booking( (int) $booking['id'] );
		if ( $prior ) { return $prior;
		}
		$rows  = ( new BookingRepository() )->items( (int) $booking['id'] );
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = array(
				'variation_id' => (int) $row['variant_id'], 'product_id' => (int) $row['product_id'],
				'name' => (string) $row['product_name'], 'sku' => (string) ( $row['sku'] ?? '' ),
				'quantity' => (int) $row['quantity'], 'unit_minor' => (int) $row['unit_minor'],
				'catalogue_minor' => (int) $row['unit_minor'],
			);
		}
		if ( ! $lines ) { return new \WP_Error( 'quote_empty', __( 'This booking has no services to quote.', 'hvacb' ) );
		}
		$total = self::subtotal( $lines );
		if ( $total < 0 ) { return new \WP_Error( 'quote_overflow', __( 'Quote subtotal exceeds supported limits.', 'hvacb' ) );
		}
		// Carry the customer's original booking-time billing choice into the
		// new quote instead of requiring staff to type the same address again.
		$saved = json_decode( (string) ( $booking['billing_address'] ?? '' ), true );
		$saved = is_array( $saved ) ? $saved : array();
		if ( ! $saved && ! empty( $booking['billing_same_as_service'] ) && 'customer' === (string) $booking['service_location'] ) {
			$saved = json_decode( (string) ( $booking['service_address'] ?? '' ), true );
			$saved = is_array( $saved ) ? $saved : array();
		}
		$initial_billing = self::billing( array(
			'line1' => $saved['address_line1'] ?? '', 'line2' => $saved['address_line2'] ?? '',
			'city' => $saved['city'] ?? '', 'state' => $saved['state'] ?? '',
			'postcode' => $saved['postal_code'] ?? '', 'country' => $saved['country'] ?? '',
		) );
		$pricing = QuotePricing::preview( $booking, $lines, $initial_billing );
		if ( is_wp_error( $pricing ) ) { return $pricing;
		}
		$now   = current_time( 'mysql', true );
		$body  = wp_json_encode( $lines );
		$wpdb->query( 'START TRANSACTION' );
		$ok = $wpdb->insert( self::table( 'quotes' ), array(
			'business_id' => (int) $booking['business_id'], 'booking_id' => (int) $booking['id'],
			'status' => 'draft', 'version' => 1, 'currency' => (string) $booking['currency'],
			'lines_json' => $body, 'pricing_json' => wp_json_encode( $pricing ), 'billing_json' => wp_json_encode( $initial_billing ), 'subtotal_minor' => $total, 'notes' => '', 'public_notes' => '',
			'created_by' => $actor, 'updated_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
		) );
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			$prior = self::for_booking( (int) $booking['id'] );
			return $prior ?: new \WP_Error( 'quote_create_failed', __( 'Could not start the quotation.', 'hvacb' ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( ! self::record_revision( $id, (int) $booking['business_id'], 1, $body, $total, '', $actor, $now, $pricing, $initial_billing, '' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'quote_revision_failed', __( 'Could not save the initial quotation.', 'hvacb' ) );
		}
		$wpdb->query( 'COMMIT' );
		return self::for_booking( (int) $booking['id'] );
	}

	/** Store a new draft revision using ACTIVE native FluentCart catalogue variations. */
	public static function save( array $booking, array $posted, int $expected_version, string $notes, int $actor, int $add_variation_id = 0, array $billing = array(), string $public_notes = '', string $option_key = 'basic', string $option_title = '', int $add_quantity = 1, string $add_unit_price = '' ) {
		global $wpdb;
		if ( ! self::eligible( $booking ) ) { return new \WP_Error( 'quote_not_allowed', __( 'This enquiry can no longer be edited.', 'hvacb' ) );
		}
		$quote = self::for_booking( (int) $booking['id'] );
		if ( ! $quote || 'draft' !== (string) $quote['status'] ) { return new \WP_Error( 'quote_not_draft', __( 'Only draft quotations can be changed.', 'hvacb' ) );
		}
		if ( $expected_version !== (int) $quote['version'] ) { return new \WP_Error( 'quote_changed', __( 'Another team member changed this quote. Reload it before editing.', 'hvacb' ) );
		}
		$multi = QuoteOptions::enabled( $quote );
		if ( ! in_array( $option_key, $multi ? QuoteOptions::KEYS : array( 'basic' ), true ) ) { return new \WP_Error( 'quote_option_invalid', __( 'Selected option unavailable.', 'hvacb' ) );
		}

		$entries = array();
		foreach ( $posted as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['remove'] ) ) { continue;
			}
			$entries[] = $entry;
		}
		if ( $add_variation_id ) {
			if ( $add_quantity < 1 || $add_quantity > 99 ) {
				return new \WP_Error( 'quote_added_quantity', __( 'Enter a quantity between 1 and 99 for the new item.', 'hvacb' ) );
			}
			foreach ( $entries as $existing ) {
				if ( 'custom' !== (string) ( $existing['kind'] ?? '' ) &&
					(int) ( $existing['variation_id'] ?? 0 ) === $add_variation_id ) {
					return new \WP_Error( 'quote_duplicate_variation', __( 'This product is already in the quotation. Change its quantity in the items table instead.', 'hvacb' ) );
				}
			}
			if ( '' !== trim( $add_unit_price ) ) {
				$new_price = self::parse_money( $add_unit_price, Currency::decimals( (string) $booking['currency'] ) );
				if ( is_wp_error( $new_price ) ) { return $new_price;
				}
				if ( (int) $new_price < 1 ) {
					return new \WP_Error( 'quote_new_price_required', __( 'A custom unit price must be positive.', 'hvacb' ) );
				}
			}
			$entries[] = array(
				'variation_id' => $add_variation_id, 'quantity' => $add_quantity,
				'use_catalogue' => '' === trim( $add_unit_price ), 'unit_price' => $add_unit_price,
			);
		}
		if ( ! $entries || count( $entries ) > 75 ) { return new \WP_Error( 'quote_lines', __( 'Keep between 1 and 75 quotation lines.', 'hvacb' ) );
		}
		$decimals = Currency::decimals( (string) $booking['currency'] );
		$ids = array_values( array_unique( array_filter( array_map( static function ( $v ) {
			return 'custom' === (string) ( $v['kind'] ?? '' ) ? 0 : absint( $v['variation_id'] ?? 0 );
		}, $entries ) ) ) );
		if ( ! $ids || ! class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			return new \WP_Error( 'quote_catalogue_required', __( 'At least one one-time catalogue item is required.', 'hvacb' ) );
		}
		$variations = \FluentCart\App\Models\ProductVariation::query()->whereIn( 'id', $ids )->where( 'item_status', 'active' )->get();
		$lookup = array();
		foreach ( $variations as $v ) { $lookup[ (int) $v->id ] = $v;
		}
		$lines = array();
		foreach ( $entries as $entry ) {
			$qty = absint( $entry['quantity'] ?? 0 );
			if ( $qty < 1 || $qty > 999 ) { return new \WP_Error( 'quote_quantity', __( 'Quantity must be between 1 and 999.', 'hvacb' ) );
			}
			if ( 'custom' === (string) ( $entry['kind'] ?? '' ) ) {
				$name = mb_substr( sanitize_text_field( (string) ( $entry['name'] ?? '' ) ), 0, 191 );
				$price = self::parse_money( (string) ( $entry['unit_price'] ?? '' ), $decimals );
				if ( is_wp_error( $price ) ) { return $price;
				}
				if ( '' === $name || $price < 1 ) { return new \WP_Error( 'quote_custom_line_invalid', __( 'Custom charges require a name and positive unit price.', 'hvacb' ) );
				}
				$type = sanitize_key( (string) ( $entry['custom_type'] ?? 'part' ) );
				if ( ! in_array( $type, array( 'labour', 'part' ), true ) ) { return new \WP_Error( 'quote_custom_type', __( 'Select labour or part for this custom item.', 'hvacb' ) );
				}
				$lines[] = array( 'kind' => 'custom', 'variation_id' => 0, 'product_id' => 0, 'name' => $name, 'sku' => '',
					'quantity' => $qty, 'unit_minor' => $price, 'catalogue_minor' => 0, 'custom_type' => $type );
				continue;
			}
			$vid = absint( $entry['variation_id'] ?? 0 );
			$v = $lookup[ $vid ] ?? null;
			if ( ! $v || 'publish' !== get_post_status( (int) $v->post_id )
				|| 'subscription' === (string) $v->payment_type ) {
				return new \WP_Error( 'quote_product_unavailable', __( 'A selected catalogue item is unavailable or recurring.', 'hvacb' ) );
			}
			$price = ! empty( $entry['use_catalogue'] )
				? (int) $v->item_price
				: self::parse_money( (string) ( $entry['unit_price'] ?? '' ), $decimals );
			if ( is_wp_error( $price ) ) { return $price;
			}
			$lines[] = array(
				'kind' => 'catalogue', 'variation_id' => $vid, 'product_id' => (int) $v->post_id,
				'name' => (string) get_the_title( (int) $v->post_id ) . ( '' !== (string) $v->variation_title ? ' — ' . (string) $v->variation_title : '' ),
				'sku' => (string) ( $v->sku ?? '' ),
				'quantity' => $qty, 'unit_minor' => (int) $price, 'catalogue_minor' => (int) $v->item_price,
			);
		}
		$subtotal = self::subtotal( $lines );
		if ( $subtotal < 0 ) { return new \WP_Error( 'quote_overflow', __( 'Quotation amount is too large.', 'hvacb' ) );
		}
		$stored_billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$stored_billing = is_array( $stored_billing ) ? $stored_billing : array();
		$billing = self::billing( $billing ?: $stored_billing );
		$pricing = QuotePricing::preview( $booking, $lines, $billing );
		if ( is_wp_error( $pricing ) ) { return $pricing;
		}
		$notes = mb_substr( sanitize_textarea_field( $notes ), 0, 2000 );
		$public_notes = mb_substr( sanitize_textarea_field( $public_notes ), 0, 2000 );
		$body = wp_json_encode( $lines );
		$option_data = null;
		$stored_body = $body;
		$stored_price = $pricing;
		$stored_subtotal = $subtotal;
		$stored_public = $public_notes;
		if ( $multi ) {
			$all = QuoteOptions::all( $quote );
			$all[$option_key] = array(
				'title' => '' !== trim( $option_title ) ? $option_title : (string) $all[$option_key]['title'],
				'lines' => $lines, 'pricing' => $pricing, 'public_notes' => $public_notes,
			);
			$all = QuoteOptions::reprice_all( $booking, $all, $billing );
			if ( is_wp_error( $all ) ) { return $all;
			}
			$option_data = wp_json_encode( $all );
			$stored_body = wp_json_encode( $all['basic']['lines'] );
			$stored_price = $all['basic']['pricing'];
			$stored_subtotal = 'basic' === $option_key ? $subtotal : (int) $quote['subtotal_minor'];
			$stored_public = (string) $all['basic']['public_notes'];
		}
		$now = current_time( 'mysql', true );
		$next = $expected_version + 1;
		$wpdb->query( 'START TRANSACTION' );
		$updated = $wpdb->update( self::table( 'quotes' ), array(
			'version' => $next, 'lines_json' => $stored_body, 'options_json' => $option_data,
			'pricing_json' => wp_json_encode( $stored_price ), 'billing_json' => wp_json_encode( $billing ), 'subtotal_minor' => $stored_subtotal,
			'notes' => $notes, 'public_notes' => $stored_public, 'updated_by' => $actor, 'updated_at' => $now,
		), array( 'id' => (int) $quote['id'], 'version' => $expected_version, 'status' => 'draft' ) );
		if ( 1 !== (int) $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'quote_conflict', __( 'The quotation changed during saving. Reload and try again.', 'hvacb' ) );
		}
		if ( ! self::record_revision( (int) $quote['id'], (int) $booking['business_id'], $next, $stored_body, $stored_subtotal, $notes, $actor, $now, $stored_price, $billing, $stored_public, $option_data ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new \WP_Error( 'quote_revision_failed', __( 'Could not record the quotation revision.', 'hvacb' ) );
		}
		$wpdb->query( 'COMMIT' );
		return self::for_booking( (int) $booking['id'] );
	}

	/** Customer-approved tax address is distinct from the technician's service location. */
	public static function billing( array $posted ): array {
		$out = array();
		foreach ( array( 'line1', 'line2', 'city', 'state', 'postcode', 'country' ) as $key ) {
			$out[ $key ] = mb_substr( sanitize_text_field( (string) ( $posted[ $key ] ?? '' ) ), 0, 'country' === $key ? 2 : 190 );
		}
		$out['country'] = strtoupper( $out['country'] );
		return $out;
	}

	/** Public only after a quote has been sent; never display an incomplete tax preview as final. */
	public static function pricing( array $quote ): array {
		$stored = json_decode( (string) ( $quote['pricing_json'] ?? '' ), true );
		return is_array( $stored ) ? $stored : array();
	}

	public static function parse_money( string $input, int $decimals ) {
		$decimals = max( 0, min( 4, $decimals ) );
		$input = trim( $input );
		if ( ! preg_match( '/^\d{1,12}(?:\.\d{1,' . max( 1, $decimals ) . '})?$/D', $input ) || ( 0 === $decimals && false !== strpos( $input, '.' ) ) ) {
			return new \WP_Error( 'quote_price_invalid', __( 'Enter a valid non-negative unit price.', 'hvacb' ) );
		}
		$parts = explode( '.', $input, 2 );
		$units = (int) $parts[0];
		$scale = (int) pow( 10, $decimals );
		$minor = $units * $scale + ( $decimals ? (int) str_pad( $parts[1] ?? '', $decimals, '0' ) : 0 );
		if ( $minor < 0 || $minor > 9000000000000000 ) {
			return new \WP_Error( 'quote_price_too_large', __( 'Unit price exceeds the supported limit.', 'hvacb' ) );
		}
		return $minor;
	}

	private static function subtotal( array $lines ): int {
		$sum = 0;
		foreach ( $lines as $line ) {
			$price = (int) $line['unit_minor'];
			$qty = (int) $line['quantity'];
			if ( $price > (int) floor( ( 9000000000000000 - $sum ) / max( 1, $qty ) ) ) { return -1;
			}
			$sum += $price * $qty;
		}
		return $sum;
	}

	public static function record_revision( int $quote, int $business, int $version, string $body, int $subtotal, string $notes, int $actor, string $now, array $pricing, array $billing, string $public_notes, ?string $options_json = null ): bool {
		global $wpdb;
		return false !== $wpdb->insert( self::table( 'quote_revisions' ), array(
			'business_id' => $business, 'quote_id' => $quote, 'version' => $version,
			'lines_json' => $body, 'content_hash' => hash( 'sha256', $body . '|' . $notes . '|' . $public_notes . '|' . $subtotal . '|' . (string) $options_json ),
			'options_json' => $options_json,
			'pricing_json' => wp_json_encode( $pricing ), 'billing_json' => wp_json_encode( $billing ),
			'subtotal_minor' => $subtotal, 'notes' => $notes, 'public_notes' => $public_notes, 'created_by' => $actor, 'created_at' => $now,
		) );
	}
}
