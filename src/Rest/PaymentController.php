<?php
namespace HVACB\Rest;

use HVACB\Booking\BookingRepository;
use HVACB\Payments\BookingPaymentHandoff;
use HVACB\Payments\PaymentChoice;
use HVACB\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * hvacb/v1/payments/report:         "I have paid", from the confirmation screen only.
 * hvacb/v1/payments/online-handoff: start an online payment for an existing booking.
 */
final class PaymentController {

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route( HVACB_REST_NAMESPACE, '/payments/report', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'report' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/payments/online-handoff', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'online_handoff' ), 'permission_callback' => '__return_true' ) );
	}

	public static function report( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'pay_report', 20, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body = (array) $req->get_json_params();
		$res  = PaymentChoice::report( sanitize_text_field( (string) ( $body['reference'] ?? '' ) ), sanitize_text_field( (string) ( $body['token'] ?? '' ) ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( array( 'reported' => true ) );
	}

	/**
	 * Hand this browser to FluentCart's checkout for the booking's own order.
	 *
	 * The request carries only a booking reference and the HMAC token that
	 * PaymentChoice issued to the browser that made the booking — the same
	 * proof the "I have paid" route accepts, rather than a second token
	 * scheme to keep in step. It deliberately accepts no order id, no amount
	 * and no gateway: BookingPaymentHandoff re-reads every one of those from
	 * the native order, so a crafted request cannot choose what it pays or
	 * how much.
	 *
	 * Nothing is created or charged here. The response is a URL; the customer
	 * has paid nothing until FluentCart's gateway webhook says so.
	 */
	public static function online_handoff( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'pay_handoff', 20, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}

		$body      = (array) $req->get_json_params();
		$reference = sanitize_text_field( (string) ( $body['reference'] ?? '' ) );
		$token     = sanitize_text_field( (string) ( $body['token'] ?? '' ) );

		$booking = ( new BookingRepository() )->find_by_public_id( $reference );
		// One message for "no such booking" and "wrong token", so this cannot
		// be used to discover which references exist.
		if ( ! $booking || '' === $token || ! hash_equals( PaymentChoice::token( $booking ), $token ) ) {
			return new \WP_Error( 'not_found', __( 'We could not find that booking.', 'hvacb' ), array( 'status' => 404 ) );
		}

		$handoff = BookingPaymentHandoff::resolve( $booking );
		if ( is_wp_error( $handoff ) ) {
			// The handoff's own reason codes and sentences, passed through with
			// a 409: the request was well formed, the order's state refuses it.
			return new \WP_Error(
				$handoff->get_error_code(),
				$handoff->get_error_message(),
				array( 'status' => 409 )
			);
		}

		// order_id is internal; the native link already carries the order hash
		// the customer needs, so nothing else about the order is exposed.
		return rest_ensure_response( array(
			'url'          => $handoff['url'],
			'amount_minor' => $handoff['amount_minor'],
			'currency'     => $handoff['currency'],
			'gateways'     => $handoff['gateways'],
		) );
	}
}
