<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingLifecycle;
use HVACB\Booking\BookingRepository;
use HVACB\Commerce\CompletionPayment;
use HVACB\Payments\PaymentChoice;
use HVACB\Payments\PaymentReview;
use HVACB\Team\Assignment;

defined( 'ABSPATH' ) || exit;

/**
 * The one admin-post endpoint behind every button on All Bookings.
 * Each request is capability-checked, nonce-checked per booking and action,
 * scoped to what the user may see, and ends in a redirect with a notice.
 */
final class BookingActions {
	const HOOK = 'hvacb_booking_action';

	const DONE = array(
		'confirm' => 'Booking confirmed.', 'begin' => 'Service started.', 'complete' => 'Booking marked completed.',
		'no_show' => 'Marked as a no-show.', 'decline' => 'Request declined.', 'cancel' => 'Booking cancelled.',
		'reschedule' => 'Booking rescheduled.', 'payment_accept' => 'Payment accepted and recorded on the order.',
		'payment_decline' => 'Reported payment declined.', 'payment_report' => 'Reported. The owner will confirm it once the money is in the account.', 'payment_recorded' => 'Payment recorded against the original order.', 'closeout_recheck' => 'Verified completed and paid order closed in Orders.', 'send_verify' => 'Confirmation email sent.', 'send_invoice' => 'Invoice emailed to the customer.', 'create_order' => 'Order created. Payments are recorded on the order.',
		'satisfaction' => 'Answer recorded.', 'return_set' => 'Next service reminder updated.', 'photo_add' => 'Photos added.', 'photo_delete' => 'Photo removed.', 'assign' => 'Assignment saved.', 'take' => 'You took this booking.', 'extend' => 'More time requested. You will be reminded again then.',
	);

	public static function register() {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
	}

	/** A nonce-protected link for quick actions in the list. */
	public static function link( int $id, string $do ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::HOOK, 'booking' => $id, 'do' => $do ), admin_url( 'admin-post.php' ) ), self::nonce( $id, $do ) );
	}

	public static function nonce( int $id, string $do ): string {
		return 'hvacb_booking_' . $id . '_' . $do;
	}

	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- verified below with a per-action nonce
		$id = isset( $_REQUEST['booking'] ) ? absint( $_REQUEST['booking'] ) : 0;
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$ok_nonce = isset( $_REQUEST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), self::nonce( $id, $do ) );
		if ( ! $id || ! $ok_nonce || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hvacb' ), 403 );
		}
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) {
			wp_die( esc_html__( 'Booking not found.', 'hvacb' ), 404 );
		}

		switch ( $do ) {
			case 'assign':
				// Only managers and owners hand out work, never a team member's own login.
				$result = 0 !== Scope::staff_id()
					? new \WP_Error( 'not_allowed', __( 'Only a manager can assign bookings.', 'hvacb' ) )
					: Assignment::assign( $id, isset( $_POST['staff_id'] ) ? absint( $_POST['staff_id'] ) : 0, 'owner' );
				break;
			case 'take':
				// A team member takes a booking from the shared queue, for themselves only.
				$result = Scope::is_team_member()
					? Assignment::take( $id, Scope::staff_id() )
					: new \WP_Error( 'not_allowed', __( 'Only a team member can take a booking.', 'hvacb' ) );
				break;
			case 'reschedule':
				$result = BookingLifecycle::reschedule(
					$id,
					isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '',
					isset( $_POST['time'] ) ? sanitize_text_field( wp_unslash( $_POST['time'] ) ) : '',
					isset( $_POST['staff_id'] ) ? absint( $_POST['staff_id'] ) : 0
				);
				break;
			case 'complete':
				$result = BookingLifecycle::complete( $id, isset( $_POST['performed_on'] ) ? sanitize_text_field( wp_unslash( $_POST['performed_on'] ) ) : '' );
				if ( ! is_wp_error( $result ) ) {
					// Owner's choice under Booking rules > When a job is finished. Only this
					// button (a person) can record money; timed completion never does.
					$pay_mode = CompletionPayment::mode();
					$collected = isset( $_POST['payment_collected'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['payment_collected'] ) );
					if ( 'auto' === $pay_mode || ( 'ask' === $pay_mode && $collected ) ) {
						$paid = CompletionPayment::record( $id, get_current_user_id(), isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '' );
						if ( is_wp_error( $paid ) ) {
							$result = new \WP_Error( 'completed_payment_not_recorded', sprintf(
								/* translators: %s: reason */
								__( 'The job was marked completed, but the payment was not recorded: %s', 'hvacb' ),
								$paid->get_error_message()
							) );
						}
					}
				}
				break;
			case 'extend':
				// "Need more time": ask again after 15, 30 or 60 minutes. Never completes or changes the booking itself.
				$extended = \HVACB\Automation\WorkflowService::extend( (array) $booking, isset( $_POST['minutes'] ) ? absint( $_POST['minutes'] ) : 0, get_current_user_id() );
				$result   = is_wp_error( $extended ) ? $extended : true;
				break;
			case 'closeout_recheck':
				// Deliberate, nonce-scoped owner/manager action; staff cannot
				// force an order closed. The synchronizer still checks native
				// paid state, refund totals and physical fulfilment itself.
				if ( Scope::is_team_member() || ! current_user_can( 'hvacb_manage_payments' ) ) {
					$result = new \WP_Error( 'closeout_denied', __( 'Only an authorized manager can recheck native order completion.', 'hvacb' ) );
					break;
				}
				\HVACB\Commerce\BookingOrderCompletion::sync( $id );
				$link = ( new BookingRepository() )->order_link( $id );
				global $wpdb;
				$native = $link && ! empty( $link['order_id'] )
					? (string) $wpdb->get_var( $wpdb->prepare(
						"SELECT status FROM {$wpdb->prefix}fct_orders WHERE id=%d LIMIT 1", (int) $link['order_id']
					) ) : '';
				$result = 'completed' === $native ? true : new \WP_Error( 'closeout_not_ready',
					__( 'Order is still open. Verify full payment and physical fulfilment in Orders, then recheck.', 'hvacb' ) );
				break;
			case 'return_set':
				// Owner or manager only: move the due date of one service on this visit, or turn its reminder off.
				if ( Scope::is_team_member() ) {
					$result = new \WP_Error( 'not_allowed', __( 'Only a manager can change the next service reminder.', 'hvacb' ) );
					break;
				}
				$result = \HVACB\Marketing\ServiceReturn::set(
					(array) $booking,
					isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0,
					isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '',
					isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : ''
				);
				break;
			case 'photo_view':
				// Private photo, sent only after the capability, nonce and booking-scope checks above. Ends the request.
				BookingPhotos::serve( (array) $booking, isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '' );
				// serve() always ends the request (readfile + exit, or wp_die on a miss). The
				// assignment is unreachable today and exists so that $result is still defined
				// if it ever gains an early return: without it the redirect below would read
				// an undefined variable and report success.
				$result = true;
				break;
			case 'photo_add':
				$result = BookingPhotos::add(
					(array) $booking,
					isset( $_FILES['photos'] ) && is_array( $_FILES['photos'] ) ? $_FILES['photos'] : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each file is verified as an image in BookingPhotos::ingest
					isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '',
					get_current_user_id()
				);
				$result = is_wp_error( $result ) ? $result : true;
				break;
			case 'photo_delete':
				$result = BookingPhotos::remove( (array) $booking, isset( $_POST['file'] ) ? sanitize_file_name( wp_unslash( $_POST['file'] ) ) : '', get_current_user_id() );
				break;
			case 'satisfaction':
				// Optional feature (Booking rules > Other rules). The code is checked, never shown, and the answer is stored once.
				$result = \HVACB\Reputation\Satisfaction::enter(
					(array) $booking,
					isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '',
					! empty( $_POST['no_response'] ),
					get_current_user_id()
				);
				break;
			case 'send_verify':
				$result = \HVACB\Identity\EmailIdentityRules::needs_confirmation( $booking ) && \HVACB\Identity\EmailIdentity::send( $booking, true ) ? true : new \WP_Error( 'not_sent', __( 'The confirmation email could not be sent. The address may already be confirmed.', 'hvacb' ) );
				break;
			case 'send_invoice':
				$sent = \HVACB\Notifications\BookingMail::send_invoice( $booking, true );
				if ( 'held' === $sent ) {
					wp_safe_redirect( add_query_arg( 'hvacb_wait', 'invoice', Scope::detail_url( $id ) ) );
					exit;
				}
				$result = 'sent' === $sent ? true : new \WP_Error( 'invoice_not_sent', 'skipped' === $sent ? __( 'There is no invoice to send for this booking: it needs a real customer email, an order with an amount, and the invoice email switched on.', 'hvacb' ) : __( 'The invoice email could not be sent. Check Email status.', 'hvacb' ) );
				break;
			case 'payment_report':
				// A team member passes on that the customer says they paid. Same record as the customer's own "I have paid".
				$result = PaymentChoice::report_by_team( $id, get_current_user_id() );
				break;
			case 'payment_accept':
			case 'payment_decline':
				$result = PaymentReview::review_report( $id, 'payment_accept' === $do, get_current_user_id() );
				break;
			default:
				$result = in_array( $do, array( 'confirm', 'begin', 'no_show', 'decline', 'cancel' ), true ) ? BookingLifecycle::run( $id, $do ) : new \WP_Error( 'unknown_action', __( 'Unknown action.', 'hvacb' ) );
		}
		// phpcs:enable

		if ( ! is_wp_error( $result ) && in_array( $do, array( 'send_verify', 'send_invoice' ), true ) ) {
			$latest = ( new BookingRepository() )->find( $id );
			if ( $latest ) {
				\HVACB\Automation\WorkflowEvents::log( $latest, 'staff_' . $do,
				ucwords( str_replace( '_', ' ', $do ) ) . ' action',
				'Authorized user #' . get_current_user_id() . ' completed this action from the booking page.',
				(string) ( $latest['updated_at'] ?? '' ) );
			}
		}
		$notice = is_wp_error( $result )
			? array( 'hvacb_error' => rawurlencode( $result->get_error_message() ) )
			: array( 'hvacb_done' => $do );
		wp_safe_redirect( add_query_arg( $notice, Scope::detail_url( $id ) ) );
		exit;
	}

}
