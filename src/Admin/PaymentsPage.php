<?php
namespace HVACB\Admin;

use HVACB\Payments\PaymentSettings;
use HVACB\Payments\GatewayAvailability;
use HVACB\Payments\NativeGatewayAvailability;
use HVACB\Payments\OnlinePaymentFlags;
use HVACB\Payments\PaymentChoice;
use HVACB\Payments\NativePaymentSetup;
use HVACB\Payments\Registrar;

defined( 'ABSPATH' ) || exit;

/** HVACB > Payments: how customers may pay for a booking. Owner-only: it holds the UPI ID and bank details customers send money to. */
final class PaymentsPage {
	const PAGE  = 'hvacb-payments';
	const CAP   = 'hvacb_manage_business_profile';
	const NONCE = 'hvacb_payments_save';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_hvacb_payments_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_media' ) );
	}

	/** Reuse the core WP Media Library instead of requiring a QR image URL. */
	public static function enqueue_media(): void {
		// Display-only route check; this hook runs after WordPress authenticates.
		if ( ! current_user_can( self::CAP ) || ! isset( $_GET['page'] ) ||
			self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { return;
		}
		wp_enqueue_media();
		$js = <<<'JS'
document.addEventListener('DOMContentLoaded',function(){
	var pick=document.getElementById('hvacb-pick-upi-qr');
	var remove=document.getElementById('hvacb-remove-upi-qr');
	var field=document.getElementById('hvacb-upi-qr-id');
	var preview=document.getElementById('hvacb-upi-qr-preview');
	if(!pick||!field||!preview||!window.wp||!wp.media)return;
	pick.addEventListener('click',function(e){
		e.preventDefault();
		var frame=wp.media({title:'Choose UPI QR image',button:{text:'Use this QR'},multiple:false,library:{type:'image'}});
		frame.on('select',function(){
			var x=frame.state().get('selection').first().toJSON();
			if(!x||!x.id)return;
			field.value=String(x.id);
			preview.src=(x.sizes&&x.sizes.medium&&x.sizes.medium.url)||x.url;
			preview.hidden=false;
		});
		frame.open();
	});
	if(remove)remove.addEventListener('click',function(e){e.preventDefault();field.value='0';preview.hidden=true;preview.removeAttribute('src');});
});
JS;
		wp_add_inline_script( 'media-views', $js, 'after' );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Payments', 'hvacb' ), __( 'Payments', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$before = PaymentSettings::get();
		$after  = PaymentSettings::save( wp_unslash( $_POST ) );
		// Online payment modes live in their own option, not in PaymentSettings:
		// advance and balance are refused in code, so they must not be storable
		// as "on" by a settings round-trip. OnlinePaymentFlags::save() enforces that.
		OnlinePaymentFlags::save( wp_unslash( $_POST ) );
		// One business-owner save prepares FluentCart's native offline order method.
		// Do not switch off native gateways when booking choices are switched off:
		// the broader FluentCart storefront may still rely on those gateways.
		$native_result = NativePaymentSetup::ensure_booking_gateway( $after );
		$flag = is_wp_error( $native_result ) ? 'native_failed' : 'saved';
		if ( ! empty( $_POST['upi_enabled'] ) && ! $after['upi_enabled'] ) {
			$flag = 'upi_invalid';
		} elseif ( ! empty( $_POST['bank_enabled'] ) && ! $after['bank_enabled'] ) {
			$flag = 'bank_invalid';
		} elseif ( ! empty( $_POST['partial_enabled'] ) && ! $after['partial_enabled'] ) {
			$flag = 'partial_invalid';
		}
		if ( is_wp_error( $native_result ) ) { $flag = 'native_failed';
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'notice' => $flag, 'was' => (int) $before['upi_enabled'] ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s = PaymentSettings::get();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only message
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Payments', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'Manage how customers can pay for bookings in one place. Customers choose a payment method after Personal Details. Actual payment receipts are managed by the store.', 'hvacb' ) . '</p>';
		$native = GatewayAvailability::enabled();
		$choices = PaymentChoice::client_config();
		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Booking payment setup', 'hvacb' ) . '</h2>';
		echo '<p>' . esc_html__( 'Choose the payment methods below and press Save. HVACB prepares the required cash/offline payment gateway automatically when needed. You do not need to enable a separate UPI gateway for manual UPI bookings.', 'hvacb' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Native order gateway:', 'hvacb' ) . '</strong> ' . ( $native['offline_payment'] ? esc_html__( 'Ready', 'hvacb' ) : esc_html__( 'Not ready — saving a valid booking payment method will set it up', 'hvacb' ) ) . '</p>';
		if ( ! $choices['visit'] && ! $choices['bank'] && ! $choices['upi'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No paid-booking payment choice is ready. Choose at least one valid booking payment method below and press Save. Booking submission remains blocked until native setup succeeds.', 'hvacb' ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html__( 'Advanced: The separate store UPI gateway only affects the standard store checkout. It is independent of the manual UPI instructions shown after a booking.', 'hvacb' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/settings/payments/' . Registrar::SLUG ) ) . '">' . esc_html__( 'Configure store checkout', 'hvacb' ) . '</a></p>';
		// Subscription checkout is owned by FluentCart, not the HVACB booking form.
		// Read native settings only; do not add a second billing configuration here.
		$mode_class = '\\FluentCart\\App\\Modules\\Subscriptions\\Services\\SubscriptionManagementMode';
		if ( class_exists( $mode_class ) ) {
			$store_billed = $mode_class::isStoreManaged();
			$manual_allowed = $store_billed || $mode_class::isManualFallbackEnabled();
			echo '<p class="description">' . esc_html__( 'Advanced storefront-only setting: The standard store checkout uses this subscription billing mode. HVACB subscriptions will use the HVACB booking checkout once the native subscription order integration is completed and tested.', 'hvacb' ) . ' ';
			echo esc_html( $manual_allowed
				? __( 'Store checkout permits eligible manual subscription gateways in this mode.', 'hvacb' )
				: __( 'Store checkout hides manual subscription gateways in this mode. This does not define future HVACB booking checkout availability.', 'hvacb' ) );
			echo '</p>';
		}
		echo '</div>';

		self::render_provider_card();

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved. Booking payment method checked.', 'hvacb' ) . '</p></div>';
		} elseif ( 'native_failed' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Your choices were saved, but cash/offline payment could not be enabled. Paid booking methods will remain unavailable until the native gateway is ready.', 'hvacb' ) . '</p></div>';
		} elseif ( 'upi_invalid' === $notice ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Saved, but UPI stays off: enter a valid UPI ID such as yourshop@okbank.', 'hvacb' ) . '</p></div>';
		} elseif ( 'bank_invalid' === $notice ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Saved, but bank transfer stays off: enter your bank details.', 'hvacb' ) . '</p></div>';
		}
		if ( 'partial_invalid' === $notice ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Partial payments were not enabled. Enter an advance percentage or amount greater than zero.', 'hvacb' ) . '</p></div>';
		}
		echo '<div class="hvacb-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="hvacb_payments_save">';
		wp_nonce_field( self::NONCE );

		echo '<h2>' . esc_html__( 'Ways to pay', 'hvacb' ) . '</h2>';
		echo '<p><label><input type="checkbox" name="pay_at_visit_enabled" value="1"' . checked( ! empty( $s['pay_at_visit_enabled'] ), true, false ) . '> <strong>' . esc_html__( 'Pay at the visit', 'hvacb' ) . '</strong></label><br><span class="description">' . esc_html__( 'The customer pays your team when the service is done. Your team records the payment.', 'hvacb' ) . '</span></p>';
		echo '<p><label><input type="checkbox" name="upi_enabled" value="1"' . checked( ! empty( $s['upi_enabled'] ), true, false ) . '> <strong>' . esc_html__( 'UPI', 'hvacb' ) . '</strong></label><br><span class="description">' . esc_html__( 'The customer pays by UPI from their phone and tells us once they have paid. You check your account and press Money received. Confirm your UPI provider accepts the booking currency before enabling this option.', 'hvacb' ) . '</span></p>';

		echo '<div class="hvacb-indent"><p><label><strong>' . esc_html__( 'Your UPI ID', 'hvacb' ) . '</strong><br><input type="text" class="regular-text" name="upi_id" value="' . esc_attr( $s['upi_id'] ) . '" placeholder="yourshop@okbank" autocomplete="off"></label></p>';
		echo '<p><label><strong>' . esc_html__( 'Name shown to the customer', 'hvacb' ) . '</strong><br><input type="text" class="regular-text" name="payee_name" value="' . esc_attr( $s['payee_name'] ) . '" placeholder="' . esc_attr( PaymentSettings::payee( $s ) ) . '"></label><br><span class="description">' . esc_html__( 'Leave empty to use your business name.', 'hvacb' ) . '</span></p>';
		$qr_id = (int) ( $s['upi_qr_attachment_id'] ?? 0 );
		$qr_src = $qr_id ? wp_get_attachment_image_url( $qr_id, 'medium' ) : '';
		echo '<p><label><strong>' . esc_html__( 'UPI payment phone (optional)', 'hvacb' ) . '</strong><br><input name="upi_phone" type="tel" class="regular-text" maxlength="20" value="' . esc_attr( (string) $s['upi_phone'] ) . '" placeholder="+91 ..."></label></p>';
		echo '<p><strong>' . esc_html__( 'UPI QR code (optional)', 'hvacb' ) . '</strong><br><img id="hvacb-upi-qr-preview"' . ( $qr_src ? ' src="' . esc_url( $qr_src ) . '"' : ' hidden' ) . ' alt="' . esc_attr__( 'Saved UPI QR code', 'hvacb' ) . '" style="max-width:150px;max-height:150px;margin:8px 0;object-fit:contain">';
		echo '<input type="hidden" id="hvacb-upi-qr-id" name="upi_qr_attachment_id" value="' . $qr_id . '">';
		echo '<button type="button" class="button" id="hvacb-pick-upi-qr">' . esc_html__( 'Choose QR from Media Library', 'hvacb' ) . '</button> ';
		echo '<button type="button" class="button" id="hvacb-remove-upi-qr">' . esc_html__( 'Remove QR', 'hvacb' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Shown only after a booking reference is created, so each payment can be matched to its booking.', 'hvacb' ) . '</p></div>';


		echo '<p><label><input type="checkbox" name="bank_enabled" value="1"' . checked( ! empty( $s['bank_enabled'] ), true, false ) . '> <strong>' . esc_html__( 'Bank transfer', 'hvacb' ) . '</strong></label><br><span class="description">' . esc_html__( 'The customer transfers the money to your bank account and tells us once they have paid. You check your account and press Money received.', 'hvacb' ) . '</span></p>';
		echo '<div class="hvacb-indent"><p><label><strong>' . esc_html__( 'Your bank details', 'hvacb' ) . '</strong><br><textarea name="bank_details" rows="5" class="large-text" maxlength="1000" placeholder="' . esc_attr__( "Account name\nBank and branch\nAccount number\nIFSC", 'hvacb' ) . '">' . esc_textarea( $s['bank_details'] ) . '</textarea></label><br><span class="description">' . esc_html__( 'Shown to the customer after they book. Bank transfer stays off until you enter details.', 'hvacb' ) . '</span></p></div>';

		self::render_online_section();

		echo '<hr><h2>' . esc_html__( 'Partial payments', 'hvacb' ) . '</h2>';
		echo '<p><label><input type="checkbox" name="partial_enabled" value="1"' . checked( ! empty( $s['partial_enabled'] ), true, false ) . '> <strong>' . esc_html__( 'Allow customers to pay an advance', 'hvacb' ) . '</strong></label></p>';
		echo '<p class="description">' . esc_html__( 'One advance rule for eligible manual UPI and bank transfer bookings. Online gateway advance collection is not available in the booking form. Disabled by default.', 'hvacb' ) . '</p>';
		echo '<div class="hvacb-indent">';
		echo '<p><label><strong>' . esc_html__( 'Calculate advance as', 'hvacb' ) . '</strong><br><select name="partial_type">';
		echo '<option value="percent"' . selected( $s['partial_type'], 'percent', false ) . '>' . esc_html__( 'Percentage of total', 'hvacb' ) . '</option>';
		echo '<option value="fixed"' . selected( $s['partial_type'], 'fixed', false ) . '>' . esc_html__( 'Fixed amount in store currency', 'hvacb' ) . '</option></select></label></p>';
		echo '<p><label><strong>' . esc_html__( 'Advance value', 'hvacb' ) . '</strong><br><input type="number" name="partial_value" min="0.01" step="0.01" max="100000000" class="small-text" value="' . esc_attr( (string) $s['partial_value'] ) . '"> '
			. esc_html__( 'percentage or currency amount, as selected above', 'hvacb' ) . '</label></p>';
		echo '<p><label><strong>' . esc_html__( 'Minimum advance (store currency)', 'hvacb' ) . '</strong><br><input type="number" name="partial_minimum" min="0" step="0.01" class="small-text" value="' . esc_attr( (string) $s['partial_minimum'] ) . '"></label></p>';
		echo '<p><label><input type="checkbox" name="partial_editable" value="1"' . checked( ! empty( $s['partial_editable'] ), true, false ) . '> ' . esc_html__( 'Let the customer increase/change the advance (subject to the minimum)', 'hvacb' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'The advance is calculated from the final tax-inclusive order amount, after discounts. If the minimum is not below the total, only full payment is offered.', 'hvacb' ) . '</p>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Gateway note: The store records partially paid orders correctly, and your team can record an advance against one. What it cannot do is collect a part amount through Stripe, PayPal or Razorpay: its payment page for an existing order charges that order’s full total. Advances therefore stay on UPI, bank transfer and pay-at-visit, and a booking screen will never present a full-price gateway checkout as a deposit.', 'hvacb' ) . '</p>';
		echo '<h2>' . esc_html__( 'Unpaid reservation expiry', 'hvacb' ) . '</h2>';
		echo '<p><label><strong>' . esc_html__( 'Release an unpaid UPI or bank reservation after', 'hvacb' ) . '</strong> <input type="number" min="0" max="10080" class="small-text" name="hold_minutes" value="' . (int) $s['hold_minutes'] . '"> ' . esc_html__( 'minutes', 'hvacb' ) . '</label><br><span class="description">' . esc_html__( 'This manages an unpaid reservation, not payment approval. If no money is recorded or reported by the deadline, the booking is cancelled and its slot freed. Use 0 to disable expiry. Payment reports awaiting review or already accepted by staff are never expired automatically.', 'hvacb' ) . '</span></p>';

		echo '<h2>' . esc_html__( 'Customer-reported payment handling', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The store is the only payment ledger. A customer selecting I have paid does not establish receipt. The following modes control how that report is handled.', 'hvacb' ) . '</p>';
		$labels = array(
			'automatic' => __( 'Automatic — use verified provider settlement; otherwise queue for review', 'hvacb' ),
			'one_tap' => __( 'One-tap — Owner/Manager attests money received via secure email', 'hvacb' ),
			'timed' => __( 'Time-based — alert if an unverified report is still pending', 'hvacb' ),
			'manual' => __( 'Manual — review from Booking or Payments to Check', 'hvacb' ),
		);
		echo '<p><label><strong>' . esc_html__( 'Payment report policy', 'hvacb' ) . '</strong><br><select name="payment_report_policy">';
		foreach ( $labels as $value => $label ) { echo '<option value="' . esc_attr( $value ) . '"' . selected( $s['payment_report_policy'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>' . esc_html__( 'Timed review alert after (hours)', 'hvacb' ) . ' <input type="number" min="1" max="168" name="payment_review_delay_hours" value="' . (int) $s['payment_review_delay_hours'] . '"></label></p>';
		echo '<p class="description">' . esc_html__( 'Automatic never marks a manual UPI or bank claim paid. One-tap requires an authorized person to verify receipt. Timed creates an attention alert, never a payment transaction.', 'hvacb' ) . '</p>';

		echo '<hr><h2>' . esc_html__( 'Collect the remaining balance', 'hvacb' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'After a service is completed, optionally ask an authorized owner, manager or assigned team member to confirm cash received without logging in. Confirming cash is always a human attestation; time alone never records money.', 'hvacb' ) . '</p>';
		$final_modes = array(
			'automatic' => __( 'Automatic — send no-login cash confirmation when a balance is due', 'hvacb' ),
			'one_tap' => __( 'One-tap — request a no-login cash confirmation on completion', 'hvacb' ),
			'timed' => __( 'Timed — request confirmation after a delay', 'hvacb' ),
			'manual' => __( 'Manual — no automatic cash confirmation email', 'hvacb' ),
		);
		echo '<p><label><strong>' . esc_html__( 'Final-payment workflow', 'hvacb' ) . '</strong><br><select name="final_payment_policy">';
		foreach ( $final_modes as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $s['final_payment_policy'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>' . esc_html__( 'Timed confirmation delay (minutes)', 'hvacb' ) . ' <input type="number" min="1" max="1440" name="final_payment_delay_minutes" value="' . (int) $s['final_payment_delay_minutes'] . '"></label></p>';
		echo '<p><label><input type="checkbox" name="assigned_staff_cash_links" value="1" ' . checked( ! empty( $s['assigned_staff_cash_links'] ), true, false ) . '> <strong>' . esc_html__( 'Allow assigned team members to confirm cash without signing in', 'hvacb' ) . '</strong></label></p>';
		echo '<p class="description">' . esc_html__( 'Off by default. When enabled, the secure cash-only link is sent to the active team member assigned to that booking. They cannot approve UPI/bank transfers, record payments for other bookings, or access the finance dashboard. If no eligible team member is assigned, the owner or manager is notified.', 'hvacb' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'This first stage covers safe cash confirmation. Customer balance-payment checkout is pending verification against the order. Existing balance-due email reminders remain separate.', 'hvacb' ) . '</p>';

		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'hvacb' ) . '</button></p></form></div>';

		echo '</div>';
	}

	/**
	 * Read-only provider readiness, straight from FluentCart.
	 *
	 * Nothing here is editable: credentials and webhooks belong to FluentCart,
	 * and duplicating them would create a second place to get them wrong. The
	 * reasons come from NativeGatewayAvailability, which fails closed, so an
	 * unknown state reads as "not ready" rather than silently as available.
	 */
	private static function render_provider_card(): void {
		$online = NativeGatewayAvailability::all();
		$mode   = NativeGatewayAvailability::mode();
		$any    = NativeGatewayAvailability::any_ready();

		echo '<div class="hvacb-card"><h2>' . esc_html__( 'Online payment providers', 'hvacb' ) . '</h2>';
		echo '<p>' . esc_html__( 'Stripe, PayPal and Razorpay are configured in your store payment settings, which hold the keys and receive the confirmations. HVACB only reads their status: there is no second place here to enter payment credentials.', 'hvacb' ) . '</p>';

		if ( 'test' === $mode ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The store is in test mode, so no real money can move. Orders and payments made now are test records.', 'hvacb' ) . '</p></div>';
		} elseif ( 'unknown' === $mode ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The store’s payment mode could not be read, so online payment stays unavailable.', 'hvacb' ) . '</p></div>';
		}

		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Provider', 'hvacb' ) . '</th><th>' . esc_html__( 'Status', 'hvacb' ) . '</th></tr></thead><tbody>';
		foreach ( $online as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['title'] ) . '</td><td>';
			if ( ! empty( $row['ready'] ) ) {
				echo '<strong>' . esc_html__( 'Ready', 'hvacb' ) . '</strong>';
			} else {
				echo esc_html__( 'Not ready', 'hvacb' ) . ' — ' . esc_html( NativeGatewayAvailability::explain( (string) $row['reason'] ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		if ( ! $any ) {
			echo '<p class="description">' . esc_html__( 'While no provider is ready, the booking form shows only your manual payment methods. Nothing is broken: customers are simply not offered an option that could not have worked.', 'hvacb' ) . '</p>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/settings/payments' ) ) . '">' . esc_html__( 'Configure payment providers', 'hvacb' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * The one online-payment switch, inside the settings form.
	 *
	 * Only full payment is offered. Advance and balance are refused in code by
	 * OnlinePaymentFlags, so there is deliberately no control for them here: a
	 * disabled checkbox would imply they are coming on this screen, when they
	 * depend on a FluentCart change.
	 */
	private static function render_online_section(): void {
		$flags = OnlinePaymentFlags::all();
		$on    = ! empty( $flags[ OnlinePaymentFlags::FULL ] );
		$ready = NativeGatewayAvailability::any_ready();

		echo '<hr><h2>' . esc_html__( 'Online payments', 'hvacb' ) . '</h2>';
		echo '<p><label><input type="checkbox" name="' . esc_attr( OnlinePaymentFlags::FULL ) . '" value="1"' . checked( $on, true, false ) . '> <strong>' . esc_html__( 'Let customers pay the full amount online while booking', 'hvacb' ) . '</strong></label></p>';
		echo '<p class="description">' . esc_html__( 'Off by default. Enabling a provider in payment settings does not by itself offer online payment to customers; this is the switch that does. The option appears in the booking form only while a provider is ready and the order is fully unpaid.', 'hvacb' ) . '</p>';
		$hold = \HVACB\Payments\OnlineHold::minutes( PaymentSettings::get() );
		echo '<p><label><strong>' . esc_html__( 'Hold the time while a customer pays online for', 'hvacb' ) . '</strong> <input type="number" min="' . (int) \HVACB\Payments\OnlineHold::MIN_MINUTES . '" max="' . (int) \HVACB\Payments\OnlineHold::MAX_MINUTES . '" class="small-text" name="online_hold_minutes" value="' . (int) $hold . '"> ' . esc_html__( 'minutes', 'hvacb' ) . '</label><br><span class="description">' . esc_html__( 'A customer who chooses to pay online is taken straight to the payment page, and the booking only exists once the payment is confirmed. Until then the time is held for them. If they do not pay in this time, the hold is released and nothing is emailed or shown to your team. A payment that has already started is never cut off. Between 5 and 60 minutes.', 'hvacb' ) . '</span></p>';
		if ( $on && ! $ready ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This is switched on, but no provider is ready, so customers are not being offered online payment yet.', 'hvacb' ) . '</p></div>';
		}
		echo '<p class="description"><strong>' . esc_html__( 'Paying an advance or a balance online is not available.', 'hvacb' ) . '</strong> ' . esc_html__( 'The store’s payment page for an existing order can only charge that order’s full total, so collecting a part amount there would overcharge the customer. Advances and balances continue to work through UPI, bank transfer and your team, which are unaffected.', 'hvacb' ) . '</p>';
	}
}
