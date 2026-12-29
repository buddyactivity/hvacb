<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\QuoteDrafts;
use HVACB\Commerce\OrderAdapter;
use HVACB\Commerce\OrderLineSync;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Commerce\OrderReactions;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Booking-linked native FluentCart work editor. Catalogue additions, one-off
 * labour/parts, and unpaid quantity corrections share one manager workspace.
 * Extra charges require a staff-attested customer agreement; existing payments
 * remain native FluentCart records. The approved quotation stays immutable.
 */
final class ExistingOrderEditor {
	const HOOK = 'hvacb_order_add_work';

	public static function register(): void {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
	}

	private static function order_for( array $booking ) {
		if ( ! class_exists( '\FluentCart\App\Models\Order' ) ) { return null;
		}
		$link = ( new BookingRepository() )->order_link( (int) $booking['id'] );
		if ( ! $link || 'created' !== (string) $link['state'] && 'ready' !== (string) $link['state'] ) { return null;
		}
		if ( (int) ( $link['order_id'] ?? 0 ) < 1 ) { return null;
		}
		return \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $link['order_id'] );
	}

	private static function reason( array $booking, $order, bool $custom_add = false ): string {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) || ! current_user_can( 'hvacb_manage_settings' )
			|| ! Scope::can_see( $booking ) ) { return 'Only an authorized owner or manager can change an order.';
		}
		if ( 'success' !== (string) $booking['status'] || ! empty( $booking['is_enquiry'] ) ) { return 'An open enquiry uses the quotation editor instead.';
		}
		$quote = QuoteDrafts::for_booking( (int) $booking['id'] );
		if ( $quote && ( 'ordered' !== (string) $quote['status'] || (int) ( $quote['order_id'] ?? 0 ) !== (int) ( $order->id ?? 0 ) ) ) { return 'Quotation/order conversion requires review before extra work can be added.';
		}
		if ( ! $order ) { return 'The order is missing or requires reconciliation.';
		}
		if ( (string) $booking['currency'] !== (string) $order->currency ) { return 'The booking and order currencies do not match.';
		}
		if ( (int) ( $booking['paid_minor'] ?? 0 ) !== (int) $order->total_paid ) { return 'Payment synchronization is not complete. Refresh the booking before changing the price.';
		}
		if ( 'online' === (string) ( $booking['payment_method'] ?? '' ) || ( 'offline_payment' !== (string) $order->payment_method && 'pending' === (string) $order->payment_status ) ) { return 'A gateway payment may be in progress; the order cannot be edited here.';
		}
		if ( 'offline_payment' !== (string) $order->payment_method && class_exists( '\FluentCart\App\Models\OrderTransaction' ) ) {
			$pending_charge = \FluentCart\App\Models\OrderTransaction::query()->where( 'order_id', (int) $order->id )
				->where( 'transaction_type', 'charge' )->whereIn( 'status', array( 'pending', 'processing', 'initiated' ) )->first();
			if ( $pending_charge ) { return 'A payment attempt is pending at the gateway. Finish or cancel it before changing the order amount.';
			}
		}
		if ( 'reported' === (string) $booking['payment_evidence_status'] ) { return 'An unverified customer payment report is pending. Review it before changing the work.';
		}
		if ( ! in_array( (string) $order->payment_status, array( 'pending', 'partially_paid', 'paid' ), true ) ) { return 'This payment state requires financial review before repricing the order.';
		}
		if ( (int) ( $order->total_refund ?? 0 ) > 0 || 'refunded' === (string) $booking['payment_state'] ) { return 'Refunded orders need a separately reviewed charge; their history must remain intact.';
		}
		if ( (string) $booking['fulfilment_status'] === 'completed' ) { return 'Completed work cannot be repriced from this screen.';
		}
		if ( in_array( (string) $order->status, array( 'completed', 'cancelled', 'canceled', 'failed' ), true )
			|| $order->isSubscription() || (string) $order->type === 'refund' ) { return 'This native order cannot be edited.';
		}
		if ( (int) $order->coupon_discount_total || (int) $order->manual_discount_total || (int) $order->shipping_total
			|| (int) $order->fee_total || (int) $booking['redeemed_points'] || (int) $booking['entitlement_units']
			|| (int) $booking['plan_discount_minor'] ) { return 'This order has discounts, plan benefits, or extra fees; edit it with specialist review.';
		}
		$fx = (float) ( $order->rate ?? 1 );
		if ( abs( $fx - 1.0 ) > 0.000001 ) { return 'Multi-currency orders require the order editor.';
		}
		foreach ( $order->order_items as $item ) {
			$is_custom = (int) $item->post_id < 1 && (int) $item->object_id < 1;
			if ( $custom_add && $is_custom && in_array( (string) $item->payment_type, array( '', 'onetime' ), true )
				&& (int) $item->discount_total === 0 && (int) $item->unit_price >= 0 ) { continue;
			}
			if ( (int) $item->post_id < 1 || (int) $item->object_id < 1 || (string) $item->payment_type !== 'onetime'
				|| (int) $item->discount_total !== 0 || (int) $item->unit_price < 0 ) {
				return 'Catalogue edits are unavailable for special order lines. You can still add another native custom labour or part where permitted.';
			}
		}
		return '';
	}

	private static function fingerprint( $order ): string {
		$rows = array();
		foreach ( $order->order_items as $item ) {
			$rows[] = array( (int) $item->id, (int) $item->object_id, (int) $item->quantity, (int) $item->unit_price );
		}
		return hash_hmac( 'sha256', wp_json_encode( array(
			(int) $order->id, (string) $order->updated_at, (int) $order->total_amount,
			(int) $order->total_paid, (int) $order->total_refund, (string) $order->payment_status, $rows,
		) ), wp_salt( 'auth' ) );
	}

	/**
	 * What the Services and parts card needs for editing: the "Add item" panel (catalogue item, one-off labour or part,
	 * or a quantity change, in one form with one customer-agreement block) and a short note when editing is not
	 * possible. Every field goes to the same handler as before.
	 *
	 * @return array{panel:string,note:string} escaped html; panel is empty when nothing can be edited
	 */
	public static function workspace( array $booking ): array {
		$order = self::order_for( $booking );
		if ( ! $order ) {
			$linked = ( new BookingRepository() )->order_link( (int) $booking['id'] );
			ob_start();
			if ( $linked && 'needs_attention' === (string) $linked['state'] ) {
				OrderConnectionReview::render( $booking, $linked );
			} elseif ( $linked && (int) ( $linked['order_id'] ?? 0 ) > 0 ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The order is linked, but it is not currently editable. Review its status in Orders before making changes.', 'hvacb' ) . '</p></div>';
			}
			return array( 'panel' => '', 'note' => (string) ob_get_clean() );
		}
		$reason        = self::reason( $booking, $order );
		$custom_reason = self::reason( $booking, $order, true );
		if ( '' !== $reason && '' !== $custom_reason ) {
			return array( 'panel' => '', 'note' => '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Changes restricted:', 'hvacb' ) . '</strong> ' . esc_html( $reason ) . '</p></div>' );
		}
		$paid  = (int) $order->total_paid > 0;
		$panes = array();
		if ( '' === $reason ) {
			$panes['add'] = $paid ? __( 'Record approval & add extra work', 'hvacb' ) : __( 'Add to existing order', 'hvacb' );
		}
		if ( '' === $custom_reason ) {
			$panes['add_custom'] = __( 'Record approval & add custom charge', 'hvacb' );
		}
		if ( '' === $reason && ! $paid && count( $order->order_items ) > 0 ) {
			$panes['change_qty'] = __( 'Apply change to existing order', 'hvacb' );
		}
		$tabs   = array( 'add' => __( 'From catalogue', 'hvacb' ), 'add_custom' => __( 'One-off labour or part', 'hvacb' ), 'change_qty' => __( 'Change quantity or remove', 'hvacb' ) );
		$first  = (string) key( $panes );
		$selected = array();
		foreach ( $order->order_items as $item ) {
			$selected[ (int) $item->object_id ] = true;
		}
		ob_start();
		echo '<div class="hvacb-bp-panel" id="hvacb-add-panel" hidden>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-bp-addform>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $booking['id'] . '">';
		echo '<input type="hidden" name="order_snapshot" value="' . esc_attr( self::fingerprint( $order ) ) . '">';
		wp_nonce_field( 'hvacb_order_add_work_' . (int) $booking['id'] );
		echo '<input type="hidden" name="mutation_key" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		echo '<input type="hidden" name="mode" value="' . esc_attr( $first ) . '" data-bp-mode>';
		echo '<div class="hvacb-bp-addtabs" role="tablist">';
		foreach ( $panes as $mode => $label ) {
			printf( '<button type="button" role="tab" aria-selected="%s" data-pane="%s" data-label="%s">%s</button>', $mode === $first ? 'true' : 'false', esc_attr( $mode ), esc_attr( $label ), esc_html( $tabs[ $mode ] ) );
		}
		echo '</div>';
		if ( isset( $panes['add'] ) ) {
			echo '<div class="hvacb-bp-pane" data-pane="add"' . ( 'add' === $first ? '' : ' hidden' ) . '>';
			echo '<p class="description">' . esc_html( $paid ? __( 'Customer-approved extra work. The amount previously paid stays recorded; the store recalculates only the outstanding balance.', 'hvacb' ) : __( 'Add work to this unpaid order. This will not create another order.', 'hvacb' ) ) . '</p>';
			if ( QuoteDrafts::for_booking( (int) $booking['id'] ) ) {
				echo '<p class="description">' . esc_html__( 'The original approved quotation remains unchanged. Any new work is recorded as a separately authorized order amendment.', 'hvacb' ) . '</p>';
			}
			WorkItemFields::catalogue( (string) $booking['currency'], array_keys( $selected ), 'variation_id', 'quantity', 'custom_price', true );
			echo '</div>';
		}
		if ( isset( $panes['add_custom'] ) ) {
			echo '<div class="hvacb-bp-pane" data-pane="add_custom"' . ( 'add_custom' === $first ? '' : ' hidden' ) . '>';
			echo '<p class="description">' . esc_html__( 'A job-specific custom charge, not a new catalogue product. The order stores the actual order item and recalculates its tax.', 'hvacb' ) . '</p>';
			WorkItemFields::custom( (string) $booking['currency'], 'custom_type', 'item_name', 'quantity', 'custom_price', true );
			echo '</div>';
		}
		if ( isset( $panes['change_qty'] ) ) {
			echo '<div class="hvacb-bp-pane" data-pane="change_qty"' . ( 'change_qty' === $first ? '' : ' hidden' ) . '>';
			echo '<p class="description">' . esc_html__( 'Only before any money is received. Updating or removing an item recalculates the same order; it never refunds an existing payment.', 'hvacb' ) . '</p>';
			echo '<div class="hvacb-bp-row2"><div class="fld"><label for="hvacb-line-id">' . esc_html__( 'Existing product or service', 'hvacb' ) . '</label><select id="hvacb-line-id" name="line_id" required><option value="0">' . esc_html__( 'Select an existing item', 'hvacb' ) . '</option>';
			foreach ( $order->order_items as $item ) {
				echo '<option value="' . (int) $item->id . '">' . esc_html( (string) $item->post_title . ' · ' . __( 'Current quantity', 'hvacb' ) . ' ' . (int) $item->quantity ) . '</option>';
			}
			echo '</select></div><div class="fld"><label for="hvacb-new-qty">' . esc_html__( 'New quantity (0 to remove)', 'hvacb' ) . '</label><input id="hvacb-new-qty" type="number" name="new_quantity" min="0" max="99" placeholder="' . esc_attr__( 'Enter new quantity', 'hvacb' ) . '" required></div></div>';
			echo '</div>';
		}
		echo '<div class="hvacb-bp-agree"><strong>' . esc_html__( 'Customer agreement', 'hvacb' ) . '</strong>';
		echo '<div class="hvacb-bp-row2"><div class="fld" style="margin:0"><label for="hvacb-consent-channel">' . esc_html__( 'How did they agree?', 'hvacb' ) . '</label><select id="hvacb-consent-channel" name="consent_channel" required><option value="">' . esc_html__( 'Select how you confirmed', 'hvacb' ) . '</option><option value="phone">' . esc_html__( 'Phone call', 'hvacb' ) . '</option><option value="in_person">' . esc_html__( 'In person', 'hvacb' ) . '</option></select></div>';
		echo '<div class="fld" style="margin:0"><label for="hvacb-consent-note">' . esc_html( $paid ? __( 'Context (required after payment)', 'hvacb' ) : __( 'Context (optional)', 'hvacb' ) ) . '</label><textarea id="hvacb-consent-note" name="consent_note" maxlength="1000" rows="2" placeholder="' . esc_attr__( 'Example: Agreed to add a capacitor replacement at the discussed price.', 'hvacb' ) . '"' . ( $paid ? ' required' : '' ) . '></textarea></div></div>';
		echo '<label class="chk"><input type="checkbox" name="agreed" value="1" required> ' . esc_html__( 'I confirm the customer agreed to this change in work and price.', 'hvacb' ) . '</label>';
		echo '<span class="description">' . esc_html__( 'The store recalculates the final taxes and amount. Existing money records are never modified by this form.', 'hvacb' ) . '</span></div>';
		echo '<div style="display:flex;gap:8px"><button type="submit" class="button button-primary" data-bp-submit>' . esc_html( $panes[ $first ] ) . '</button><button type="button" class="button" data-bp-add-close>' . esc_html__( 'Cancel', 'hvacb' ) . '</button></div>';
		echo '</form></div>';
		$note = '';
		if ( '' !== $reason ) {
			$note = '<p class="description">' . esc_html( $reason ) . '</p>';
		}
		return array( 'panel' => (string) ob_get_clean(), 'note' => $note );
	}



	public static function handle(): void {
		$id = isset( $_POST['booking'] ) ? absint( $_POST['booking'] ) : 0;
		if ( ! $id || ! current_user_can( 'hvacb_manage_bookings' ) || ! current_user_can( 'hvacb_manage_settings' )
			|| ! check_admin_referer( 'hvacb_order_add_work_' . $id ) ) { wp_die( esc_html__( 'Permission denied.', 'hvacb' ), 403 );
		}
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) { wp_die( esc_html__( 'Booking not found.', 'hvacb' ), 404 );
		}
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$qty = isset( $_POST['quantity'] ) ? absint( $_POST['quantity'] ) : 0;
		$custom = isset( $_POST['custom_price'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_price'] ) ) : '';
		$expected = isset( $_POST['order_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['order_snapshot'] ) ) : '';
		$mutation_key = isset( $_POST['mutation_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mutation_key'] ) ) : '';
		$agreement = ! empty( $_POST['agreed'] );
		$channel = isset( $_POST['consent_channel'] ) ? sanitize_key( wp_unslash( $_POST['consent_channel'] ) ) : '';
		$context = isset( $_POST['consent_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['consent_note'] ) ) : '';
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'add';
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $mutation_key ) ) {
			wp_safe_redirect( add_query_arg( 'hvacb_error', rawurlencode( __( 'Reload the booking to get a fresh secure form before trying again.', 'hvacb' ) ), Scope::detail_url( $id ) ) . '#hvacb-work' );
			exit;
		}
		$notice = 'change_qty' === $mode
			? self::change_quantity( $booking, absint( $_POST['line_id'] ?? 0 ), intval( $_POST['new_quantity'] ?? -1 ), $expected, $agreement, $channel, $mutation_key )
			: ( 'add_custom' === $mode ? self::add_custom( $booking,
				isset( $_POST['item_name'] ) ? sanitize_text_field( wp_unslash( $_POST['item_name'] ) ) : '',
				$qty, $custom, $expected, $agreement, $channel, $context,
				isset( $_POST['custom_type'] ) ? sanitize_key( wp_unslash( $_POST['custom_type'] ) ) : 'labour', $mutation_key )
				: ( 'add' === $mode ? self::add( $booking, $variation_id, $qty, $custom, $expected, $agreement, $channel, $context, $mutation_key ) : new \WP_Error( 'edit_mode_invalid', __( 'Invalid work-edit action.', 'hvacb' ) ) ) );
		$args = is_wp_error( $notice ) ? array( 'hvacb_error' => rawurlencode( $notice->get_error_message() ) ) : array( 'hvacb_work_added' => '1' );
		wp_safe_redirect( add_query_arg( $args, Scope::detail_url( $id ) ) . '#hvacb-work' );
		exit;
	}

	/** A rejected edit is not automatically a corrupted order. Check whether FluentCart wrote anything. */
	private static function native_edit_error( array $booking, $original, array $response, string $fallback ): \WP_Error {
		$latest = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $original->id );
		if ( ! $latest || ! hash_equals( self::fingerprint( $original ), self::fingerprint( $latest ) ) ) {
			self::mark_attention( $booking );
			return new \WP_Error( 'native_change_uncertain', __( 'The store rejected the request after the order changed. Recheck this order connection before attempting another edit.', 'hvacb' ) );
		}
		$data = (array) ( $response['data'] ?? array() );
		$message = (string) ( $data['message'] ?? '' );
		if ( '' === trim( $message ) ) { $message = $fallback;
		}
		return new \WP_Error( 'native_validation_rejected', mb_substr( sanitize_text_field( $message ), 0, 250 ) . ' ' . __( 'No order change was detected. Reload the booking to retry.', 'hvacb' ) );
	}

	private static function mark_attention( array $booking ): void {
		$link = ( new BookingRepository() )->order_link( (int) $booking['id'] );
		if ( $link && (int) ( $link['order_id'] ?? 0 ) > 0 ) {
			( new OrderLinkStore() )->update( (int) $link['id'], array(
				'state' => OrderLinkStore::ATTENTION,
				'last_error' => 'native_order_edit_requires_reconciliation',
			) );
		}
	}

	private static function add( array $booking, int $vid, int $qty, string $custom_price, string $expected, bool $agreed, string $channel, string $context, string $mutation_key ) {
		global $wpdb;
		if ( ! $agreed ) { return new \WP_Error( 'customer_agreement_missing', __( 'Confirm customer agreement before adding charges.', 'hvacb' ) );
		}
		if ( ! in_array( $channel, array( 'phone', 'in_person' ), true ) ) { return new \WP_Error( 'customer_agreement_channel', __( 'Select how the customer confirmed agreement.', 'hvacb' ) );
		}
		$context = mb_substr( sanitize_textarea_field( $context ), 0, 1000 );
		if ( $vid < 1 || $qty < 1 || $qty > 99 ) { return new \WP_Error( 'invalid_item', __( 'Select one item and a valid quantity.', 'hvacb' ) );
		}
		$lock = 'hvacb_order_add_' . (int) $booking['id'];
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'order_busy', __( 'Another team member is updating this booking. Reload and try again.', 'hvacb' ) );
		}
		$attempted = false;
		try {
			$fresh = ( new BookingRepository() )->find( (int) $booking['id'] );
			$order = $fresh ? self::order_for( $fresh ) : null;
			$reason = $fresh ? self::reason( $fresh, $order ) : __( 'Booking unavailable.', 'hvacb' );
			if ( '' !== $reason ) { return new \WP_Error( 'order_edit_restricted', $reason );
			}
			if ( ! ctype_xdigit( $expected ) || strlen( $expected ) !== 64 || ! hash_equals( self::fingerprint( $order ), $expected ) ) {
				return new \WP_Error( 'order_edit_conflict', __( 'The order changed after this page loaded. Reload and review its items before saving.', 'hvacb' ) );
			}
			$variation = \FluentCart\App\Models\ProductVariation::query()->find( $vid );
			if ( ! $variation || 'active' !== (string) $variation->item_status
				|| 'publish' !== get_post_status( (int) $variation->post_id )
				|| 'onetime' !== (string) $variation->payment_type ) {
				return new \WP_Error( 'order_item_unavailable', __( 'The selected product is not a published one-time item.', 'hvacb' ) );
			}
			foreach ( $order->order_items as $item ) {
				if ( (int) $item->object_id === $vid ) { return new \WP_Error( 'order_item_exists', __( 'This product already exists on the order. Edit its quantity directly in Orders.', 'hvacb' ) );
				}
			}
			$price = (int) $variation->item_price;
			if ( '' !== $custom_price ) {
				$parsed = QuoteDrafts::parse_money( $custom_price, Currency::decimals( (string) $fresh['currency'] ) );
				if ( is_wp_error( $parsed ) ) { return $parsed;
				}
				$price = (int) $parsed;
			}
			if ( (int) $order->total_paid > 0 && '' === trim( $context ) ) { return new \WP_Error( 'agreement_details_required', __( 'Record agreement context before changing a previously paid order.', 'hvacb' ) );
			}
			if ( $price < 1 || $price > 90000000000000 || $qty * $price > 9000000000000000 ) {
				return new \WP_Error( 'order_price_invalid', __( 'Enter a valid positive price.', 'hvacb' ) );
			}
			$items = array();
			$subtotal = 0;
			foreach ( $order->order_items as $item ) {
				$subtotal += (int) $item->subtotal;
				$items[] = array(
					'id' => (int) $item->id, 'order_id' => (int) $order->id,
					'post_id' => (int) $item->post_id, 'object_id' => (int) $item->object_id,
					'post_title' => (string) $item->post_title, 'title' => (string) $item->title,
					'quantity' => (int) $item->quantity, 'unit_price' => (int) $item->unit_price,
					'discount_total' => (int) $item->discount_total,
					'shipping_charge' => (int) ( $item->shipping_charge ?? 0 ),
					'line_total' => (int) $item->line_total, 'fulfillment_type' => (string) $item->fulfillment_type,
					'payment_type' => (string) $item->payment_type,
				);
			}
			$subtotal += $price * $qty;
			$items[] = array(
				'post_id' => (int) $variation->post_id, 'object_id' => $vid,
				'quantity' => $qty, 'unit_price' => $price,
				'post_title' => get_the_title( (int) $variation->post_id ),
				'title' => (string) $variation->variation_title,
				'fulfillment_type' => (string) $variation->fulfillment_type,
				'payment_type' => 'onetime', 'discount_total' => 0,
				'shipping_charge' => 0,
			);
			// Invoke FluentCart's own order-update route; it owns all tax, item
			// persistence, stock and pending charge transaction recalculation.
			// Record immutable, tenant-scoped consent evidence BEFORE changing a paid order.
			// If this audit cannot be written, fail closed without touching FluentCart.
			$dedupe = 'order-extra-consent-' . (int) $order->id . '-' . substr( hash( 'sha256', $mutation_key ), 0, 38 );
			$audit = $wpdb->insert( $wpdb->prefix . 'hvacb_booking_activity', array(
				'business_id' => (int) $fresh['business_id'], 'booking_id' => (int) $fresh['id'],
				'dedupe_key' => $dedupe, 'event_type' => 'booking_order_extra_consent',
				'title' => 'Customer authorization for additional work',
				'message' => 'Manager #' . get_current_user_id() . ' attested customer approval (' . $channel . ') of variation #' . $vid . ', quantity ' . $qty . ', unit price ' . $price . ' minor; previously paid ' . (int) $order->total_paid . ' minor. Context: ' . $context,
				'created_at' => current_time( 'mysql', true ),
			) );
			if ( 1 !== (int) $audit ) { return new \WP_Error( 'extra_work_audit_failed', __( 'Authorization could not be recorded. No order changes were made.', 'hvacb' ) );
			}
			$adapter = new OrderAdapter( new OrderLinkStore() );
			$attempted = true;
			$result = $adapter->rest_transport( 'POST', OrderAdapter::NS . '/orders/' . (int) $order->id, array(
				'customer_id' => (int) $order->customer_id,
				'order_items' => $items, 'subtotal' => $subtotal,
				'total_amount' => (int) $order->total_amount + $price * $qty,
			) );
			if ( (int) ( $result['status'] ?? 0 ) < 200 || (int) $result['status'] >= 300 ) {
				return self::native_edit_error( $fresh, $order, $result, __( 'The store rejected this product addition.', 'hvacb' ) );
			}
			$updated = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $order->id );
			// Run FluentCart's strict item-and-tax recalculation after its normal
			// update: the controller's initial tax pass may swallow a tax failure.
			if ( $updated && class_exists( '\FluentCart\Api\Resource\OrderResource' ) ) {
				$updated = \FluentCart\Api\Resource\OrderResource::syncItemDerivedTotals( $updated );
				$updated->refresh()->load( 'order_items' );
			}
			$matched = false;
			foreach ( ( $updated ? $updated->order_items : array() ) as $item ) {
				if ( (int) $item->object_id === $vid && (int) $item->quantity === $qty && (int) $item->unit_price === $price ) { $matched = true;
				}
			}
			if ( ! $updated || ! $matched || (int) $updated->total_paid !== (int) $order->total_paid
				|| (int) $updated->total_refund !== (int) $order->total_refund
				|| (int) $updated->total_amount <= (int) $order->total_amount ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'native_order_edit_attention', __( 'The store returned an unexpected result. Review the native order before any further changes.', 'hvacb' ) );
			}
			$latest = ( new BookingRepository() )->find( (int) $fresh['id'] );
			$synced = OrderLineSync::sync( $latest, $updated );
			OrderReactions::reconcile( (int) $updated->id );
			if ( ! $synced ) { self::mark_attention( $fresh );
			}
			if ( ! $synced ) { return new \WP_Error( 'booking_items_sync_attention', __( 'Order updated, but booking items need reconciliation. Do not add it again.', 'hvacb' ) );
			}
			$final = ( new BookingRepository() )->find( (int) $fresh['id'] );
			if ( ! $final ) { self::mark_attention( $fresh ); return new \WP_Error( 'booking_missing_after_edit', __( 'Native order updated, but booking lookup failed. Reconcile the order.', 'hvacb' ) ); }
			\HVACB\Automation\WorkflowEvents::log( $final, 'products_added_to_order',
				'Additional work added to the existing order',
				'Manager #' . get_current_user_id() . ' attested to customer agreement; added variation #' . $vid .
				', quantity ' . $qty . ', unit price (minor) ' . $price . ', to order #' . $updated->id . '.',
				'order-edit-' . (int) $updated->id . '-' . $vid . '-' . (string) $updated->updated_at );
			do_action( 'hvacb_booking_products_updated', $final );
			return true;
		} catch ( \Throwable $e ) {
			if ( $attempted ) { self::mark_attention( $booking );
			}
			return new \WP_Error( 'order_edit_failed', __( 'Could not complete the order update. Inspect the order before retrying.', 'hvacb' ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Safe quantity correction/removal before the native order has ever received money. */
	private static function change_quantity( array $booking, int $line_id, int $new_quantity, string $expected, bool $agreed, string $channel, string $mutation_key ) {
		global $wpdb;
		if ( ! $agreed || ! in_array( $channel, array( 'phone', 'in_person' ), true ) ) {
			return new \WP_Error( 'change_consent_required', __( 'Record the customer agreement before changing their order.', 'hvacb' ) );
		}
		if ( $line_id < 1 || $new_quantity < 0 || $new_quantity > 99 ) {
			return new \WP_Error( 'quantity_invalid', __( 'Select a product and a quantity from 0 to 99.', 'hvacb' ) );
		}
		$lock = 'hvacb_order_add_' . (int) $booking['id'];
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'order_busy', __( 'Another order change is running. Reload and try again.', 'hvacb' ) );
		}
		$attempted = false;
		try {
			$fresh = ( new BookingRepository() )->find( (int) $booking['id'] );
			$order = $fresh ? self::order_for( $fresh ) : null;
			$reason = $fresh ? self::reason( $fresh, $order ) : __( 'Booking unavailable.', 'hvacb' );
			if ( '' !== $reason ) { return new \WP_Error( 'order_edit_restricted', $reason );
			}
			if ( (int) $order->total_paid !== 0 || (int) $fresh['paid_minor'] !== 0 ) {
				return new \WP_Error( 'quantity_paid_restricted', __( 'An order with a payment cannot be reduced or repriced here.', 'hvacb' ) );
			}
			if ( strlen( $expected ) !== 64 || ! ctype_xdigit( $expected ) || ! hash_equals( self::fingerprint( $order ), $expected ) ) {
				return new \WP_Error( 'order_edit_conflict', __( 'This order changed. Reload the latest price before editing.', 'hvacb' ) );
			}
			$selected = null;
			foreach ( $order->order_items as $line ) { if ( (int) $line->id === $line_id ) { $selected = $line;
			}
			}
			if ( ! $selected ) { return new \WP_Error( 'line_missing', __( 'The selected order item was not found.', 'hvacb' ) );
			}
			if ( $new_quantity === (int) $selected->quantity ) {
				return new \WP_Error( 'quantity_unchanged', __( 'The quantity has not changed.', 'hvacb' ) );
			}
			if ( 0 === $new_quantity && count( $order->order_items ) < 2 ) {
				return new \WP_Error( 'remove_last_item', __( 'An order must retain at least one item. Cancel it through the normal workflow instead.', 'hvacb' ) );
			}
			$items = array();
			$subtotal = 0;
			foreach ( $order->order_items as $line ) {
				$qty = (int) $line->id === $line_id ? $new_quantity : (int) $line->quantity;
				if ( $qty === 0 ) { continue;
				}
				$subtotal += $qty * (int) $line->unit_price;
				$items[] = array(
					'id' => (int) $line->id, 'order_id' => (int) $order->id,
					'post_id' => (int) $line->post_id, 'object_id' => (int) $line->object_id,
					'post_title' => (string) $line->post_title, 'title' => (string) $line->title,
					'quantity' => $qty, 'unit_price' => (int) $line->unit_price,
					'discount_total' => 0, 'line_total' => $qty * (int) $line->unit_price,
					'shipping_charge' => (int) ( $line->shipping_charge ?? 0 ),
					'fulfillment_type' => (string) $line->fulfillment_type,
					'payment_type' => (string) $line->payment_type,
				);
			}
			if ( ! $items || $subtotal < 1 ) { return new \WP_Error( 'quantity_total_invalid', __( 'Order must retain an item with a positive price.', 'hvacb' ) );
			}
			$dedupe = 'order-quantity-consent-' . (int) $order->id . '-' . substr( hash( 'sha256', $mutation_key ), 0, 38 );
			$audit = $wpdb->insert( $wpdb->prefix . 'hvacb_booking_activity', array(
				'business_id' => (int) $fresh['business_id'], 'booking_id' => (int) $fresh['id'],
				'dedupe_key' => $dedupe, 'event_type' => 'booking_order_quantity_consent',
				'title' => 'Customer-authorized service quantity adjustment',
				'message' => 'Manager #' . get_current_user_id() . ' attested customer approval (' . $channel . ') for order #' . (int) $order->id . ', line #' . $line_id . ': quantity ' . (int) $selected->quantity . ' -> ' . $new_quantity . '. No money previously received.',
				'created_at' => current_time( 'mysql', true ),
			) );
			if ( 1 !== (int) $audit ) { return new \WP_Error( 'quantity_audit_failed', __( 'Could not record customer approval. Order was not changed.', 'hvacb' ) );
			}
			$adapter = new OrderAdapter( new OrderLinkStore() );
			$attempted = true;
			$res = $adapter->rest_transport( 'POST', OrderAdapter::NS . '/orders/' . (int) $order->id, array(
				'customer_id' => (int) $order->customer_id, 'order_items' => $items,
				'deletedItems' => $new_quantity === 0 ? array( $line_id ) : array(),
				'subtotal' => $subtotal,
				'total_amount' => (int) $order->total_amount + ( $new_quantity - (int) $selected->quantity ) * (int) $selected->unit_price,
			) );
			if ( (int) ( $res['status'] ?? 0 ) < 200 || (int) $res['status'] >= 300 ) {
				return self::native_edit_error( $fresh, $order, $res, __( 'The store rejected the quantity change.', 'hvacb' ) );
			}
			$updated = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $order->id );
			if ( $updated && class_exists( '\FluentCart\Api\Resource\OrderResource' ) ) {
				$updated = \FluentCart\Api\Resource\OrderResource::syncItemDerivedTotals( $updated );
				$updated->refresh()->load( 'order_items' );
			}
			$found = false;
			foreach ( ( $updated ? $updated->order_items : array() ) as $item ) {
				if ( (int) $item->id === $line_id && (int) $item->quantity === $new_quantity ) { $found = true;
				}
			}
			if ( ! $updated || ( $new_quantity === 0 ? $found : ! $found ) || (int) $updated->total_paid !== 0 ||
				(int) $updated->subtotal !== $subtotal || (int) $updated->total_amount < 0 ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'quantity_attention', __( 'Native order changed unexpectedly. Reconcile it before attempting another edit.', 'hvacb' ) );
			}
			$sync = OrderLineSync::sync( $fresh, $updated );
			OrderReactions::reconcile( (int) $order->id );
			if ( ! $sync ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'quantity_sync_attention', __( 'The store updated the item, but the booking needs reconciliation. Do not resubmit.', 'hvacb' ) );
			}
			$final = ( new BookingRepository() )->find( (int) $fresh['id'] );
			if ( ! $final ) { self::mark_attention( $fresh ); return new \WP_Error( 'booking_missing_after_edit', __( 'Native order updated, but booking lookup failed. Reconcile the order.', 'hvacb' ) ); }
			\HVACB\Automation\WorkflowEvents::log( $final, 'order_quantity_updated', 'Order service quantity updated',
				'Order #' . (int) $order->id . ' line #' . $line_id . ' quantity changed from ' . (int) $selected->quantity . ' to ' . $new_quantity . '.',
				'quantity-' . (int) $order->id . '-' . $line_id . '-' . (string) $updated->updated_at );
			do_action( 'hvacb_booking_products_updated', $final );
			return true;
		} catch ( \Throwable $e ) {
			if ( $attempted ) { self::mark_attention( $booking );
			}
			return new \WP_Error( 'quantity_update_failed', __( 'Order change could not be confirmed. Check the order before retrying.', 'hvacb' ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Native custom labour/part. FluentCart already owns the item transaction,
	 * inventory/fulfilment classification and tax rebuild; do not duplicate them.
	 */
	private static function add_custom( array $booking, string $name, int $qty, string $raw_price, string $expected,
		bool $agreed, string $channel, string $context, string $kind, string $mutation_key ) {
		global $wpdb;
		$name = mb_substr( sanitize_text_field( $name ), 0, 191 );
		$context = mb_substr( sanitize_textarea_field( $context ), 0, 1000 );
		if ( ! $agreed || ! in_array( $channel, array( 'phone', 'in_person' ), true ) ) {
			return new \WP_Error( 'custom_consent_required', __( 'Record customer agreement before adding this labour or part.', 'hvacb' ) );
		}
		if ( '' === trim( $name ) || $qty < 1 || $qty > 99 || ! in_array( $kind, array( 'labour', 'part' ), true ) ) {
			return new \WP_Error( 'custom_item_invalid', __( 'Enter a charge name, type and valid quantity.', 'hvacb' ) );
		}
		$lock = 'hvacb_order_add_' . (int) $booking['id'];
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new \WP_Error( 'order_busy', __( 'Another change to this order is in progress. Reload before retrying.', 'hvacb' ) );
		}
		$attempted = false;
		try {
			$fresh = ( new BookingRepository() )->find( (int) $booking['id'] );
			$order = $fresh ? self::order_for( $fresh ) : null;
			$reason = $fresh ? self::reason( $fresh, $order, true ) : __( 'Booking unavailable.', 'hvacb' );
			if ( '' !== $reason ) { return new \WP_Error( 'custom_order_restricted', $reason );
			}
			if ( strlen( $expected ) !== 64 || ! ctype_xdigit( $expected ) || ! hash_equals( self::fingerprint( $order ), $expected ) ) {
				return new \WP_Error( 'custom_order_changed', __( 'The order changed. Reload and review it before adding the charge.', 'hvacb' ) );
			}
			$price = QuoteDrafts::parse_money( $raw_price, Currency::decimals( (string) $fresh['currency'] ) );
			if ( is_wp_error( $price ) ) { return $price;
			}
			$price = (int) $price;
			if ( $price < 1 || $price > 90000000000000 || $qty * $price > 9000000000000000 ) {
				return new \WP_Error( 'custom_price_invalid', __( 'A positive, supported unit price is required.', 'hvacb' ) );
			}
			if ( (int) $order->total_paid > 0 && '' === trim( $context ) ) {
				return new \WP_Error( 'custom_agreement_details', __( 'Record the agreement context for work added after payment.', 'hvacb' ) );
			}
			if ( ! class_exists( '\FluentCart\App\Helpers\OrderItemHelper' ) ) {
				return new \WP_Error( 'native_custom_unavailable', __( 'Custom-order item support is unavailable.', 'hvacb' ) );
			}
			$dedupe = 'order-custom-consent-' . (int) $order->id . '-' . substr(
				hash( 'sha256', $mutation_key ), 0, 38 );
			$audit = $wpdb->insert( $wpdb->prefix . 'hvacb_booking_activity', array(
				'business_id' => (int) $fresh['business_id'], 'booking_id' => (int) $fresh['id'],
				'dedupe_key' => $dedupe, 'event_type' => 'booking_order_custom_consent',
				'title' => 'Customer-authorized one-off labour or part',
				'message' => 'Manager #' . get_current_user_id() . ' attested customer authorization (' . $channel . ') for native order #' . (int) $order->id .
					': ' . $name . ' [' . $kind . '], quantity ' . $qty . ', unit price ' . $price .
					' minor; prior paid ' . (int) $order->total_paid . ' minor. Context: ' . $context,
				'created_at' => current_time( 'mysql', true ),
			) );
			if ( 1 !== (int) $audit ) {
				return new \WP_Error( 'custom_audit_failed', __( 'Customer agreement could not be recorded. Native order was not changed.', 'hvacb' ) );
			}
			$attempted = true;
			$added = ( new \FluentCart\App\Helpers\OrderItemHelper() )->processCustom( array(
				'title' => $name, 'quantity' => $qty, 'price' => $price,
				'fulfillment_type' => 'part' === $kind ? 'physical' : 'digital',
			), (int) $order->id );
			$updated = \FluentCart\App\Models\Order::query()->with( 'order_items' )->find( (int) $order->id );
			$matched = false;
			foreach ( ( $updated ? $updated->order_items : array() ) as $item ) {
				if ( (int) $item->id === (int) ( $added->id ?? 0 ) && (int) $item->quantity === $qty &&
					(int) $item->unit_price === $price && (string) $item->post_title === $name ) { $matched = true;
				}
			}
			if ( ! $updated || ! $matched || (int) $updated->total_paid !== (int) $order->total_paid ||
				(int) $updated->total_refund !== (int) $order->total_refund ||
				(int) $updated->total_amount <= (int) $order->total_amount ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'native_custom_attention', __( 'The store changed unexpectedly after the custom item. Review the native order before retrying.', 'hvacb' ) );
			}
			$sync = OrderLineSync::sync( $fresh, $updated );
			OrderReactions::reconcile( (int) $order->id );
			if ( ! $sync ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'custom_booking_attention', __( 'Custom charge exists on the order but booking synchronization needs attention. Do not resubmit.', 'hvacb' ) );
			}
			$final = ( new BookingRepository() )->find( (int) $fresh['id'] );
			if ( ! $final ) {
				self::mark_attention( $fresh );
				return new \WP_Error( 'custom_booking_missing', __( 'Custom charge exists on the order. Booking reconciliation is required.', 'hvacb' ) );
			}
			\HVACB\Automation\WorkflowEvents::log( $final, 'native_custom_item_added', 'One-off labour or part added',
				'Native order #' . (int) $order->id . ' item #' . (int) $added->id . ': ' . $name .
				', quantity ' . $qty . ', unit price ' . $price . ' minor. Received payments preserved.',
				'custom-add-' . (int) $order->id . '-' . (int) $added->id );
			do_action( 'hvacb_booking_products_updated', $final );
			return true;
		} catch ( \Throwable $e ) {
			if ( $attempted ) { self::mark_attention( $booking );
			}
			return new \WP_Error( 'native_custom_failed', __( 'Could not confirm the custom charge. Inspect the order before retrying.', 'hvacb' ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

}
