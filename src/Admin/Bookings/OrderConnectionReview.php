<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderLineSync;
use HVACB\Commerce\OrderLinkStore;

defined( 'ABSPATH' ) || exit;

/**
 * A scoped, manager-only recovery for order edits that returned an ambiguous result.
 * Never creates order items, never touches a FluentCart payment, and never blindly
 * changes the link state. Recheck the native data before allowing another amendment.
 */
final class OrderConnectionReview {
	const HOOK = 'hvacb_recheck_order_connection';

	public static function register(): void {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
	}

	public static function render( array $booking, array $link ): void {
		if ( 'needs_attention' !== (string) $link['state'] ) { return;
		}
		$id = (int) ( $link['order_id'] ?? 0 );
		echo '<section class="hvacb-order-review" aria-label="' . esc_attr__( 'Order connection requires review', 'hvacb' ) . '">';
		echo '<h3>' . esc_html__( 'Order change needs a recheck', 'hvacb' ) . '</h3>';
		echo '<p>' . esc_html( sprintf( __( 'Order #%d is linked to this booking, but a previous edit was not fully confirmed.', 'hvacb' ), $id ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'No product will be added by rechecking. HVACB will compare the original order, item totals and recorded payments before allowing changes again.', 'hvacb' ) . '</p>';
		if ( ! current_user_can( 'hvacb_manage_bookings' ) || ! current_user_can( 'hvacb_manage_settings' ) || ! Scope::can_see( $booking ) ) {
			echo '<p>' . esc_html__( 'An owner or manager must review this order.', 'hvacb' ) . '</p></section>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '">';
		echo '<input type="hidden" name="booking" value="' . (int) $booking['id'] . '">';
		echo '<input type="hidden" name="order" value="' . $id . '">';
		wp_nonce_field( 'hvacb_recheck_order_' . (int) $booking['id'] . '_' . $id );
		echo '<button class="button button-primary" type="submit">' . esc_html__( 'Recheck order connection', 'hvacb' ) . '</button></form></section>';
	}

	public static function handle(): void {
		$id = absint( $_POST['booking'] ?? 0 );
		$order_id = absint( $_POST['order'] ?? 0 );
		if ( ! $id || ! $order_id || ! current_user_can( 'hvacb_manage_bookings' )
			|| ! current_user_can( 'hvacb_manage_settings' ) ||
			! check_admin_referer( 'hvacb_recheck_order_' . $id . '_' . $order_id ) ) {
			wp_die( esc_html__( 'You cannot review this order connection.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) {
			wp_die( esc_html__( 'Booking not found.', 'hvacb' ), '', array( 'response' => 404 ) );
		}
		$result = self::recheck( $booking, $order_id );
		$args = is_wp_error( $result )
			? array( 'hvacb_error' => rawurlencode( $result->get_error_message() ) )
			: array( 'hvacb_recheck_done' => 1 );
		wp_safe_redirect( add_query_arg( $args, Scope::detail_url( $id ) ) . '#hvacb-work' );
		exit;
	}

	private static function recheck( array $booking, int $order_id ) {
		global $wpdb;
		$id = (int) $booking['id'];
		$lock = 'hvacb_order_add_' . $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'order_busy', __( 'Another order update is running. Try again after it finishes.', 'hvacb' ) );
		}
		try {
			$repo = new BookingRepository();
			$fresh = $repo->find( $id );
			$link = $repo->order_link( $id );
			if ( ! $fresh || ! $link || (int) $link['order_id'] !== $order_id
				|| 'needs_attention' !== (string) $link['state']
				|| 'primary' !== (string) $link['role'] || ! Scope::can_see( $fresh ) ) {
				return new \WP_Error( 'order_link_changed', __( 'The booking connection changed. Reload before reviewing it.', 'hvacb' ) );
			}
			if ( ! class_exists( '\FluentCart\App\Models\Order' ) ) {
				return new \WP_Error( 'native_order_unavailable', __( 'Order management is unavailable.', 'hvacb' ) );
			}
			$order = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( $order_id );
			if ( ! $order || (string) $order->currency !== (string) $fresh['currency']
				|| $order->isSubscription() || 'refund' === (string) $order->type
				|| in_array( (string) $order->status, array( 'completed', 'cancelled', 'canceled', 'failed' ), true )
				|| ! in_array( (string) $order->payment_status, array( 'pending', 'partially_paid', 'paid' ), true )
				|| (int) ( $order->total_refund ?? 0 ) !== 0 ) {
				return new \WP_Error( 'native_order_review', __( 'Order is missing or has a status that needs specialist review. Nothing was changed.', 'hvacb' ) );
			}
			// Never infer or overwrite received money. Require existing payment
			// records to agree with the current native order before unlocking.
			if ( (int) $fresh['paid_minor'] !== (int) $order->total_paid ||
				(int) $fresh['total_minor'] !== (int) $order->total_amount ||
				(int) $fresh['tax_minor'] !== (int) $order->tax_total ||
				(int) $order->total_paid < 0 || (int) $order->total_paid > (int) $order->total_amount ) {
				return new \WP_Error( 'order_money_mismatch', __( 'The booking and native order financial totals do not match. Review the discrepancy before unlocking changes.', 'hvacb' ) );
			}
			$success_paid = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(total),0) FROM {$wpdb->prefix}fct_order_transactions
				WHERE order_id = %d AND status = 'succeeded' AND transaction_type = 'charge'", $order_id
			) );
			if ( $success_paid !== (int) $order->total_paid ) {
				return new \WP_Error( 'order_receipt_mismatch', __( 'Recorded payments do not agree with the transaction ledger. Manager review is required.', 'hvacb' ) );
			}
			$sum = 0;
			$native = array();
			foreach ( $order->order_items as $item ) {
				$qty = (int) $item->quantity;
				if ( $qty < 1 || (int) $item->subtotal < 0 || (int) $item->unit_price < 0 ) {
					return new \WP_Error( 'order_item_invalid', __( 'A native order item has inconsistent values. No changes made.', 'hvacb' ) );
				}
				$sum += (int) $item->subtotal;
				$native[] = array( (int) $item->post_id, (int) $item->object_id, $qty, (int) $item->unit_price, (int) $item->subtotal );
			}
			if ( ! $native || $sum !== (int) $order->subtotal ||
				(int) $order->total_amount !== (int) $order->subtotal + (int) $order->tax_total ||
				(int) $order->coupon_discount_total !== 0 || (int) $order->manual_discount_total !== 0 ||
				(int) $order->shipping_total !== 0 || (int) $order->fee_total !== 0 ) {
				return new \WP_Error( 'order_totals_need_review', __( 'Order contains a subtotal, tax or adjustment discrepancy. Use Orders to review it before unlocking.', 'hvacb' ) );
			}
			// A failed add must not be silently repeated. Only mirror EXISTING
			// native lines; if any line mirror fails, keep the connection blocked.
			if ( ! OrderLineSync::sync( $fresh, $order ) ) {
				return new \WP_Error( 'order_line_sync_failed', __( 'The order is intact, but booking service lines could not be reconciled.', 'hvacb' ) );
			}
			$latest = $repo->find( $id );
			$local = $repo->items( $id );
			$check = array();
			foreach ( $local as $item ) { $check[] = array(
				(int) $item['product_id'], (int) $item['variant_id'], (int) $item['quantity'], (int) $item['unit_minor'], (int) $item['line_minor']
			);
			}
			sort( $native );
			sort( $check );
			if ( ! $latest || (int) $latest['subtotal_minor'] !== (int) $order->subtotal ||
				wp_json_encode( $native ) !== wp_json_encode( $check ) ) {
				return new \WP_Error( 'order_line_disagreement', __( 'Order items still differ from the booking. Nothing has been unlocked.', 'hvacb' ) );
			}
			// Conditional state transition: an unrelated admin change wins.
			$updated = $wpdb->update( $wpdb->prefix . 'hvacb_order_links', array(
				'state' => OrderLinkStore::READY, 'last_error' => '',
				'last_synced_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ),
			), array(
				'id' => (int) $link['id'], 'booking_id' => $id, 'order_id' => $order_id,
				'state' => OrderLinkStore::ATTENTION, 'last_error' => (string) $link['last_error'],
			) );
			if ( 1 !== (int) $updated ) {
				return new \WP_Error( 'order_recheck_race', __( 'Order status changed during review. Reload to see the current connection state.', 'hvacb' ) );
			}
			// The native state is already verified and restored. An optional log
			// failure must never turn a successful recovery into a false error.
			try {
				\HVACB\Automation\WorkflowEvents::log( $latest, 'order_link_rechecked',
					'Native order connection reviewed',
					'Manager #' . get_current_user_id() . ' verified order #' . $order_id .
					' items, subtotal, tax, total and successful payment sum. No products or payments were added.',
					'order-link-rechecked-' . $order_id . '-' . (string) current_time( 'timestamp', true ) );
			} catch ( \Throwable $ignored ) { /* Link state is authoritative. */ }
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'order_recheck_failed', __( 'Unable to verify this order. Connection remains blocked; review the native order.', 'hvacb' ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
