<?php
namespace HVACB\Payments\Gateway;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;

defined( 'ABSPATH' ) || exit;

/** Stored by FluentCart in its own settings table under this key, like every other payment method. */
class UpiManualSettings extends BaseGatewaySettings {

	public $settings;
	public $methodHandler = 'fluent_cart_payment_settings_upi_manual';

	public static function getDefaults(): array {
		return array(
			'is_active'    => 'no',
			'payment_mode' => 'live',
		);
	}

	public function isActive(): bool {
		return 'yes' === ( $this->settings['is_active'] ?? 'no' );
	}

	public function getMode() {
		return ( new StoreSettings() )->get( 'order_mode' );
	}

	public function getPublicKey() {
		return '';
	}

	public function getApiKey() {
		return '';
	}

	public function get( $key = '' ) {
		if ( '' !== $key ) {
			return $this->settings[ $key ] ?? null;
		}
		return $this->settings;
	}
}
