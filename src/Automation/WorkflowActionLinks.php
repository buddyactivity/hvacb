<?php
namespace HVACB\Automation;

use HVACB\Booking\BookingLifecycle;
use HVACB\Booking\BookingRepository;
use HVACB\Core\AccessControl;
use HVACB\Payments\PaymentReview;

defined( 'ABSPATH' ) || exit;

/**
 * Shared one-use, expiring approval links for human payment receipt and actual
 * service milestones. GET is read-only; POST is the explicit attestation.
 * These links never perform an unattended financial or service transition.
 */
final class WorkflowActionLinks {
	const POST = 'hvacb_workflow_attest';
	const KINDS = array( 'booking_decision', 'payment_report', 'cash_received', 'service_begin', 'service_complete' );

	public static function register(): void {
		add_action( 'admin_post_' . self::POST, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::POST, array( __CLASS__, 'handle' ) );
	}

	private static function token_key( int $id, int $uid, string $kind ): string {
		return 'hvacb_action_' . $kind . '_' . $id . '_' . $uid;
	}

	private static function eligible_user( $user, array $booking, string $kind ): bool {
		if ( ! $user instanceof \WP_User || ! user_can( $user, 'hvacb_manage_bookings' ) ) { return false;
		}
		$roles = (array) $user->roles;
		// The optional assigned-staff cash action is the sole exception to general
		// payment-management permission. It is independently checked by PaymentReview.
		if ( 'cash_received' === $kind && in_array( AccessControl::STAFF_ROLE, $roles, true ) ) {
			return PaymentReview::authorized_assigned_cash( (int) $user->ID, $booking );
		}
		if ( in_array( $kind, array( 'payment_report', 'cash_received' ), true ) && ! user_can( $user, 'hvacb_manage_payments' ) ) { return false;
		}
		if ( in_array( AccessControl::STAFF_ROLE, $roles, true ) ) {
			if ( in_array( $kind, array( 'payment_report', 'booking_decision' ), true ) ) { return false; // no-login financial or booking approvals only to Owner/Manager
			}
			global $wpdb;
			$staff = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", (int) $user->ID
			) );
			return $staff > 0 && $staff === (int) ( $booking['staff_id'] ?? 0 );
		}
		return (bool) array_intersect( $roles, array( AccessControl::OWNER_ROLE, AccessControl::MANAGER_ROLE, 'administrator' ) );
	}

	private static function recipients( array $booking, string $kind ): array {
		$users = get_users( array( 'role__in' => array( AccessControl::OWNER_ROLE, AccessControl::MANAGER_ROLE, 'administrator' ), 'number' => 100 ) );
		if ( ! in_array( $kind, array( 'payment_report', 'booking_decision' ), true ) && ! empty( $booking['staff_id'] ) ) {
			global $wpdb;
			$uid = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT wordpress_user_id FROM {$wpdb->prefix}hvacb_staff WHERE id = %d AND status = 'active' LIMIT 1", (int) $booking['staff_id']
			) );
			if ( $uid ) { $users[] = get_userdata( $uid );
			}
		}
		$out = array();
		foreach ( $users as $u ) {
			if ( self::eligible_user( $u, $booking, $kind ) && is_email( $u->user_email ) ) { $out[ (int) $u->ID ] = $u;
			}
		}
		// If the business enables technician collection, route the cash action
		// to the actual assigned technician first. Otherwise owner/manager handles it.
		if ( 'cash_received' === $kind && ! empty( \HVACB\Payments\PaymentSettings::get()['assigned_staff_cash_links'] ) ) {
			foreach ( $out as $uid => $u ) {
				if ( in_array( AccessControl::STAFF_ROLE, (array) $u->roles, true ) ) {
					return array( $uid => $u );
				}
			}
		}
		return $out;
	}

	public static function revoke( array $b, string $kind ): void {
		foreach ( self::recipients( $b, $kind ) as $u ) { delete_transient( self::token_key( (int) $b['id'], (int) $u->ID, $kind ) );
		}
	}

	public static function send( array $b, string $kind ): void {
		if ( ! in_array( $kind, self::KINDS, true ) || ! empty( $b['is_test'] ) || ( 'cash_received' === $kind && self::cash_due( $b ) < 1 ) ) { return;
		}
		$users = self::recipients( $b, $kind );
		if ( ! $users ) {
			WorkflowEvents::log( $b, $kind . '_unrouted', 'Action needs attention',
				'No authorized team email recipient is configured. Open this booking to complete the action.',
				(string) ( $b['starts_at_utc'] ?? '' ) );
			return;
		}
		self::push_alert( $b, $kind );
		$queued = false;
		foreach ( $users as $u ) {
			$secret = bin2hex( random_bytes( 32 ) );
			$uid = (int) $u->ID;
			set_transient( self::token_key( (int) $b['id'], $uid, $kind ), hash( 'sha256', $secret ) . ( 'cash_received' === $kind ? ':' . self::cash_due( $b ) : '' ), DAY_IN_SECONDS );
			$url = add_query_arg( array( 'action' => self::POST, 'booking' => (int) $b['id'],
				'user' => $uid, 'kind' => $kind, 'token' => $secret ), admin_url( 'admin-post.php' ) );
			$description = 'booking_decision' === $kind ? 'Accept or decline the requested booking.'
				: ( 'payment_report' === $kind ? 'Please verify the bank/cash receipt before choosing Money received or Not received.'
				: ( 'cash_received' === $kind ? 'Has the customer handed you the cash balance? Only confirm after you physically receive the money.'
				: ( 'service_begin' === $kind ? 'Confirm only if the service actually started.' : 'Confirm only if the service was actually completed.' ) ) );
			$msg = "Booking: " . (string) $b['booking_id'] . "\n" . ( 'cash_received' === $kind ? 'Balance to confirm: ' . \HVACB\Support\Currency::format( self::cash_due( $b ), (string) $b['currency'] ) . "\n" : '' ) . $description
				. ( 'service_complete' === $kind && '' !== self::payment_note( $b ) ? "\n" . self::payment_note( $b ) : '' )
				. "\nOpen confirmation page:\n" . $url
				. "\n\nThis link expires in 24 hours. Opening it alone takes no action.";
			$subject = 'cash_received' === $kind
				? sprintf( __( 'Confirm cash received — %s', 'hvacb' ), (string) $b['booking_id'] )
				: sprintf( __( 'Booking action — %s', 'hvacb' ), (string) $b['booking_id'] );
			if ( ! wp_mail( $u->user_email, $subject, $msg ) ) {
				WorkflowEvents::log( $b, $kind . '_email_failed', 'Action email handoff failed',
					'WordPress could not hand the action email to its mail transport. Review this booking.',
					$kind . ':' . $uid . ':' . (string) ( $b['starts_at_utc'] ?? '' ) );
			} else { $queued = true;
			}
		}
		if ( $queued ) { WorkflowEvents::log( $b, $kind . '_email_queued', 'One-tap action email submitted',
			'WordPress handed the secure action email to the mail transport. Delivery is not yet confirmed.',
			$kind . ':' . (string) ( $b['starts_at_utc'] ?? '' ) );
		}
	}

	public static function handle(): void {
		$id = absint( $_REQUEST['booking'] ?? 0 );
		$uid = absint( $_REQUEST['user'] ?? 0 );
		$kind = sanitize_key( (string) ( $_REQUEST['kind'] ?? '' ) );
		$secret = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['token'] ?? '' ) ) );
		$user = $uid ? get_userdata( $uid ) : null;
		$b = $id ? ( new BookingRepository() )->find( $id ) : false;
		$saved = $b && $uid ? get_transient( self::token_key( $id, $uid, $kind ) ) : false;
		$token_parts = is_string( $saved ) ? explode( ':', $saved, 2 ) : array();
		if ( ! in_array( $kind, self::KINDS, true ) || ! preg_match( '/^[a-f0-9]{64}$/D', $secret ) ||
			! is_string( $saved ) || ! hash_equals( (string) ( $token_parts[0] ?? '' ), hash( 'sha256', $secret ) ) ||
			( 'cash_received' === $kind && ( ! isset( $token_parts[1] ) || ! ctype_digit( $token_parts[1] ) || (int) $token_parts[1] !== self::cash_due( (array) $b ) ) ) ||
			! is_array( $b ) || ! self::eligible_user( $user, $b, $kind ) || ! self::eligible_booking( $b, $kind ) ) {
			wp_die( esc_html__( 'This link is invalid, expired or no longer applicable. Open the booking in HVACB.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		if ( 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
			$decision = sanitize_key( (string) ( $_POST['decision'] ?? '' ) );
			// "Need more time" on the completion prompt: reschedule the prompt, do not complete anything, and use up this one-use link.
			if ( 'service_complete' === $kind && 0 === strpos( $decision, 'extend_' ) ) {
				$extended = WorkflowService::extend( (array) $b, (int) substr( $decision, 7 ), $uid );
				if ( is_wp_error( $extended ) ) { wp_die( esc_html( $extended->get_error_message() ), '', array( 'response' => 409 ) );
				}
				self::revoke( $b, $kind );
				nocache_headers();
				wp_die( esc_html( $extended ), __( 'Booking updated', 'hvacb' ), array( 'response' => 200 ) );
			}
			if ( 'booking_decision' === $kind ) {
				if ( ! in_array( $decision, array( 'confirm', 'decline' ), true ) ) { wp_die( 'Invalid decision.', '', array( 'response' => 400 ) );
				}
				$result = BookingLifecycle::decision_for_policy( $id, $decision, $uid );
			} elseif ( 'payment_report' === $kind ) {
				if ( ! in_array( $decision, array( 'received', 'not_received' ), true ) ) { wp_die( 'Invalid decision.', '', array( 'response' => 400 ) );
				}
				$result = PaymentReview::review_report( $id, 'received' === $decision, $uid );
			} elseif ( 'cash_received' === $kind ) {
				if ( ! in_array( $decision, array( 'received', 'not_received' ), true ) ) { wp_die( 'Invalid decision.', '', array( 'response' => 400 ) );
				}
				// Declared before the branch because the success message below reads it. The
				// message is only built when this same branch ran, so 0 is never shown; stating
				// it here keeps that invariant from depending on two separate conditionals
				// agreeing, which is what a later edit would quietly break.
				$amount_minor = 0;
				if ( 'received' === $decision ) {
					// The pre-authorized URL captures the maximum CURRENT balance.
					// A technician may report less cash without being able to raise
					// the amount or credit UPI/bank transactions.
					$raw_amount = isset( $_POST['amount_received'] )
						? sanitize_text_field( wp_unslash( (string) $_POST['amount_received'] ) ) : '';
					try {
						$amount_minor = \HVACB\Commerce\Money::to_minor( $raw_amount, \HVACB\Support\Currency::decimals( (string) $b['currency'] ) );
					} catch ( \InvalidArgumentException $e ) {
						wp_die( esc_html__( 'Enter a valid cash amount.', 'hvacb' ), '', array( 'response' => 400 ) );
					}
					if ( $amount_minor < 1 || $amount_minor > self::cash_due( $b ) ) {
						wp_die( esc_html__( 'The cash amount must be positive and cannot exceed the current balance.', 'hvacb' ), '', array( 'response' => 400 ) );
					}
					$result = PaymentReview::record_cash_from_link( $id, $amount_minor, $uid );
				} else {
					WorkflowEvents::log( $b, 'cash_not_received', 'Cash receipt not confirmed', 'Authorized user #' . $uid . ' reported that cash was not received.', (string) ( $b['completed_at'] ?? '' ) );
					$result = true;
				}
			} else {
				if ( 'confirm' !== $decision ) { wp_die( 'Invalid decision.', '', array( 'response' => 400 ) );
				}
				$result = BookingLifecycle::decision_for_workflow( $id, 'service_begin' === $kind ? 'begin' : 'complete', $uid );
			}
			if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409 ) );
			}
			self::revoke( $b, $kind );
			WorkflowEvents::log( $b, $kind . '_attested', 'Authorized action recorded',
				$kind . ' attested by authorized WordPress user #' . $uid . '.',
				$kind . ':' . (string) ( $b['starts_at_utc'] ?? '' ) );
			nocache_headers();
			$success_message = 'cash_received' === $kind
				? ( 'received' === $decision
					? sprintf( __( 'Cash receipt of %s recorded on the existing order. Thank you.', 'hvacb' ), \HVACB\Support\Currency::format( $amount_minor, (string) $b['currency'] ) )
					: __( 'No cash receipt was recorded. The balance remains due.', 'hvacb' ) )
				: __( 'The booking action was recorded successfully.', 'hvacb' );
			wp_die( esc_html( $success_message ),
				__( 'Booking updated', 'hvacb' ), array( 'response' => 200 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer">';
		echo '<title>' . esc_html__( 'Secure booking action', 'hvacb' ) . '</title><style>';
		echo 'body{margin:0;background:#f7f8fa;color:#18222d;font:16px/1.55 system-ui,sans-serif;padding:28px 14px}main{box-sizing:border-box;max-width:480px;margin:24px auto;background:#fff;border:1px solid #e2e6e9;border-radius:16px;padding:28px;box-shadow:0 10px 36px #1118270a}h1{font-size:24px;line-height:1.2;margin:6px 0 14px}label{display:block;margin:18px 0 6px;font-weight:650}.money{font-size:30px;font-weight:750;margin:12px 0 8px}.hint{font-size:14px;color:#52616e}.cash-input{display:block;box-sizing:border-box;width:100%;font:inherit;padding:14px;border:1px solid #94a3b8;border-radius:9px;min-height:48px}.actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:20px}.actions button{min-height:48px;flex:1 1 180px;font:inherit;font-weight:650;padding:12px;border-radius:9px;cursor:pointer}.primary{background:#16513c;color:white;border:1px solid #16513c}.secondary{background:white;color:#18222d;border:1px solid #c8d0d8}.cash-input:focus-visible,.actions button:focus-visible{outline:3px solid #2774d8;outline-offset:2px}@media(max-width:440px){main{margin:0;padding:22px;border-radius:12px}.actions button{flex-basis:100%}}';
		echo '</style></head><body><main>';
		echo '<h1>' . esc_html__( 'Confirm booking action', 'hvacb' ) . '</h1><p class="hint"><strong>' . esc_html( (string) $b['booking_id'] ) . '</strong></p>';
		if ( 'booking_decision' === $kind ) { echo '<p>' . esc_html__( 'Accept or decline this booking request. This will not record payment or service completion.', 'hvacb' ) . '</p>';
		} elseif ( 'payment_report' === $kind ) { echo '<p>' . esc_html__( 'Check your actual account or cash records before attesting that money has been received.', 'hvacb' ) . '</p>';
		} elseif ( 'cash_received' === $kind ) {
			echo '<p class="hint">' . esc_html__( 'Remaining balance', 'hvacb' ) . '</p>';
			echo '<p class="money">' . esc_html( \HVACB\Support\Currency::format( self::cash_due( $b ), (string) $b['currency'] ) ) . '</p>';
			echo '<p class="hint">' . esc_html__( 'Only confirm an amount you have physically received as cash. If the customer paid less, enter the amount received below.', 'hvacb' ) . '</p>';
		}
		else { echo '<p>' . esc_html__( 'Confirm only if the service was actually performed as stated.', 'hvacb' ) . '</p>';
			if ( 'service_complete' === $kind ) {
				$note = self::payment_note( $b );
				if ( '' !== $note ) {
					echo '<p><strong>' . esc_html( $note ) . '</strong></p><p class="hint">' . esc_html__( 'Confirming completion does not record any payment. Payment is confirmed separately.', 'hvacb' ) . '</p>';
				}
			}
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		foreach ( array( 'action' => self::POST, 'booking' => $id, 'user' => $uid, 'kind' => $kind, 'token' => $secret ) as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		if ( 'booking_decision' === $kind ) {
			echo '<button type="submit" name="decision" value="confirm">' . esc_html__( 'Accept booking', 'hvacb' ) . '</button> &nbsp; ';
			echo '<button type="submit" name="decision" value="decline">' . esc_html__( 'Decline request', 'hvacb' ) . '</button>';
		} elseif ( 'payment_report' === $kind ) {
			echo '<button type="submit" name="decision" value="received">' . esc_html__( 'Money received', 'hvacb' ) . '</button> &nbsp; ';
			echo '<button type="submit" name="decision" value="not_received">' . esc_html__( 'Not received', 'hvacb' ) . '</button>';
		} elseif ( 'cash_received' === $kind ) {
			$decimals = \HVACB\Support\Currency::decimals( (string) $b['currency'] );
			$unit = \HVACB\Commerce\Money::to_decimal( 1, $decimals );
			$due_decimal = \HVACB\Commerce\Money::to_decimal( self::cash_due( $b ), $decimals );
			echo '<label for="hvacb-cash-amount">' . esc_html__( 'Cash actually received', 'hvacb' ) . '</label>';
			echo '<input class="cash-input" type="number" id="hvacb-cash-amount" name="amount_received" inputmode="decimal" required min="' . esc_attr( $unit ) . '" max="' . esc_attr( $due_decimal ) . '" step="' . esc_attr( $unit ) . '" value="' . esc_attr( $due_decimal ) . '">';
			echo '<div class="actions"><button type="submit" class="primary" name="decision" value="received">' . esc_html__( 'Confirm cash received', 'hvacb' ) . '</button>';
			echo '<button type="submit" class="secondary" name="decision" value="not_received">' . esc_html__( 'Not received', 'hvacb' ) . '</button></div>';
		} else { echo '<button type="submit" name="decision" value="confirm">' . esc_html__( 'Confirm actual service', 'hvacb' ) . '</button>';
			if ( 'service_complete' === $kind && WorkflowService::extensions( $id ) < WorkflowService::MAX_EXTENSIONS ) {
				echo '<p class="hint" style="margin-top:24px">' . esc_html__( 'Not finished yet? Choose when to be asked again:', 'hvacb' ) . '</p><div class="actions">';
				foreach ( array( 15, 30, 60 ) as $minutes ) {
					echo '<button type="submit" class="secondary" name="decision" value="extend_' . (int) $minutes . '">' . esc_html( sprintf( /* translators: %d: minutes */ __( 'Need %d more minutes', 'hvacb' ), $minutes ) ) . '</button>';
				}
				echo '</div>';
			}
		}
		echo '</form></main></body></html>';
		exit;
	}


	/**
	 * Financial authority is the existing FluentCart order. Never offer a quick cash
	 * attestation if refunds, cancellation, or an out-of-sync booking need review.
	 */
	private static function cash_due( array $b ): int {
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_test'] ) ||
			! empty( $b['is_enquiry'] ) || 'completed' !== (string) ( $b['fulfilment_status'] ?? '' ) ||
			'reported' === (string) ( $b['payment_evidence_status'] ?? '' ) ) { return 0;
		}
		$link = ( new BookingRepository() )->order_link( (int) ( $b['id'] ?? 0 ) );
		if ( empty( $link['order_id'] ) ) { return 0;
		}
		global $wpdb;
		$order = $wpdb->get_row( $wpdb->prepare(
			"SELECT status, payment_status, total_amount, total_paid, total_refund FROM {$wpdb->prefix}fct_orders WHERE id = %d LIMIT 1",
			(int) $link['order_id']
		), ARRAY_A );
		if ( ! $order || in_array( (string) $order['status'], array( 'canceled', 'cancelled', 'failed' ), true ) ||
			(int) $order['total_refund'] > 0 || in_array( (string) $order['payment_status'], array( 'refunded', 'partially_refunded' ), true ) ) { return 0;
		}
		$native_due = max( 0, (int) $order['total_amount'] - (int) $order['total_paid'] );
		$booking_due = max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
		return $native_due > 0 && $native_due === $booking_due ? $native_due : 0;
	}

	/** One line about the money for the completion prompt. Information only: showing it records nothing. */
	private static function payment_note( array $b ): string {
		if ( ! class_exists( '\HVACB\Commerce\CompletionPayment' ) ) { return '';
		}
		$reason = \HVACB\Commerce\CompletionPayment::skip_reason( $b );
		if ( '' === $reason ) {
			/* translators: %s: amount such as INR 1,500.00 */
			return sprintf( __( 'Payment: %s is still due. Please collect it from the customer before you leave.', 'hvacb' ), \HVACB\Commerce\CompletionPayment::label( $b ) );
		}
		if ( 'nothing_due' === $reason ) { return __( 'Payment: paid in full.', 'hvacb' );
		}
		if ( 'report_pending' === $reason ) { return __( 'Payment: the customer reported a payment that still needs checking.', 'hvacb' );
		}
		return '';
	}

	/** Also alert the team's phones through the existing alert system. Never blocks or changes the email. */
	private static function push_alert( array $b, string $kind ): void {
		$map = array( 'service_begin' => 'service.start_due', 'service_complete' => 'service.complete_due', 'cash_received' => 'cash.confirm_due', 'payment_report' => 'payment.review_due' );
		if ( ! isset( $map[ $kind ] ) || ! class_exists( '\HVACB\Notifications\NotificationJournal' ) ) { return;
		}
		$starts = (string) ( $b['starts_at_utc'] ?? '' );
		$ends   = (string) ( $b['ends_at_utc'] ?? '' );
		// Start / finish prompts are only phone alerts when they are triggered by a booked window, not at the moment work begins.
		if ( in_array( $kind, array( 'service_begin', 'service_complete' ), true ) && ( '' === $starts || '' === $ends ) ) { return;
		}
		if ( 'service_begin' === $kind ) { $rev = 'begin:' . $starts;
		} elseif ( 'service_complete' === $kind ) { $rev = 'complete:' . WorkflowService::extensions( (int) $b['id'] ) . ':' . $ends;
		} elseif ( 'cash_received' === $kind ) { $rev = 'cash:' . self::cash_due( $b ) . ':' . (string) ( $b['completed_at'] ?? '' );
		} else { $rev = 'report:' . (string) ( $b['payment_reported_at'] ?? '' );
		}
		try {
			\HVACB\Notifications\NotificationJournal::publish_booking( $map[ $kind ], $b, $rev, array( 'starts_at_utc' => $starts, 'fulfilment_status' => (string) ( $b['fulfilment_status'] ?? '' ) ) );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'HVACB phone alert failed: ' . $e->getMessage() );
			}
		}
	}
	private static function eligible_booking( array $b, string $kind ): bool {
		if ( 'success' !== (string) ( $b['status'] ?? '' ) || ! empty( $b['is_test'] ) ) { return false;
		}
		if ( 'booking_decision' === $kind ) { return WorkflowBooking::can_decide( $b );
		}
		if ( 'payment_report' === $kind ) { return 'reported' === (string) ( $b['payment_evidence_status'] ?? '' );
		}
		if ( 'cash_received' === $kind ) { return 'completed' === (string) ( $b['fulfilment_status'] ?? '' )
			&& 'reported' !== (string) ( $b['payment_evidence_status'] ?? '' ) && self::cash_due( $b ) > 0;
		}
		if ( 'confirmed' !== (string) ( $b['confirmation_status'] ?? '' ) || ! empty( $b['is_enquiry'] ) ) { return false;
		}
		if ( 'service_begin' === $kind ) { return 'not_started' === (string) $b['fulfilment_status'];
		}
		return in_array( (string) $b['fulfilment_status'], array( 'not_started', 'in_progress' ), true );
	}
}
