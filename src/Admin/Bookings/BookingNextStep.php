<?php
namespace HVACB\Admin\Bookings;

use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * The two blocks under the job strip: the "Customer journey" (numbered steps) and the coloured next-step banner.
 * Display only. The banner button jumps to the part of the page where the step is done.
 */
final class BookingNextStep {

	public static function render( array $b, $quote, $link ): void {
		list( $title, $detail, $action, $target, $tone, $jtone ) = self::resolve( $b, $quote, $link );
		list( $steps, $cur ) = self::steps( $b, $quote, $link );
		$closed = in_array( (string) $b['status'], array( 'cancelled', 'failed' ), true );
		$count  = count( $steps );
		if ( $closed ) {
			$note = __( 'Booking closed', 'hvacb' );
		} elseif ( $cur >= $count ) {
			$note = __( 'All steps complete', 'hvacb' );
		} else {
			/* translators: 1: step number, 2: number of steps, 3: step name */
			$note = sprintf( __( 'Step %1$d of %2$d: %3$s', 'hvacb' ), $cur + 1, $count, $steps[ $cur ][0] );
		}
		echo '<section class="hvacb-card hvacb-bp-jcard" aria-label="' . esc_attr__( 'Customer journey', 'hvacb' ) . '"><div class="hvacb-bp-cardhead"><h2>' . esc_html__( 'Customer journey', 'hvacb' ) . '</h2><span>' . esc_html( $note ) . '</span></div>';
		echo '<ol class="hvacb-bp-journey is-t-' . esc_attr( $closed ? 'red' : $jtone ) . '" aria-label="' . esc_attr__( 'Booking progress', 'hvacb' ) . '">';
		foreach ( $steps as $i => $s ) {
			$cls = $s[1] ? 'is-done' : ( $i === $cur ? 'is-now' : '' );
			if ( $closed && $i === $count - 1 ) {
				$cls = 'is-now is-bad';
			}
			echo '<li class="' . esc_attr( $cls ) . '"><i></i><span class="t">' . esc_html( $s[0] ) . '</span><span class="s">' . esc_html( $s[2] ) . '</span></li>';
		}
		echo '</ol></section>';
		echo '<div class="hvacb-bp-banner is-' . esc_attr( $tone ) . '" role="status"><div class="hvacb-bp-banner-text"><strong>' . esc_html( $title ) . '.</strong> ' . esc_html( $detail ) . '</div>';
		echo '<a class="button" href="' . esc_attr( $target ) . '">' . esc_html( $action ) . '</a></div>';
	}

	/** @return array{0:string,1:string,2:string,3:string,4:string,5:string} title, detail, button label, anchor, banner tone, journey tone */
	private static function resolve( array $b, $quote, $link ): array {
		$target = '#hvacb-service';
		$title  = __( 'Review this booking', 'hvacb' );
		$detail = __( 'Customer, appointment and service actions are together on this page.', 'hvacb' );
		$action = __( 'Review service', 'hvacb' );
		$tone   = 'violet';
		$jtone  = 'teal';
		if ( 'needs_attention' === (string) ( $link['state'] ?? '' ) || ( $quote && 'attention' === (string) $quote['status'] ) ) {
			$target = '#hvacb-work';
			$title  = __( 'Order connection needs a recheck', 'hvacb' );
			$detail = __( 'The previous product change was not confirmed. Review the linked order without adding products or changing payments.', 'hvacb' );
			$action = __( 'Recheck existing order', 'hvacb' );
			$tone   = 'orange';
			$jtone  = 'amber';
		} elseif ( in_array( (string) $b['status'], array( 'cancelled', 'failed' ), true ) ) {
			$target = '#hvacb-records';
			$title  = __( 'Booking closed', 'hvacb' );
			$detail = __( 'Review the activity of this cancelled or failed booking. Do not add new financial changes here.', 'hvacb' );
			$action = __( 'View history', 'hvacb' );
			$tone   = 'grey';
			$jtone  = 'red';
		} elseif ( 'reported' === (string) $b['payment_evidence_status'] ) {
			$target = '#hvacb-payment-review';
			$title  = __( 'Verify the reported payment', 'hvacb' );
			$detail = __( 'The customer reported paying, but this is not a verified receipt. Review actual funds before accepting it.', 'hvacb' );
			$action = __( 'Review payment report', 'hvacb' );
			$tone   = 'pink';
		} elseif ( $quote && 'draft' === (string) $quote['status'] ) {
			$target = '#hvacb-quotation';
			$title  = __( 'Prepare the customer quotation', 'hvacb' );
			$detail = __( 'Agree the final work, price and tax before an order is created.', 'hvacb' );
			$action = __( 'Edit quotation', 'hvacb' );
			$tone   = 'fuchsia';
			$jtone  = 'fuchsia';
		} elseif ( $quote && 'approved' === (string) $quote['status'] && ! ( $link && ! empty( $link['order_id'] ) ) ) {
			$target = '#hvacb-quotation';
			$title  = __( 'Convert the approved quotation', 'hvacb' );
			$detail = __( 'The customer has approved this revision; an authorized manager can create its order.', 'hvacb' );
			$action = __( 'Open approved quotation', 'hvacb' );
			$tone   = 'fuchsia';
			$jtone  = 'fuchsia';
		} elseif ( $quote && 'sent' === (string) $quote['status'] ) {
			$target = '#hvacb-quotation';
			$title  = __( 'Awaiting quotation response', 'hvacb' );
			$detail = __( 'The customer can respond using the secure quotation link, or an authorized manager can record a real verbal agreement.', 'hvacb' );
			$action = __( 'View quotation', 'hvacb' );
			$tone   = 'fuchsia';
			$jtone  = 'fuchsia';
		} elseif ( 'requested' === (string) $b['confirmation_status'] ) {
			$title  = __( 'Review the booking request', 'hvacb' );
			$detail = __( 'Check the appointment and accept or decline the request using the buttons at the top.', 'hvacb' );
			$action = __( 'Open booking details', 'hvacb' );
			$jtone  = 'amber';
		} elseif ( 'in_progress' === (string) $b['fulfilment_status'] ) {
			$title  = __( 'Service in progress', 'hvacb' );
			$detail = __( 'Track the visit and record completion when the work is actually finished.', 'hvacb' );
			$tone   = 'yellow';
		} elseif ( 'completed' === (string) $b['fulfilment_status'] && empty( $b['is_enquiry'] ) && (int) $b['paid_minor'] < (int) $b['total_minor'] ) {
			$target = '#hvacb-payment';
			$title  = __( 'Review the remaining payment', 'hvacb' );
			$detail = __( 'The service is complete; check the balance before collection.', 'hvacb' );
			$action = __( 'Go to payment', 'hvacb' );
			$tone   = 'red';
			$jtone  = 'amber';
		} elseif ( 'completed' === (string) $b['fulfilment_status'] && (int) $b['paid_minor'] >= (int) $b['total_minor'] && ! empty( $link['order_id'] ) ) {
			global $wpdb;
			$native = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}fct_orders WHERE id=%d LIMIT 1", (int) $link['order_id'] ) );
			$done   = 'completed' === $native;
			$target = $done ? '#hvacb-records' : '#hvacb-payment';
			$title  = $done ? __( 'Work finished and payment settled', 'hvacb' ) : __( 'Finish the native order closeout', 'hvacb' );
			$detail = $done
				? __( 'The booking and order are complete. Review the record or receipt.', 'hvacb' )
				: __( 'Work and money are settled. Check whether physical items still need delivery confirmation in Orders.', 'hvacb' );
			$action = $done ? __( 'View history', 'hvacb' ) : __( 'Review order closeout', 'hvacb' );
			$tone   = 'green';
		} elseif ( empty( $b['is_enquiry'] ) && $link && ! empty( $link['order_id'] ) ) {
			$target = '#hvacb-work';
			$title  = __( 'Manage confirmed work', 'hvacb' );
			$detail = __( 'Review the order, add authorized work or check its payment status.', 'hvacb' );
			$action = __( 'View work and items', 'hvacb' );
			$tone   = (int) $b['paid_minor'] > 0 ? 'orange' : 'teal';
		}
		return array( $title, $detail, $action, $target, $tone, $jtone );
	}

	/**
	 * Booked, Confirmed, Assigned, Service, Paid in full (or the quotation path for an enquiry; Booked and Cancelled when closed).
	 *
	 * @return array{0:array<int,array{0:string,1:bool,2:string}>,1:int} the steps (label, done, small text) and the index of the current one
	 */
	private static function steps( array $b, $quote, $link ): array {
		$booked = get_date_from_gmt( (string) $b['created_at'], 'j M' );
		if ( in_array( (string) $b['status'], array( 'cancelled', 'failed' ), true ) ) {
			return array( array( array( __( 'Booked', 'hvacb' ), true, $booked ), array( 'failed' === (string) $b['status'] ? __( 'Failed', 'hvacb' ) : __( 'Cancelled', 'hvacb' ), false, '' ) ), 1 );
		}
		$confirmed = 'confirmed' === (string) $b['confirmation_status'];
		$done_work = 'completed' === (string) $b['fulfilment_status'];
		$total     = (int) $b['total_minor'];
		$paid_full = $total > 0 && (int) $b['paid_minor'] >= $total;
		$named     = (int) ( $b['staff_id'] ?? 0 ) > 0 && 'suggested' !== (string) ( $b['staff_source'] ?? '' );
		$has_order = $link && ! empty( $link['order_id'] );
		$qs        = $quote ? (string) $quote['status'] : '';
		if ( ! empty( $b['is_enquiry'] ) || $quote ) {
			$steps = array(
				array( __( 'Requested', 'hvacb' ), true, $booked ),
				array( __( 'Accepted', 'hvacb' ), $confirmed, '' ),
				array( __( 'Quotation', 'hvacb' ), in_array( $qs, array( 'sent', 'approved', 'ordered' ), true ), '' ),
				array( __( 'Customer approval', 'hvacb' ), in_array( $qs, array( 'approved', 'ordered' ), true ), '' ),
				array( __( 'Order', 'hvacb' ), 'ordered' === $qs || $has_order, '' ),
				array( __( 'Service', 'hvacb' ), $done_work, '' ),
				array( __( 'Paid in full', 'hvacb' ), $paid_full, '' ),
			);
		} else {
			$steps = array(
				array( __( 'Booked', 'hvacb' ), true, $booked ),
				array( __( 'Confirmed', 'hvacb' ), $confirmed, '' ),
			);
			// In the shared queue a booking may never be given to anyone, so "Assigned" is not a step it has to reach.
			if ( AssignmentRules::SHARED !== Assignment::mode() ) {
				$steps[] = array( __( 'Assigned', 'hvacb' ), $named, '' );
			}
			$steps[] = array( __( 'Service', 'hvacb' ), $done_work, '' );
			$steps[] = array( __( 'Paid in full', 'hvacb' ), $paid_full, '' );
		}
		$cur = count( $steps );
		foreach ( $steps as $i => $s ) {
			if ( ! $s[1] ) {
				$cur = $i;
				break;
			}
		}
		return array( $steps, $cur );
	}
}
