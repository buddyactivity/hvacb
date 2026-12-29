<?php
namespace HVACB\Integrations\BitCRM;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\h' ) ) {
	function h( $s ) {
		return function_exists( 'esc_html' ) ? esc_html( (string) $s ) : htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}
}

/** Pure: builds the notes and description Bit CRM shows for a booking. Callers pass plain strings. */
final class NoteBuilder {
	/** City, state and postcode on one line. */
	public static function place( array $a ) {
		$get = static function ( $k ) use ( $a ) {
			return trim( (string) ( $a[ $k ] ?? '' ) );
		};
		return trim( implode( ', ', array_filter( array( $get( 'city' ), $get( 'state' ) ), 'strlen' ) ) . ' ' . $get( 'postcode' ) );
	}

	/** The whole address as one readable line. Empty when there is none. */
	public static function address( array $a ) {
		$get = static function ( $k ) use ( $a ) {
			return trim( (string) ( $a[ $k ] ?? '' ) );
		};
		return implode( ', ', array_filter( array( $get( 'line1' ), $get( 'line2' ), self::place( $a ), $get( 'country' ) ), 'strlen' ) );
	}

	/**
	 * @param array $v public_id, type, staff_name, when, address(array), services, total, payment, extra(string[] of ready HTML lines)
	 * @param array $l labels: booking, customer, staff, service
	 */
	public static function note( array $v, array $l, $for_deal = false ) {
		$out   = array();
		$out[] = '<p><strong>' . h( $l['booking'] ) . '</strong></p>';
		$out[] = $for_deal
			? '<p><strong>' . h( $l['customer'] ) . ':</strong> ' . h( $v['customer_name'] ?? '' ) . '</p>'
			: '<p><strong>' . h( $l['customer'] ) . ':</strong> ' . h( $v['customer_name'] ?? '' ) . '<br><strong>Email:</strong> ' . h( $v['email'] ?? '' ) . '<br><strong>Phone:</strong> ' . h( $v['phone'] ?? '' ) . '</p>';
		$out[] = '<p><strong>Booking ID:</strong> ' . h( $v['public_id'] ) . '<br><strong>Type:</strong> ' . h( $v['type'] ) . '</p>';
		$out[] = '<p><strong>Booking:</strong> ' . h( $v['booking_status'] ?? '' )
			. '<br><strong>Acceptance:</strong> ' . h( $v['confirmation'] ?? '' )
			. '<br><strong>Service:</strong> ' . h( $v['fulfilment'] ?? '' )
			. '<br><strong>Payment evidence:</strong> ' . h( $v['payment_evidence'] ?? '' ) . '</p>';
		if ( ! empty( $v['staff_name'] ) ) {
			$out[] = '<p><strong>' . h( $l['staff'] ) . ':</strong> ' . h( $v['staff_name'] ) . '</p>';
		}
		if ( ! empty( $v['when'] ) ) {
			$out[] = '<p><strong>' . h( $l['booking'] ) . ':</strong> ' . h( $v['when'] ) . '</p>';
		}
		$addr = self::address( (array) ( $v['address'] ?? array() ) );
		if ( '' !== $addr ) {
			$out[] = '<p><strong>Service address:</strong> ' . h( $addr ) . '</p>';
		}
		$out[] = '<p><strong>' . h( $l['service'] ) . 's:</strong> ' . h( '' !== (string) $v['services'] ? $v['services'] : 'None' ) . '</p>';
		$out[] = $for_deal
			? '<p><strong>Deal value:</strong> ' . h( $v['total'] ) . '</p>'
			: '<p><strong>Total:</strong> ' . h( $v['total'] ) . '<br><strong>Payment:</strong> ' . h( $v['payment'] ) . '</p>';
		foreach ( (array) ( $v['extra'] ?? array() ) as $line ) {
			$out[] = '<p>' . h( $line ) . '</p>';
		}
		return implode( '', $out );
	}

	/** Bit CRM's deal description is limited to 255 characters. */
	public static function description( array $v ) {
		$parts = array_filter( array( (string) $v['services'], ! empty( $v['staff_name'] ) ? 'With ' . $v['staff_name'] : '', (string) ( $v['when'] ?? '' ), self::place( (array) ( $v['address'] ?? array() ) ) ), 'strlen' );
		$text  = implode( ' | ', $parts );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 255 ) : substr( $text, 0, 255 );
	}
}
