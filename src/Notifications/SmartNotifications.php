<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * F1 source adapters and private in-app REST. These hooks observe existing
 * authoritative events; they never mutate FluentCart, myCred, booking state,
 * legacy email dispatch or existing WorkflowEvents audit history.
 */
final class SmartNotifications {
	public static function register(): void {
		$events = array(
			'hvacb_booking_created' => array( __CLASS__, 'created' ),
			'hvacb_booking_confirmed' => array( __CLASS__, 'confirmed' ),
			'hvacb_booking_rescheduled' => array( __CLASS__, 'rescheduled' ),
			'hvacb_booking_cancelled' => array( __CLASS__, 'cancelled' ),
			'hvacb_booking_completed' => array( __CLASS__, 'completed' ),
			'hvacb_order_settled' => array( __CLASS__, 'settled' ),
			'hvacb_order_refunded' => array( __CLASS__, 'refunded' ),
			'hvacb_payment_failed' => array( __CLASS__, 'failed' ),
		);
		foreach ( $events as $hook => $handler ) { add_action( $hook, $handler, 85, 3 );
		}
		foreach ( array( 'hvacb_quote_sent' => 'quote.sent', 'hvacb_quote_approved' => 'quote.approved', 'hvacb_quote_declined' => 'quote.declined', 'hvacb_quote_changes_requested' => 'quote.changes_requested' ) as $hook => $type ) {
			add_action( $hook, static function ( $booking_id, $quote_id, $version ) use ( $type ) {
				$booking = ( new BookingRepository() )->find( (int) $booking_id );
				self::publish( $type, $booking, (int) $quote_id . ':' . (int) $version );
			}, 85, 3 );
		}
		add_action( 'hvacb_quote_ordered', static function ( $booking, $order_id, $quote_id ) {
			self::publish( 'quote.ordered', $booking, (int) $quote_id . ':order:' . (int) $order_id );
		}, 85, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	private static function publish( string $type, $booking, string $revision, array $facts = array() ): void {
		if ( ! is_array( $booking ) || ! $booking || 'failed' === (string) ( $booking['status'] ?? '' ) ) { return;
		}
		// Notifications are a projection, never a dependency of checkout,
		// booking confirmation, payment reconciliation or service completion.
		try {
			NotificationJournal::publish_booking( $type, $booking, $revision, $facts );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'HVACB SNE journal failed: ' . $e->getMessage() );
			}
		}
	}

	public static function created( $booking ): void {
		if ( ! is_array( $booking ) || 'success' !== (string) ( $booking['status'] ?? '' ) ) { return;
		}
		// Automatic acceptance occurs *inside* BookingService: it dispatches
		// booking_created only, not booking_confirmed. Never tell a manager a
		// confirmed booking is still awaiting their approval.
		if ( 'confirmed' === (string) ( $booking['confirmation_status'] ?? '' ) ) {
			self::confirmed( $booking );
			return;
		}
		self::publish( 'booking.requested', $booking, (string) ( $booking['created_at'] ?? '' ),
			array( 'status' => (string) ( $booking['status'] ?? '' ) ) );
	}

	public static function confirmed( $booking ): void {
		if ( ! is_array( $booking ) || 'confirmed' !== (string) ( $booking['confirmation_status'] ?? '' ) ) { return;
		}
		self::publish( 'booking.confirmed', $booking, (string) ( ! empty( $booking['confirmed_at'] ) ? $booking['confirmed_at'] : ( $booking['updated_at'] ?? '' ) ),
			array( 'confirmation_status' => 'confirmed', 'starts_at_utc' => (string) ( $booking['starts_at_utc'] ?? '' ) ) );
	}

	public static function rescheduled( $booking ): void {
		if ( ! is_array( $booking ) ) { return;
		}
		$revision = (string) ( $booking['rescheduled_at'] ?? '' ) . ':' . (string) ( $booking['starts_at_utc'] ?? '' );
		self::publish( 'booking.rescheduled', $booking, $revision,
			array( 'starts_at_utc' => (string) ( $booking['starts_at_utc'] ?? '' ) ) );
	}

	public static function cancelled( $booking ): void {
		if ( ! is_array( $booking ) || 'cancelled' !== (string) ( $booking['status'] ?? '' ) ) { return;
		}
		self::publish( 'booking.cancelled', $booking, (string) ( ! empty( $booking['cancelled_at'] ) ? $booking['cancelled_at'] : ( $booking['updated_at'] ?? '' ) ),
			array( 'status' => 'cancelled' ) );
	}

	public static function completed( $booking ): void {
		if ( ! is_array( $booking ) || 'completed' !== (string) ( $booking['fulfilment_status'] ?? '' ) ) { return;
		}
		self::publish( 'service.completed', $booking, (string) ( ! empty( $booking['completed_at'] ) ? $booking['completed_at'] : ( $booking['updated_at'] ?? '' ) ),
			array( 'fulfilment_status' => 'completed' ) );
	}

	public static function settled( $summary ): void {
		if ( ! is_array( $summary ) || empty( $summary['order_id'] ) || empty( $summary['booking_id'] ) ) { return;
		}
		$booking = ( new BookingRepository() )->find( (int) $summary['booking_id'] );
		$rev = (int) $summary['order_id'] . ':' . (int) ( $summary['paid_minor'] ?? 0 );
		self::publish( 'payment.settled', $booking, $rev, array(
			'order_id' => (int) $summary['order_id'],
			'paid_minor' => (int) ( $summary['paid_minor'] ?? 0 ),
		) );
	}

	public static function refunded( $booking_id, $refunded_minor = 0 ): void {
		$booking = ( new BookingRepository() )->find( (int) $booking_id );
		self::publish( 'payment.refunded', $booking, 'refund:' . (int) $refunded_minor,
			array( 'refunded_minor' => (int) $refunded_minor ) );
	}

	public static function failed( $booking_id, $order_id = 0 ): void {
		$booking = ( new BookingRepository() )->find( (int) $booking_id );
		self::publish( 'payment.failed', $booking, 'order:' . (int) $order_id,
			array( 'order_id' => (int) $order_id ) );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/threads', array(
			'methods' => \WP_REST_Server::READABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'list_threads' ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/threads/(?P<id>[0-9]+)', array(
			'methods' => \WP_REST_Server::READABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'get_thread' ),
			'args' => array( 'id' => array( 'validate_callback' => 'is_numeric', 'sanitize_callback' => 'absint' ) ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/threads/(?P<id>[0-9]+)/read', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'read_thread' ),
			'args' => array( 'id' => array( 'validate_callback' => 'is_numeric', 'sanitize_callback' => 'absint' ) ),
		) );
	}

	/** REST cookie nonce and WordPress authentication are checked upstream. */
	public static function permitted(): bool {
		return is_user_logged_in() && (bool) RecipientAccess::principal_for( get_current_user_id() );
	}

	public static function list_threads( \WP_REST_Request $request ) {
		$resp = rest_ensure_response( array(
			'threads' => NotificationThreads::list_for( get_current_user_id() ),
			'delivery_stage' => EventRegistry::delivery_stage(),
		) );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}

	public static function get_thread( \WP_REST_Request $request ) {
		$result = NotificationThreads::detail_for( get_current_user_id(), absint( $request->get_param( 'id' ) ) );
		if ( null === $result ) {
			return new \WP_Error( 'hvacb_notification_not_found', __( 'Notification not found or no longer available.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$resp = rest_ensure_response( $result );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}

	public static function read_thread( \WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! NotificationThreads::mark_read( get_current_user_id(), $id ) ) {
			return new \WP_Error( 'hvacb_notification_not_found', __( 'Notification not found or no longer available.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$resp = rest_ensure_response( array( 'read' => true ) );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}
}
