<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: the plain-text lines Bit CRM shows about a customer's plans. Callers pass ready strings. */
final class PlanNotes {

	private static function h( $s ) {
		return function_exists( 'esc_html' ) ? esc_html( (string) $s ) : htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/** "Covered by plan: Annual AC Care, 1 visit (₹499)". */
	public static function booking_line( $plan_name, $units, $unit_word, $cover_text ) {
		return sprintf( 'Covered by plan: %s, %d %s (%s)', $plan_name, (int) $units, $unit_word, $cover_text );
	}

	/**
	 * The pinned note on the contact.
	 *
	 * @param array[] $rows name, left, granted, unit, ends (text or ''), status
	 */
	public static function contact_note( array $rows, $plan_word ) {
		if ( ! $rows ) {
			return '<p>' . self::h( sprintf( 'No active %s.', strtolower( $plan_word ) ) ) . '</p>';
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = '<li><strong>' . self::h( $r['name'] ) . ':</strong> ' . (int) $r['left'] . ' of ' . (int) $r['granted'] . ' ' . self::h( $r['unit'] ) . ' left'
				. ( '' !== (string) $r['ends'] ? ', valid until ' . self::h( $r['ends'] ) : '' )
				. ( ! empty( $r['next'] ) ? '; ' . self::h( ! empty( $r['next_overdue'] ) ? 'visit overdue since ' . $r['next'] : 'next visit ' . $r['next'] ) : '' )
				. ( 'active' !== $r['status'] ? ' (' . self::h( str_replace( '_', ' ', $r['status'] ) ) . ')' : '' ) . '</li>';
		}
		return '<p><strong>' . self::h( $plan_word ) . '</strong></p><ul>' . implode( '', $out ) . '</ul>';
	}
}
