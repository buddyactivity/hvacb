<?php
namespace HVACB\Notifications;

use HVACB\Payments\BookingPaymentHandoff;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** Customer transaction notice after an APPROVED quotation becomes a native order. */
final class QuoteMail {
	public static function register(): void {
		add_action( 'hvacb_quote_ordered', array( __CLASS__, 'order_created' ), 40, 3 );
	}

	public static function order_created( $booking, $order_id, $quote_id ): void {
		global $wpdb;
		if ( ! is_array( $booking ) || empty( $booking['email_verified'] ) ||
			! is_email( (string) ( $booking['customer_email'] ?? '' ) ) || empty( $order_id ) || empty( $quote_id ) ) { return;
		}
		$kind = 'quote_ordered:' . (int) $quote_id;
		$log = $wpdb->prefix . 'hvacb_notice_log';
		$claimed = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$log} (booking_id,kind,sent_at) VALUES (%d,%s,%s)",
			(int) $booking['id'], $kind, current_time( 'mysql', true )
		) );
		if ( 1 !== (int) $claimed ) { return;
		}
		$title = __( 'Your approved service order is ready', 'hvacb' );
		$amount = Currency::format( (int) $booking['total_minor'], (string) $booking['currency'] );
		$body = '<h2>' . esc_html( $title ) . '</h2><p>' .
			esc_html( sprintf( __( 'Your quotation for booking %s was accepted and the order has been prepared.', 'hvacb' ), (string) $booking['booking_id'] ) ) .
			'</p><p><strong>' . esc_html( $amount ) . '</strong></p>';
		$payment = BookingPaymentHandoff::resolve( $booking );
		if ( ! is_wp_error( $payment ) && ! empty( $payment['url'] ) ) {
			$body .= '<p><a href="' . esc_url( (string) $payment['url'] ) . '">' .
				esc_html__( 'Pay securely using your selected payment provider', 'hvacb' ) . '</a></p>';
		} else {
			$body .= '<p>' . esc_html__( 'The business will confirm available payment arrangements. No online payment was collected when you approved the quotation.', 'hvacb' ) . '</p>';
		}
		$body .= '<p>' . esc_html__( 'Payments and receipts are processed through the business’s existing checkout system.', 'hvacb' ) . '</p>';
		$layout = '\HVACB\Notifications\TransactionalLayout';
		$brand = '\HVACB\Marketing\CampaignBuilder';
		if ( class_exists( $layout ) && class_exists( $brand ) ) {
			$body = $layout::wrap( $brand::brand(), $title, $body );
		}
		if ( ! wp_mail( (string) $booking['customer_email'], $title, $body, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
			$wpdb->delete( $log, array( 'booking_id' => (int) $booking['id'], 'kind' => $kind ), array( '%d', '%s' ) );
		}
	}
}
