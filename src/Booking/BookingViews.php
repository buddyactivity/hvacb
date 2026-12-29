<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the saved filters ("views") along the top of All Bookings, and the SQL
 * condition each one means. Columns are fixed here, values go through placeholders.
 */
final class BookingViews {

	const DEFAULT = 'all';

	public static function labels(): array {
		return array(
			'all'             => 'All',
			'needs_approval'  => 'Needs approval',
			'today'           => 'Today',
			'upcoming'        => 'Upcoming',
			'payment_review'  => 'Payment to review',
			'collect_payment' => 'Collect payment',
			'completed'       => 'Completed',
			'estimates'       => 'Estimates / quotes',
			'quote_waiting'   => 'Awaiting customer quote response',
			'quote_approved'  => 'Approved quotes to order',
			'to_assign'       => 'To assign',
			'in_progress'     => 'In progress',
			'cancelled'       => 'Cancelled',
		);
	}

	/** The views shown as tabs; every other view sits in the grouped "More views" menu. */
	public static function primary(): array {
		return array( 'all', 'needs_approval', 'today', 'upcoming', 'payment_review', 'collect_payment', 'completed' );
	}

	/** The "More views" menu: group title => view keys. Together with primary() this covers labels() exactly. */
	public static function groups(): array {
		return array(
			'Quotes'   => array( 'estimates', 'quote_waiting', 'quote_approved' ),
			'Schedule' => array( 'to_assign', 'in_progress' ),
			'Closed'   => array( 'cancelled' ),
		);
	}

	public static function normalize( $view ): string {
		return isset( self::labels()[ (string) $view ] ) ? (string) $view : self::DEFAULT;
	}

	/** @return array{0:string,1:array} SQL condition (alias b) and its placeholder values */
	public static function where( string $view, string $today ): array {
		$live = "b.status = 'success'";
		switch ( $view ) {
			case 'estimates':       return array( "$live AND b.is_enquiry = 1", array() );
			case 'quote_waiting':   return array( "$live AND b.is_enquiry = 1 AND EXISTS (SELECT 1 FROM " . self::quote_table() . " q WHERE q.booking_id = b.id AND q.status = 'sent')", array() );
			case 'quote_approved':  return array( "$live AND b.is_enquiry = 1 AND EXISTS (SELECT 1 FROM " . self::quote_table() . " q WHERE q.booking_id = b.id AND q.status = 'approved')", array() );
			case 'needs_approval':  return array( "$live AND b.confirmation_status = 'requested'", array() );
			case 'to_assign':       return array( "$live AND b.fulfilment_status = 'not_started' AND b.is_enquiry = 0 AND ( b.staff_id IS NULL OR b.staff_id = 0 OR b.staff_source = 'suggested' )", array() );
			case 'today':           return array( "$live AND b.appointment_date = %s", array( $today ) );
			case 'upcoming':        return array( "$live AND b.appointment_date > %s AND b.fulfilment_status = 'not_started'", array( $today ) );
			case 'in_progress':     return array( "$live AND b.fulfilment_status = 'in_progress'", array() );
			case 'payment_review':  return array( "$live AND b.payment_evidence_status = 'reported'", array() );
			case 'collect_payment': return array( "$live AND b.is_enquiry = 0 AND b.fulfilment_status = 'completed' AND b.total_minor > b.paid_minor AND b.payment_state IN ('partial','unpaid')", array() );
			case 'completed':       return array( "$live AND b.fulfilment_status = 'completed'", array() );
			case 'cancelled':       return array( "b.status = 'cancelled'", array() );
		}
		return array( "b.status IN ('success','cancelled')", array() ); // never shows half-created or failed attempts
	}

	private static function quote_table(): string {
		global $wpdb;
		return isset( $wpdb ) ? $wpdb->prefix . 'hvacb_quotes' : 'wp_hvacb_quotes';
	}

	/** Whitelisted sort: key => SQL. Rows with no value in the sort column go last either way. */
	public static function order( string $by, string $dir ): string {
		$cols = array(
			'created'  => 'b.created_at',
			'when'     => 'b.starts_at_utc',
			'total'    => 'b.total_minor',
			'customer' => 'b.customer_name',
			'balance'  => '( b.total_minor - b.paid_minor )',
		);
		$col  = $cols[ $by ] ?? 'b.created_at';
		$dir  = 'asc' === strtolower( $dir ) ? 'ASC' : 'DESC';
		$null = 'when' === $by ? '( b.starts_at_utc IS NULL ) ASC, ' : '';
		return $null . $col . ' ' . $dir . ', b.id DESC';
	}
}
