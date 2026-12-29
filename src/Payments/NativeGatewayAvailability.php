<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only readiness of FluentCart's AUTOMATED online gateways.
 *
 * Companion to GatewayAvailability, which answers the different question of
 * whether the manual booking order path can run at all. Nothing here enables,
 * configures or writes to a gateway: the owner does that in FluentCart, and
 * HVACB never stores provider credentials.
 *
 * Why this cannot simply call GatewayManager::enabled(): that helper treats a
 * gateway without an isEnabled() method as enabled, and FluentCart's
 * GlobalPaymentHandler registers Stripe and PayPal whether or not the owner
 * ever configured them. Registered is not chargeable, so every condition below
 * must hold and any error or unknown answers "not available".
 *
 * Conditions, all required:
 *   1. the gateway is registered with FluentCart;
 *   2. its own isEnabled() says yes (is_active=yes in fct_meta);
 *   3. it is not flagged upcoming;
 *   4. it supports the store's currency;
 *   5. credentials exist for the store's CURRENT mode;
 *   6. a webhook secret exists for that mode.
 *
 * Condition 6 matters more than it looks. The installed Razorpay addon's
 * validateSettings() requires the API key and secret but never the webhook
 * secret, so a gateway can save as active with no way to verify the callback
 * that confirms payment. Since webhook confirmation is what drives payment
 * logging, booking acceptance and loyalty grants, an active gateway without it
 * could take money that is never confirmed server-side. Treat it as not ready.
 *
 * There is no per-gateway test/live switch to reconcile: the Razorpay addon's
 * getMode() returns FluentCart's store order_mode, so the store mode is the
 * mode. mode() reports it so the owner panel can show which keys are in use.
 *
 * Adding Stripe or PayPal needs no change here: they are already in ONLINE and
 * are inspected by the same six conditions, so configuring one in FluentCart is
 * all that makes it appear.
 */
final class NativeGatewayAvailability {

	/** Automated providers HVACB knows about, in display order. */
	const ONLINE = array( 'razorpay', 'stripe', 'paypal' );

	/** Manual/offline collection: never an automated online option. */
	const MANUAL = array( 'offline_payment', 'upi_manual', 'cod' );

	/**
	 * Per-request memo of inspect() results, keyed by slug.
	 *
	 * Readiness is read on every storefront page load (PaymentChoice's client
	 * config) and again when a booking is submitted. Each inspection builds a
	 * settings object and, through getApiKeys(), decrypts the stored secret —
	 * so without this a shared-hosting page view paid for three decryptions it
	 * did not need, twice over.
	 *
	 * Deliberately per-request and NOT a transient: a gateway the owner has
	 * just disabled, or whose keys they have just cleared, must stop being
	 * offered on the very next request rather than up to a cache lifetime
	 * later. Within a single request the answer cannot change.
	 *
	 * @var array<string,array>
	 */
	private static $memo = array();

	/** @var string|null */
	private static $mode_memo = null;


	/**
	 * True when at least one automated gateway can take a payment right now.
	 *
	 * Stops at the first ready provider rather than inspecting them all: the
	 * booking form only needs to know whether to show one option, not which
	 * providers exist. With Razorpay ready and listed first, the common case
	 * costs one inspection instead of three.
	 */
	public static function any_ready(): bool {
		foreach ( self::ONLINE as $slug ) {
			if ( ! empty( self::inspect( $slug )['ready'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Ready gateway slugs only. */
	public static function ready_slugs(): array {
		$out = array();
		foreach ( self::all() as $slug => $row ) {
			if ( ! empty( $row['ready'] ) ) {
				$out[] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Every known automated gateway with its readiness and, when not ready, why.
	 *
	 * @return array<string,array{ready:bool,installed:bool,title:string,reason:string}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( self::ONLINE as $slug ) {
			$out[ $slug ] = self::inspect( $slug );
		}
		return $out;
	}

	/**
	 * @return array{ready:bool,installed:bool,title:string,reason:string}
	 */
	public static function inspect( string $slug ): array {
		if ( isset( self::$memo[ $slug ] ) ) {
			return self::$memo[ $slug ];
		}
		return self::$memo[ $slug ] = self::examine( $slug );
	}

	/** The uncached inspection. Call inspect(); this is what it memoizes. */
	private static function examine( string $slug ): array {
		$fail = static function ( $reason, $installed = false, $title = '' ) use ( $slug ) {
			return array(
				'ready'     => false,
				'installed' => (bool) $installed,
				'title'     => '' !== $title ? $title : ucfirst( $slug ),
				'reason'    => (string) $reason,
			);
		};

		if ( in_array( $slug, self::MANUAL, true ) ) {
			return $fail( 'not_an_online_gateway' );
		}

		$class = '\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager';
		if ( ! class_exists( $class ) ) {
			return $fail( 'fluentcart_unavailable' );
		}

		try {
			$gateway = $class::getInstance( $slug );
			if ( ! $gateway ) {
				return $fail( 'not_installed' );
			}

			$title = $slug;
			if ( method_exists( $gateway, 'getMeta' ) ) {
				$title = (string) $gateway->getMeta( 'title' );
				if ( '' === $title ) {
					$title = $slug;
				}
			}

			// An addon can be present but withheld from checkout.
			if ( method_exists( $gateway, 'getMeta' ) && $gateway->getMeta( 'upcoming' ) ) {
				return $fail( 'upcoming', true, $title );
			}

			if ( ! method_exists( $gateway, 'isEnabled' ) ) {
				// Cannot be interrogated, so cannot be trusted to be configured.
				return $fail( 'cannot_verify_enabled', true, $title );
			}
			if ( ! $gateway->isEnabled() ) {
				return $fail( 'not_enabled_in_fluentcart', true, $title );
			}

			if ( method_exists( $gateway, 'isCurrencySupported' ) && ! $gateway->isCurrencySupported() ) {
				return $fail( 'currency_unsupported', true, $title );
			}

			$credentials = self::credential_state( $gateway );
			if ( '' !== $credentials ) {
				return $fail( $credentials, true, $title );
			}

			return array(
				'ready'     => true,
				'installed' => true,
				'title'     => $title,
				'reason'    => '',
			);
		} catch ( \Throwable $e ) {
			// Unknown native state must never become an offered payment method.
			return $fail( 'inspection_failed' );
		}
	}

	/**
	 * '' when credentials and a webhook secret are present for the current mode,
	 * otherwise the reason code. A gateway whose settings object cannot be read
	 * is reported as unverifiable rather than assumed to be configured.
	 */
	private static function credential_state( $gateway ): string {
		$settings = isset( $gateway->settings ) ? $gateway->settings : null;
		if ( ! is_object( $settings ) ) {
			return 'cannot_verify_credentials';
		}

		$has = static function ( $value ) {
			return is_string( $value ) ? '' !== trim( $value ) : ! empty( $value );
		};

		// Providers expose their own getters; absence means we cannot confirm.
		if ( method_exists( $settings, 'getApiKeys' ) ) {
			$keys = (array) $settings->getApiKeys();
			if ( ! $has( $keys['api_key'] ?? '' ) || ! $has( $keys['api_secret'] ?? '' ) ) {
				return 'credentials_missing';
			}
		} elseif ( method_exists( $settings, 'getApiKey' ) ) {
			if ( ! $has( $settings->getApiKey( 'current' ) ) ) {
				return 'credentials_missing';
			}
		} else {
			return 'cannot_verify_credentials';
		}

		if ( method_exists( $settings, 'getWebhookSecret' ) ) {
			if ( ! $has( $settings->getWebhookSecret( 'current' ) ) ) {
				return 'webhook_secret_missing';
			}
		} else {
			// No secret to inspect: payment confirmation cannot be verified here.
			return 'cannot_verify_webhook';
		}

		return '';
	}

	/** FluentCart's store mode, which is also every gateway's mode. 'unknown' on failure. */
	public static function mode(): string {
		if ( null !== self::$mode_memo ) {
			return self::$mode_memo;
		}
		$class = '\\FluentCart\\Api\\StoreSettings';
		if ( ! class_exists( $class ) ) {
			return self::$mode_memo = 'unknown';
		}
		try {
			$mode = (string) ( new $class() )->get( 'order_mode' );
			return self::$mode_memo = ( '' !== $mode ? $mode : 'unknown' );
		} catch ( \Throwable $e ) {
			return self::$mode_memo = 'unknown';
		}
	}

	/** Owner-facing sentence for a reason code from inspect(). */
	public static function explain( string $reason ): string {
		$map = array(
			'not_installed'             => __( 'Not installed.', 'hvacb' ),
			'upcoming'                  => __( 'Marked as coming soon by the store.', 'hvacb' ),
			'not_enabled_in_fluentcart' => __( 'Installed but not enabled in payment settings.', 'hvacb' ),
			'currency_unsupported'      => __( 'Does not support the store currency.', 'hvacb' ),
			'credentials_missing'       => __( 'API credentials are missing for the current store mode.', 'hvacb' ),
			'webhook_secret_missing'    => __( 'No webhook secret is set, so payments could not be confirmed.', 'hvacb' ),
			'cannot_verify_webhook'     => __( 'The store does not report a webhook secret for this gateway.', 'hvacb' ),
			'cannot_verify_credentials' => __( 'The store did not report this gateway’s credentials.', 'hvacb' ),
			'cannot_verify_enabled'     => __( 'The store did not report whether this gateway is enabled.', 'hvacb' ),
			'fluentcart_unavailable'    => __( 'The store is unavailable.', 'hvacb' ),
			'inspection_failed'         => __( 'The store could not be asked about this gateway.', 'hvacb' ),
			'not_an_online_gateway'     => __( 'This is a manual collection method, not an online gateway.', 'hvacb' ),
		);
		return $map[ $reason ] ?? '';
	}
}
