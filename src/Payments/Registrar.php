<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/** Adds the UPI payment method to FluentCart > Settings > Payment Methods. Nothing happens if FluentCart is absent. */
final class Registrar {
	const SLUG = 'upi_manual';

	public static function register(): void {
		add_action( 'fluent_cart/register_payment_methods', array( __CLASS__, 'add' ) );
	}

	/** @param array $data ['gatewayManager' => GatewayManager] */
	public static function add( $data ): void {
		$manager = is_array( $data ) ? ( $data['gatewayManager'] ?? null ) : null;
		if ( ! $manager || ! class_exists( '\FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway' ) ) {
			return;
		}
		$manager->register( self::SLUG, new Gateway\UpiManual() );
	}
}
