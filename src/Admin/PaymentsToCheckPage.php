<?php
namespace HVACB\Admin;

use HVACB\Admin\Bookings\BookingActions;
use HVACB\Admin\Bookings\Scope;
use HVACB\Booking\BookingRepository;
use HVACB\Payments\PaymentReview;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Payments to check: money the team still has to confirm.
 * 1) Customers who say they paid: Money received / Not received (the same actions as on the booking).
 * 2) UPI or bank-transfer bookings still waiting for payment: Record a payment when it arrives.
 */
final class PaymentsToCheckPage {
	const PAGE  = 'hvacb-payments-to-check';
	const CAP   = 'hvacb_manage_payments';
	const HOOK  = 'hvacb_record_payment';
	const RENEWAL_HOOK = 'hvacb_record_renewal_payment';
	const LIMIT = 100;

	/** Choice shown to staff => the method name stored on the FluentCart transaction. */
	const METHODS = array( 'upi_manual' => 'UPI', 'offline_payment' => 'Cash', 'bank_transfer' => 'Bank transfer', 'other' => 'Other' );

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'record' ) );
		add_action( 'admin_post_' . self::RENEWAL_HOOK, array( __CLASS__, 'record_renewal' ) );
	}

	public static function add_menu(): void {
		$n     = self::reported_count();
		$badge = $n > 0 ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '';
		add_submenu_page( Menu::SLUG, __( 'Payments to check', 'hvacb' ), __( 'Payments to check', 'hvacb' ) . $badge, self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function reported_count(): int {
		if ( ! current_user_can( self::CAP ) ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings WHERE is_test = 0 AND status = 'success' AND (payment_evidence_status = 'reported' OR (is_enquiry = 0 AND fulfilment_status = 'completed' AND total_minor > paid_minor))" ); // phpcs:ignore WordPress.DB
	}

	/** "Record a payment": the money is in the account; put it on the order. */
	public static function record(): void {
		$id    = isset( $_POST['booking'] ) ? absint( $_POST['booking'] ) : 0;
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! $id || ! current_user_can( self::CAP ) || ! wp_verify_nonce( $nonce, self::HOOK . '_' . $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hvacb' ), 403 );
		}
		$repo = new BookingRepository();
		$b    = $repo->find( $id );
		if ( ! $b || ! Scope::can_see( $b ) ) {
			wp_die( esc_html__( 'Booking not found.', 'hvacb' ), 404 );
		}
		$back   = ! empty( $_POST['return_to_booking'] ) ? Scope::detail_url( $id ) : add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';
		$amount_text = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['amount'] ) ) : '';
		try {
			$minor = \HVACB\Commerce\Money::to_minor( $amount_text, Currency::decimals( (string) $b['currency'] ) );
		} catch ( \InvalidArgumentException $e ) {
			wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( __( 'Enter a valid payment amount for the booking currency.', 'hvacb' ) ), $back ) );
			exit;
		}
		$result = PaymentReview::record_received( $id, $minor, $method, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( $result->get_error_message() ), $back ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'hvacb_done', ! empty( $_POST['return_to_booking'] ) ? 'payment_recorded' : '1', $back ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		global $wpdb;
		$t = $wpdb->prefix . 'hvacb_bookings';
		// phpcs:disable WordPress.DB
		$reported = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE is_test = 0 AND status = 'success' AND payment_evidence_status = 'reported' ORDER BY payment_reported_at ASC LIMIT %d", self::LIMIT ), ARRAY_A ) ?: array();
		// Unified collections queue: partial advances, pay-at-visit and UPI/bank
		// balances all belong here. Reports awaiting verification remain above.
		$collection = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE is_test = 0 AND status = 'success' AND is_enquiry = 0 AND total_minor > paid_minor AND payment_evidence_status <> 'reported' ORDER BY CASE WHEN fulfilment_status = 'completed' THEN 0 ELSE 1 END, created_at DESC LIMIT %d",
			self::LIMIT
		), ARRAY_A ) ?: array();
		// phpcs:enable WordPress.DB

		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Payments to check', 'hvacb' ) . '</h1></div>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only messages
		if ( isset( $_GET['hvacb_done'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Payment recorded on the order.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['hvacb_error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( rawurldecode( wp_unslash( $_GET['hvacb_error'] ) ) ) ) . '</p></div>';
		}
		// phpcs:enable

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Customer says they paid', 'hvacb' ) . '</h2>';
		if ( ! $reported ) {
			echo '<p class="description">' . esc_html__( 'Nothing to check right now.', 'hvacb' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Check your account for the money. Press Money received when you see it, or Not received if it is not there.', 'hvacb' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Booking', 'hvacb' ) . '</th><th>' . esc_html__( 'Customer', 'hvacb' ) . '</th><th>' . esc_html__( 'Says they paid', 'hvacb' ) . '</th><th>' . esc_html__( 'Told us', 'hvacb' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $reported as $b ) {
				if ( ! Scope::can_see( $b ) ) {
					continue;
				}
				echo '<tr><td><a href="' . esc_url( Scope::detail_url( (int) $b['id'] ) ) . '">' . esc_html( $b['booking_id'] ) . '</a></td><td>' . esc_html( $b['customer_name'] ) . '<span class="hvacb-cell-sub">' . esc_html( $b['customer_phone'] ) . '</span></td>';
				echo '<td class="hvacb-money">' . esc_html( Currency::format( (int) $b['payment_reported_minor'], $b['currency'] ) ) . '</td><td>' . esc_html( $b['payment_reported_at'] ? get_date_from_gmt( $b['payment_reported_at'], 'M j, g:i a' ) : '' ) . '</td><td>';
				foreach ( array( 'payment_accept' => array( __( 'Money received', 'hvacb' ), 'button-primary' ), 'payment_decline' => array( __( 'Not received', 'hvacb' ), '' ) ) as $do => $m ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:6px"><input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
					wp_nonce_field( BookingActions::nonce( (int) $b['id'], $do ) );
					echo '<button class="button ' . esc_attr( $m[1] ) . '">' . esc_html( $m[0] ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Money to collect', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'One list for completed services, advances and pay-at-visit bookings. Record only cash, UPI or bank money actually received. Customer payment reports awaiting review are shown above.', 'hvacb' ) . '</p>';
		if ( ! $collection ) {
			echo '<p class="description">' . esc_html__( 'No outstanding bookings to collect.', 'hvacb' ) . '</p>';
		} else {
			echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Booking', 'hvacb' ) . '</th><th>' . esc_html__( 'Customer', 'hvacb' ) . '</th><th>' . esc_html__( 'Service', 'hvacb' ) . '</th><th>' . esc_html__( 'Outstanding', 'hvacb' ) . '</th><th>' . esc_html__( 'Record confirmed receipt', 'hvacb' ) . '</th></tr></thead><tbody>';
			foreach ( $collection as $b ) {
				if ( ! Scope::can_see( $b ) ) { continue;
				}
				$due = max( 0, (int) $b['total_minor'] - (int) $b['paid_minor'] );
				if ( $due < 1 ) { continue;
				}
				$dec = Currency::decimals( (string) $b['currency'] );
				$min = \HVACB\Commerce\Money::to_decimal( 1, $dec );
				$amount = \HVACB\Commerce\Money::to_decimal( $due, $dec );
				$done = 'completed' === (string) ( $b['fulfilment_status'] ?? '' );
				$expect  = \HVACB\Payments\PaymentChoice::expected( $b );
				$default = $expect['minor'] > 0 ? \HVACB\Commerce\Money::to_decimal( min( $expect['minor'], $due ), $dec ) : $amount;
				$payment_link = ( new BookingRepository() )->order_link( (int) $b['id'] );
				echo '<tr><td><a href="' . esc_url( Scope::detail_url( (int) $b['id'] ) ) . '"><strong>' . esc_html( (string) $b['booking_id'] ) . '</strong></a></td>';
				echo '<td>' . esc_html( (string) $b['customer_name'] ) . '</td>';
				echo '<td>' . esc_html( $done ? __( 'Completed', 'hvacb' ) : __( 'Not completed', 'hvacb' ) ) . '</td>';
				echo '<td class="hvacb-money">' . esc_html( Currency::format( $due, $b['currency'] ) ) . ( $expect['minor'] > 0 ? '<span class="hvacb-cell-sub">' . esc_html( sprintf( __( 'Advance expected: %s', 'hvacb' ), Currency::format( $expect['minor'], $b['currency'] ) ) ) . '</span>' : '' ) . '</td><td>';
				if ( ! $payment_link || empty( $payment_link['order_id'] ) ) {
					echo '<a class="button" href="' . esc_url( Scope::detail_url( (int) $b['id'] ) ) . '">' . esc_html__( 'Review missing order', 'hvacb' ) . '</a>';
				} elseif ( PaymentReview::authorized( get_current_user_id(), $b ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">';
					echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '">';
					wp_nonce_field( self::HOOK . '_' . (int) $b['id'] );
					echo '<input type="number" inputmode="decimal" name="amount" required min="' . esc_attr( $min ) . '" max="' . esc_attr( $amount ) . '" step="' . esc_attr( $min ) . '" value="' . esc_attr( $default ) . '" class="small-text" aria-label="' . esc_attr__( 'Amount received', 'hvacb' ) . '">';
					echo '<select name="method" required aria-label="' . esc_attr__( 'Payment method', 'hvacb' ) . '"><option value=""' . selected( $expect['method'], '', false ) . '>' . esc_html__( 'Choose', 'hvacb' ) . '</option>';
					foreach ( self::METHODS as $method => $label ) { echo '<option value="' . esc_attr( $method ) . '"' . selected( $expect['method'], $method, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select><button type="submit" class="button button-primary">' . esc_html__( 'Record', 'hvacb' ) . '</button></form>';
				} else {
					echo '<a class="button" href="' . esc_url( Scope::detail_url( (int) $b['id'] ) ) . '">' . esc_html__( 'View booking', 'hvacb' ) . '</a>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div>';
		self::render_native_renewals();
		echo '</div>';
	}

	/** Back-office receipt attestation for a native FluentCart renewal child order. */
	public static function record_renewal(): void {
		$id = isset( $_POST['invoice'] ) ? absint( $_POST['invoice'] ) : 0;
		if ( ! $id || ! \HVACB\Payments\SubscriptionCollections::permitted( get_current_user_id() ) ) {
			wp_die( esc_html__( 'Finance permission is required.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RENEWAL_HOOK . '_' . $id );
		$native = '\\FluentCart\\App\\Models\\Order';
		$order = class_exists( $native ) ? $native::query()->find( $id ) : null;
		$back = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		if ( ! $order || 'renewal' !== (string) $order->type ) {
			wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( 'Native renewal order not found.' ), $back ) ); exit;
		}
		$raw = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['amount'] ) ) : '';
		try {
			$amount = \HVACB\Commerce\Money::to_minor( $raw, Currency::decimals( (string) $order->currency ) );
		} catch ( \InvalidArgumentException $error ) {
			wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( 'Enter a valid amount in the invoice currency.' ), $back ) ); exit;
		}
		$method = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( (string) $_POST['method'] ) ) : '';
		$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reference'] ) ) : '';
		$done = \HVACB\Payments\SubscriptionCollections::record( $id, $amount, $method, $reference, get_current_user_id() );
		wp_safe_redirect( add_query_arg(
			is_wp_error( $done ) ? 'hvacb_error' : 'hvacb_done',
			is_wp_error( $done ) ? rawurlencode( $done->get_error_message() ) : 'renewal_payment_recorded',
			$back
		) );
		exit;
	}

	/** Same Payments-to-check dashboard, no second collections menu/ledger. */
	private static function render_native_renewals(): void {
		$rows = \HVACB\Payments\SubscriptionCollections::pending( self::LIMIT );
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Subscription renewals', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Outstanding native recurring invoices. Manual payment recording is permitted only after verifying money received. Gateway-scheduled invoices are read-only and must be handled by the store.', 'hvacb' ) . '</p>';
		if ( ! $rows ) { echo '<p>' . esc_html__( 'No outstanding subscription renewal invoices.', 'hvacb' ) . '</p></div>'; return; }
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Invoice / subscription', 'hvacb' ) . '</th><th>' . esc_html__( 'Customer', 'hvacb' ) . '</th><th>' . esc_html__( 'Outstanding', 'hvacb' ) . '</th><th>' . esc_html__( 'Collection', 'hvacb' ) . '</th><th>' . esc_html__( 'Confirmed receipt', 'hvacb' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$id = (int) $row['invoice_id'];
			$due = (int) $row['balance'];
			$dec = Currency::decimals( $row['currency'] );
			$amount = \HVACB\Commerce\Money::to_decimal( $due, $dec );
			$step = \HVACB\Commerce\Money::to_decimal( 1, $dec );
			echo '<tr><td><strong>#' . $id . ' / #' . (int) $row['subscription_id'] . '</strong><span class="hvacb-cell-sub">' . esc_html( $row['item_name'] ) . '</span></td>';
			echo '<td>' . esc_html( $row['customer'] ) . '</td>';
			echo '<td class="hvacb-money">' . esc_html( Currency::format( $due, $row['currency'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['collection_method'] . ( $row['method'] ? ' · ' . $row['method'] : '' ) ) . '</td><td>';
			if ( $row['collection_method'] !== 'manual' || $row['status'] === 'scheduled' ||
                in_array( (string) ( $row['subscription_status'] ?? '' ), array( 'canceled', 'paused', 'completed', 'expired' ), true ) ||
				! \HVACB\Payments\SubscriptionCollections::permitted( get_current_user_id() ) ) {
				echo esc_html__( 'Review in Orders', 'hvacb' );
			} else {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px;flex-wrap:wrap">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::RENEWAL_HOOK ) . '"><input type="hidden" name="invoice" value="' . $id . '">';
				wp_nonce_field( self::RENEWAL_HOOK . '_' . $id );
				echo '<input name="amount" type="number" required readonly min="' . esc_attr( $amount ) . '" max="' . esc_attr( $amount ) . '" step="' . esc_attr( $step ) . '" value="' . esc_attr( $amount ) . '" class="small-text" aria-label="Full subscription renewal amount">';
				echo '<select name="method" required aria-label="Received by"><option value="">Choose</option>';
				foreach ( self::METHODS as $method => $label ) { echo '<option value="' . esc_attr( $method ) . '">' . esc_html( $label ) . '</option>';
				}
				echo '</select><input type="text" name="reference" required minlength="6" maxlength="80" pattern="[A-Za-z0-9][A-Za-z0-9._-]{5,79}" placeholder="Receipt reference" aria-label="Unique verified receipt reference">';
				echo '<button type="submit" class="button button-primary">' . esc_html__( 'Record verified payment', 'hvacb' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}
}
