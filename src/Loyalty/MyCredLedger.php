<?php
namespace HVACB\Loyalty;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** myCred adapter. Entries carry the booking/order reference for audit. */
final class MyCredLedger implements PointsLedger {
	public static function available() {
		return function_exists( 'mycred_add' ) && function_exists( 'mycred_subtract' ) && function_exists( 'mycred_get_users_balance' );
	}
	/** myCred 4 has has_entry() on its core object. There is no global mycred_has_entry() function. */
	public static function history_available() {
		return function_exists( 'mycred' ) && is_object( mycred() ) && method_exists( mycred(), 'has_entry' );
	}
	private function type() {
		return defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
	}
	private function blocked( $user_id ) {
		return class_exists( '\\HVACB\\Growth\\PointsExclusion' ) && \HVACB\Growth\PointsExclusion::is_excluded( $user_id );
	}
	public function balance( $user_id ) {
		return self::available() && ! $this->blocked( $user_id ) ? (int) mycred_get_users_balance( (int) $user_id, $this->type() ) : 0;
	}
	public function subtract( $user_id, $points, $reference, $ref_id, $note ) {
		return self::available() && ! $this->blocked( $user_id ) && (bool) mycred_subtract( sanitize_key( $reference ), (int) $user_id, (int) $points, sanitize_text_field( $note ), absint( $ref_id ), array(), $this->type() );
	}
	/**
	 * Authoritative cumulative points debited on this FluentCart order.
	 * Read the native myCred log (not an HVACB duplicate balance).
	 * Null means native history was unavailable: callers must fail closed.
	 */
	public function refund_total_for_order( $user_id, $order_id ) {
		if ( ! self::available() || ! self::history_available() ||
			(int) $user_id < 1 || (int) $order_id < 1 ) { return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'myCRED_log';
		$reference = sanitize_key( 'hvacb_refund_order_' . (int) $order_id );
		$sum = $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN creds < 0 THEN -creds ELSE 0 END), 0)
			 FROM {$table} WHERE user_id=%d AND ref=%s AND ctype=%s",
			(int) $user_id, $reference, $this->type()
		) );
		return null === $sum ? null : max( 0, (int) round( (float) $sum ) );
	}

	public function has_entry( $user_id, $reference, $ref_id ) {
		return self::history_available() && (bool) mycred()->has_entry( sanitize_key( $reference ), absint( $ref_id ), (int) $user_id, null, $this->type() );
	}
	public function add( $user_id, $points, $reference, $ref_id, $note ) {
		return self::available() && ! $this->blocked( $user_id ) && (bool) mycred_add( sanitize_key( $reference ), (int) $user_id, (int) $points, sanitize_text_field( $note ), absint( $ref_id ), array(), $this->type() );
	}
}
