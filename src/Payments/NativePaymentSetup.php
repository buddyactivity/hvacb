<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Explicit owner-save provisioning for the manual booking order path.
 *
 * This calls the INSTALLED FluentCart gateway's native updateSettings() API,
 * which persists to fct_meta, not wp_options. Never touch other gateways or
 * disable Cash/offline here: it may also be used by the normal shop checkout.
 */
final class NativePaymentSetup {

	/** @return true|\WP_Error */
	public static function ensure_booking_gateway( array $settings ) {
		if ( empty( $settings['pay_at_visit_enabled'] ) &&
			empty( $settings['upi_enabled'] ) &&
			empty( $settings['bank_enabled'] ) ) {
			return true; // all booking methods off: do not affect the wider store
		}
		$class = '\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager';
		if ( ! class_exists( $class ) ) {
			return new \WP_Error( 'native_gateway_missing', __( 'The store is unavailable. Booking payment setup was saved, but is not ready.', 'hvacb' ) );
		}
		try {
			$gateway = $class::getInstance( 'offline_payment' );
			if ( ! $gateway || ! method_exists( $gateway, 'updateSettings' ) ) {
				return new \WP_Error( 'native_gateway_missing', __( 'Cash/offline payment is not registered.', 'hvacb' ) );
			}
			if ( $gateway->isEnabled() ) {
				return true; // already configured — do not overwrite native settings
			}
			$existing = (array) $gateway->settings->get();
			$existing['is_active'] = 'yes';
			$result = $gateway->updateSettings( $existing );
			if ( ! is_array( $result ) || 'yes' !== (string) ( $result['is_active'] ?? '' ) ) {
				return new \WP_Error( 'native_gateway_enable_failed', __( 'The store did not confirm the Cash/offline setup.', 'hvacb' ) );
			}
			return true;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'native_gateway_enable_failed', __( 'The store could not enable the booking payment method.', 'hvacb' ) );
		}
	}
}
