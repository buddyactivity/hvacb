<?php
namespace HVACB\Admin\Bookings;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The booking page's History card, written for the business owner: a short list of what happened, newest first, in plain words,
 * with the name of the person who did it. Bookkeeping (customer-record sync, order plumbing, email hand-off) is not shown.
 * Display only. The card is closed until opened.
 */
final class BookingHistory {

	/** Activity types the owner needs no line for. They are system bookkeeping, not something that happened to the job. */
	private const HIDDEN = array(
		'booking_crm_pipeline_stage', 'booking_crm_sync_success', 'booking_payment_intent_selected', 'booking_order_settled',
		'booking_order_link_reconciled', 'booking_service_begin_email_queued', 'booking_service_complete_email_queued',
		'booking_service_start_confirmation_requested', 'booking_service_complete_confirmation_requested', 'booking_internal_note',
	);

	/** Customer emails, in plain words. Anything not listed is not shown. */
	private const MAILS = array(
		'request_received' => 'Booking request email sent to the customer', 'enquiry_received' => 'Enquiry email sent to the customer',
		'confirmed' => 'Confirmation email sent to the customer', 'payment_received' => 'Payment receipt sent to the customer',
		'payment_due' => 'Payment reminder sent to the customer', 'completed' => 'Completion email sent to the customer',
		'cancelled' => 'Cancellation email sent to the customer', 'refunded' => 'Refund email sent to the customer',
		'invoice' => 'Invoice emailed to the customer', 'invoice_held' => 'Invoice on hold until the customer confirms their email',
		'reminder_24h' => 'Reminder sent to the customer', 'reminder_same_day' => 'Reminder sent to the customer', 'quote_ordered' => 'Order email sent to the customer',
	);

	public static function render( array $b ): void {
		$rows = self::rows( $b );
		if ( ! $rows ) {
			return;
		}
		echo '<details class="hvacb-card hvacb-bp-hist" id="hvacb-history"><summary><h2>' . esc_html__( 'History', 'hvacb' ) . '</h2><span>' . esc_html( sprintf( /* translators: %d: number of entries */ _n( '%d entry', '%d entries', count( $rows ), 'hvacb' ), count( $rows ) ) ) . '</span></summary><ul class="hvacb-timeline">';
		foreach ( $rows as $r ) {
			echo '<li><span class="hvacb-bp-hist-text"><strong>' . esc_html( $r['label'] ) . '</strong>';
			if ( '' !== $r['note'] ) {
				echo '<em>' . esc_html( $r['note'] ) . '</em>';
			}
			echo '</span><time>' . esc_html( get_date_from_gmt( $r['when'], 'j M Y, g:i a' ) ) . '</time></li>';
		}
		echo '</ul></details>';
	}

	/** @return array<int,array{when:string,label:string,note:string}> newest first */
	private static function rows( array $b ): array {
		global $wpdb;
		$cur = (string) $b['currency'];
		$out = array();
		$has = array();
		$act = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT event_type, title, message, created_at FROM {$wpdb->prefix}hvacb_booking_activity WHERE business_id = %d AND booking_id = %d AND event_type LIKE %s ORDER BY created_at DESC, id DESC LIMIT 60",
			(int) $b['business_id'], (int) $b['id'], $wpdb->esc_like( 'booking_' ) . '%'
		), ARRAY_A );
		$staff = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT event_type, title, message, created_at FROM {$wpdb->prefix}hvacb_booking_activity WHERE business_id = %d AND booking_id = %d AND event_type LIKE %s ORDER BY created_at DESC, id DESC LIMIT 10",
			(int) $b['business_id'], (int) $b['id'], $wpdb->esc_like( 'staff_' ) . '%'
		), ARRAY_A );
		foreach ( array_merge( $act, $staff ) as $e ) {
			$type = (string) $e['event_type'];
			if ( in_array( $type, self::HIDDEN, true ) || '' === (string) $e['created_at'] ) {
				continue;
			}
			$line = self::describe( $type, (string) $e['title'], (string) ( $e['message'] ?? '' ), $cur );
			if ( null === $line ) {
				continue;
			}
			$has[ $type ] = true;
			$out[] = array( 'when' => (string) $e['created_at'], 'label' => $line[0], 'note' => $line[1] );
		}
		// What the booking row itself records, unless the activity above already says it (and who did it).
		$cols = array(
			'created_at'          => array( self::booked_label( $b ), null ),
			'confirmed_at'        => array( __( 'Confirmed', 'hvacb' ), 'booking_lifecycle_confirm' ),
			'rescheduled_at'      => array( __( 'Appointment rescheduled', 'hvacb' ), null ),
			'payment_reported_at' => array( __( 'Customer reported a payment', 'hvacb' ), 'booking_payment_reported_by_team' ),
			'completed_at'        => array( __( 'Service completed', 'hvacb' ), 'booking_service_actual_completed' ),
			'no_show_at'          => array( __( 'Marked no-show', 'hvacb' ), null ),
			'cancelled_at'        => array( __( 'Cancelled', 'hvacb' ), 'booking_lifecycle_cancel' ),
		);
		foreach ( $cols as $col => $def ) {
			if ( empty( $b[ $col ] ) || ( null !== $def[1] && isset( $has[ $def[1] ] ) ) ) {
				continue;
			}
			$out[] = array( 'when' => (string) $b[ $col ], 'label' => $def[0], 'note' => '' );
		}
		$mails = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT kind, sent_at FROM {$wpdb->prefix}hvacb_notice_log WHERE booking_id = %d ORDER BY sent_at DESC LIMIT 30",
			(int) $b['id']
		), ARRAY_A );
		foreach ( $mails as $m ) {
			$kind = explode( ':', (string) $m['kind'] )[0];
			if ( isset( self::MAILS[ $kind ] ) && '' !== (string) $m['sent_at'] ) {
				$out[] = array( 'when' => (string) $m['sent_at'], 'label' => __( self::MAILS[ $kind ], 'hvacb' ), 'note' => '' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- fixed list above
			}
		}
		usort( $out, static function ( $x, $y ) {
			return strcmp( $y['when'], $x['when'] );
		} );
		return $out;
	}

	private static function booked_label( array $b ): string {
		$by = (int) ( $b['created_by'] ?? 0 );
		$u  = $by > 0 ? get_userdata( $by ) : null;
		if ( $u ) {
			/* translators: %s: team member name */
			return sprintf( __( 'Booked by %s', 'hvacb' ), $u->display_name );
		}
		return 'online' === (string) ( $b['source'] ?? '' ) ? __( 'Booked online by the customer', 'hvacb' ) : __( 'Booked', 'hvacb' );
	}

	/** The person named in a stored message such as "Authorized user #1 changed..." or "Manager #3 attested...". */
	private static function who( string $m ): string {
		if ( preg_match( '/(?:user|manager|owner)\s+#(\d+)/i', $m, $x ) ) {
			$u = get_userdata( (int) $x[1] );
			return $u ? (string) $u->display_name : '';
		}
		return '';
	}

	private static function by( string $name ): string {
		/* translators: %s: person's name */
		return '' !== $name ? sprintf( __( 'By %s', 'hvacb' ), $name ) : '';
	}

	private static function money( int $minor, string $cur ): string {
		return Currency::format( $minor, $cur );
	}

	/** First sentence or two of a stored message, for the few entries whose own wording is already plain. */
	private static function sentences( string $m, int $n = 1 ): string {
		$parts = preg_split( '/(?<=[.!?])\s+/', trim( $m ) );
		return implode( ' ', array_slice( (array) $parts, 0, $n ) );
	}

	/** @return array{0:string,1:string}|null label and an optional second line; null = not shown */
	private static function describe( string $type, string $title, string $msg, string $cur ): ?array {
		$who = self::who( $msg );
		switch ( $type ) {
			case 'booking_lifecycle_confirm':
				return array( '' !== $who ? sprintf( /* translators: %s: name */ __( 'Confirmed by %s', 'hvacb' ), $who ) : __( 'Confirmed', 'hvacb' ), '' );
			case 'booking_lifecycle_cancel':
				return array( '' !== $who ? sprintf( /* translators: %s: name */ __( 'Cancelled by %s', 'hvacb' ), $who ) : __( 'Cancelled', 'hvacb' ), '' );
			case 'booking_staff_assigned':
				return array( $title, '' );
			case 'booking_service_actual_start':
				return array( __( 'Service started', 'hvacb' ), self::by( $who ) );
			case 'booking_service_actual_completed':
				return array( __( 'Service completed', 'hvacb' ), self::by( $who ) );
			case 'booking_payment_reported_by_team':
				return array( __( 'Customer reported a payment', 'hvacb' ), '' !== $who ? sprintf( /* translators: %s: name */ __( 'Passed on by %s', 'hvacb' ), $who ) : '' );
			case 'booking_payment_report_reviewed':
				return array( __( "Customer's payment report checked", 'hvacb' ), self::by( $who ) );
			case 'booking_payment_manual_recorded':
				if ( preg_match( '/recorded (\d+) minor units by ([a-z_]+)/i', $msg, $x ) ) {
					$method = ucfirst( trim( str_replace( array( '_manual', '_' ), array( '', ' ' ), strtolower( $x[2] ) ) ) );
					$method = 'Upi' === $method ? 'UPI' : $method;
					return array( sprintf( /* translators: 1: amount, 2: method */ __( '%1$s received (%2$s)', 'hvacb' ), self::money( (int) $x[1], $cur ), $method ), self::by( $who ) );
				}
				return array( __( 'Payment recorded', 'hvacb' ), self::by( $who ) );
			case 'booking_payment_recorded_on_completion':
				if ( preg_match( '/balance of (\d+) minor/i', $msg, $x ) ) {
					return array( sprintf( /* translators: %s: amount */ __( 'Balance of %s collected when the job was completed', 'hvacb' ), self::money( (int) $x[1], $cur ) ), self::by( $who ) );
				}
				return array( __( 'Balance collected when the job was completed', 'hvacb' ), self::by( $who ) );
			case 'booking_fluentcart_order_completed':
				return array( __( 'Order closed: service done and fully paid', 'hvacb' ), '' );
			case 'booking_installed_parts_fulfilled':
				return array( __( 'Parts installed during the service', 'hvacb' ), '' );
			case 'booking_plan_cover':
				return array( __( "Covered by the customer's plan", 'hvacb' ), self::sentences( $msg ) );
			case 'booking_reward_discount':
				return array( __( 'Discount applied', 'hvacb' ), self::sentences( $msg, 2 ) );
			case 'booking_reward_free_service':
				return array( __( 'Free first-booking service applied', 'hvacb' ), self::sentences( $msg ) );
			case 'staff_benefit_applied':
				return array( $title, '' );
			case 'booking_order_extra_consent':
			case 'booking_order_custom_consent':
			case 'booking_order_quantity_consent':
				$how  = preg_match( '/\((in_person|phone|[a-z_]+)\)/i', $msg, $x ) ? str_replace( '_', ' ', strtolower( $x[1] ) ) : '';
				$what = 'booking_order_quantity_consent' === $type ? __( 'Customer agreed to a change in quantity', 'hvacb' ) : ( 'booking_order_custom_consent' === $type ? __( 'Customer agreed to extra labour or a part', 'hvacb' ) : __( 'Customer agreed to extra work', 'hvacb' ) );
				$bits = array_filter( array( '' !== $how ? ( 'phone' === $how ? __( 'Agreed by phone', 'hvacb' ) : sprintf( /* translators: %s: how it was agreed, e.g. in person */ __( 'Agreed %s', 'hvacb' ), $how ) ) : '', self::by( $who ) ) );
				return array( $what, implode( ' · ', $bits ) );
			case 'booking_products_added_to_order':
				return array( __( 'Extra work added to the order', 'hvacb' ), self::by( $who ) );
			case 'booking_native_custom_item_added':
				if ( preg_match( '/item #\d+: (.+?), quantity (\d+), unit price (\d+) minor/i', $msg, $x ) ) {
					return array( sprintf( /* translators: 1: item, 2: quantity, 3: price */ __( 'Added: %1$s × %2$d (%3$s each)', 'hvacb' ), trim( $x[1] ), (int) $x[2], self::money( (int) $x[3], $cur ) ), '' );
				}
				return array( __( 'One-off labour or part added', 'hvacb' ), '' );
			case 'booking_order_quantity_updated':
				return array( preg_match( '/changed from (\d+) to (\d+)/i', $msg, $x ) ? sprintf( /* translators: 1: old quantity, 2: new quantity */ __( 'Service quantity changed from %1$d to %2$d', 'hvacb' ), (int) $x[1], (int) $x[2] ) : __( 'Service quantity changed', 'hvacb' ), '' );
			case 'booking_order_refunded':
				return array( preg_match( '/refunded total (\d+) minor/i', $msg, $x ) ? sprintf( /* translators: %s: amount */ __( 'Refund of %s recorded', 'hvacb' ), self::money( (int) $x[1], $cur ) ) : __( 'Refund recorded', 'hvacb' ), '' );
			case 'booking_online_hold_released':
				return array( __( 'Held time released: the customer did not pay in time', 'hvacb' ), '' );
			case 'booking_online_payment_confirmed':
				return array( __( 'Confirmed because the customer paid online', 'hvacb' ), '' );
			case 'booking_staff_send_invoice':
				return array( __( 'Invoice emailed to the customer', 'hvacb' ), self::by( $who ) );
			case 'booking_timed_attention':
			case 'booking_approval_mail_failed':
			case 'booking_approval_unrouted':
				return array( $title, self::sentences( $msg ) );
		}
		// A type nobody has described yet: show its title only if it reads like business language.
		if ( '' === trim( $title ) || preg_match( '/fluentcart|crm|pipeline|sync|connector|queued|native|developer|minor unit|#\d/i', $title . ' ' . $type ) ) {
			return null;
		}
		return array( $title, '' );
	}
}
