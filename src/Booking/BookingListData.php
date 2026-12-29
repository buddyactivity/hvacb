<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || exit;

/** Read-only batch lookups for the All Bookings list: one query per kind for the whole page, not one per row. */
final class BookingListData {

	/** @return array<int,array> booking id => quote row (status, token_expires_at) */
	public static function quotes_for( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) { return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT booking_id, status, token_expires_at FROM {$wpdb->prefix}hvacb_quotes WHERE booking_id IN ($in)", $ids ), ARRAY_A ) ?: array();
		$out  = array();
		foreach ( $rows as $r ) { $out[ (int) $r['booking_id'] ] = $r;
		}
		return $out;
	}

	/** @return array<int,array> booking id => latest primary order link (state, order_id) */
	public static function order_links_for( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) { return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT booking_id, state, order_id FROM {$wpdb->prefix}hvacb_order_links WHERE role = 'primary' AND booking_id IN ($in) ORDER BY id DESC", $ids ), ARRAY_A ) ?: array();
		$out  = array();
		foreach ( $rows as $r ) {
			$bid = (int) $r['booking_id'];
			if ( ! isset( $out[ $bid ] ) ) { $out[ $bid ] = $r; // newest first, keep the latest
			}
		}
		return $out;
	}
}
