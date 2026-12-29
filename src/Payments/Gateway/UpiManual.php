<?php
namespace HVACB\Payments\Gateway;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Cart;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Services\DateTime\DateTime;
use FluentCart\App\Services\Payments\PaymentInstance;
use HVACB\Payments\PaymentSettings;

defined( 'ABSPATH' ) || exit;

/**
 * UPI, paid by the customer outside the site, confirmed by the business. It behaves like FluentCart's own
 * "Cash" method: the order is placed unpaid, and staff mark the payment received on the order.
 * The UPI ID and payee name are kept in HVACB > Payments so there is one place to change them.
 */
class UpiManual extends AbstractPaymentGateway {

	public array $supportedFeatures = array( 'payment', 'offline', 'multi_currency' );

	public function __construct() {
		parent::__construct( new UpiManualSettings() );
	}

	public function meta(): array {
		$icon = HVACB_URL . 'assets/images/upi.svg';
		return array(
			'title'       => __( 'UPI', 'hvacb' ),
			'route'       => 'upi_manual',
			'slug'        => 'upi_manual',
			'label'       => 'UPI',
			'admin_title' => 'UPI',
			'description' => esc_html__( 'Customers pay by UPI and your team confirms the payment.', 'hvacb' ),
			'logo'        => $icon,
			'icon'        => $icon,
			'brand_color' => '#1d4ed8',
			'upcoming'    => false,
			'status'      => 'yes' === $this->settings->get( 'is_active' ),
		);
	}

	/** Shows the business's UPI ID at checkout unless the owner wrote their own instructions in FluentCart. */
	public function getMeta( $key = '' ) {
		$meta = parent::getMeta( '' );
		if ( empty( $meta['instructions'] ) ) {
			$s = PaymentSettings::get();
			if ( '' !== $s['upi_id'] ) {
				$meta['instructions'] = '<p>' . esc_html( sprintf( /* translators: 1: UPI ID, 2: payee */ __( 'Pay by UPI to %1$s (%2$s). Your order payment is confirmed only after the business verifies receipt.', 'hvacb' ), $s['upi_id'], PaymentSettings::payee( $s ) ) ) . '</p>';
			}
		}
		if ( '' === $key ) {
			return $meta;
		}
		return $meta[ $key ] ?? '';
	}

	public function makePaymentFromPaymentInstance( PaymentInstance $paymentInstance ) {
		$this->maybeConvertToManualSubscription( $paymentInstance );
		try {
			$order = $paymentInstance->order;
			if ( ! $order || ! $order->id ) {
				throw new \Exception( esc_html__( 'Order not found!', 'hvacb' ) );
			}
			if ( (int) $order->total_amount > 0 && ! $this->isEnabled() ) {
				throw new \Exception( esc_html__( 'UPI payment is not activated', 'hvacb' ) );
			}
			$order->payment_method_title = $this->getMeta( 'title' );
			$order->save();

			if ( ! $paymentInstance->order->customer ) {
				$paymentInstance->order->customer = $paymentInstance->order->customer()->first();
			}
			$paymentInstance->order->load( array( 'customer', 'shipping_address', 'billing_address' ) );

			if ( Status::ORDER_TYPE_RENEWAL !== $order->type ) {
				do_action( 'fluent_cart/order_placed_offline', array(
					'order'       => $paymentInstance->order,
					'customer'    => $paymentInstance->order->customer ?? array(),
					'transaction' => $paymentInstance->transaction ?? array(),
				) );
			}

			$cart = Cart::query()->where( 'order_id', $order->id )->where( 'stage', '!=', 'completed' )->first();
			if ( $cart ) {
				$cart->stage        = 'completed';
				$cart->completed_at = DateTime::now()->format( 'Y-m-d H:i:s' );
				$cart->save();
			}

			return array(
				'status'      => 'success',
				'message'     => __( 'Order has been placed successfully', 'hvacb' ),
				'redirect_to' => $paymentInstance->transaction->getSuccessUrl(),
			);
		} catch ( \Exception $e ) {
			return array( 'status' => 'failed', 'message' => $e->getMessage() );
		}
	}

	/*
	 * Do NOT activate subscriptions from a generic payment_paid event. Native
	 * FluentCart 2.2.0 StatusHelper::syncOrderStatuses() calls its guarded
	 * maybeActivateManualSubscription() when a subscription PARENT order is fully
	 * paid. This calculates trial and next-billing dates, uses the official
	 * SubscriptionService and emits SubscriptionActivated only on a transition.
	 * Renewals are handled separately by the native renewal-paid workflow.
	 * A second UPI handler that blindly writes status=active could resurrect a
	 * canceled/paused/completed subscription or bypass its billing schedule.
	 */

	public function fields() {
		$url = admin_url( 'admin.php?page=hvacb-payments' );
		return array(
			'upi_description' => array(
				'value' => wp_kses(
					'<div class="pt-4"><p>' . esc_html__( 'Customers pay by UPI outside the site. Your team then marks the payment received on the order.', 'hvacb' ) . '</p>'
					. '<p>' . sprintf( /* translators: %s: link */ esc_html__( 'Your UPI ID and payee name are set in %s.', 'hvacb' ), '<a href="' . esc_url( $url ) . '">HVACB &gt; Payments</a>' ) . '</p></div>',
					array( 'p' => array(), 'div' => array( 'class' => true ), 'a' => array( 'href' => true ) )
				),
				'label' => __( 'About UPI', 'hvacb' ),
				'type'  => 'html_attr',
			),
		);
	}

	public static function validateSettings( $data ): array {
		return array( 'status' => 'success', 'message' => __( 'Settings saved successfully', 'hvacb' ) );
	}

	public function isCurrencySupported(): bool {
		// Owner-controlled manual gateway: do not hard-code store-currency eligibility.
		// The payee/provider decides which currency transfers it can settle.
		return true;
	}

	public function webHookPaymentMethodName() {
		return $this->getMeta( 'route' );
	}

	public function handleIPN() {
		// Nothing arrives from outside: payments are confirmed by the business.
	}

	public function getOrderInfo( array $data ) {
		wp_send_json( array( 'status' => 'success', 'message' => __( 'Order info retrieved!', 'hvacb' ), 'data' => array() ), 200 );
	}
}
