<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only FluentCart gateway availability for the existing manual booking flow.
 *
 * FluentCart's admin Create Order API hardcodes offline_payment, so that native
 * gateway must be enabled for every paid booking. Its UPI checkout gateway
 * (upi_manual) is only for separate native store checkout, and does NOT gate
 * the HVACB manual UPI instructions shown after the booking. Merely ticking
 * an HVACB checkbox does not activate a native gateway.
 *
 * Do not advertise Stripe, PayPal, Razorpay, or any other gateway until the
 * booking route actually invokes a supported native checkout/payment handoff.
 */
final class GatewayAvailability {

	public static function enabled(): array {
		$flags = array( 'offline_payment' => false, 'upi_manual' => false );
		$class = '\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager';
		if ( ! class_exists( $class ) ) {
			return $flags;
		}
		try {
			$manager = $class::getInstance();
			foreach ( array_keys( $flags ) as $slug ) {
				$gateway = $manager->get( $slug );
				$flags[ $slug ] = $gateway
					&& method_exists( $gateway, 'isEnabled' )
					&& $gateway->isEnabled()
					&& ( ! method_exists( $gateway, 'isUpcoming' ) || ! $gateway->isUpcoming() );
			}
		} catch ( \Throwable $e ) {
			// Unknown native gateway state must never become an available payment method.
			return array( 'offline_payment' => false, 'upi_manual' => false );
		}
		return $flags;
	}
}
