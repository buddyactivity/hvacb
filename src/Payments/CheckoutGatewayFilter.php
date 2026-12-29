<?php
namespace HVACB\Payments;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Keeps FluentCart's payment page to online providers when it is paying for a
 * booking.
 *
 * A booking's customer has already chosen how to pay on the booking form. If they
 * chose "Pay online", the payment page they land on must offer only the online
 * providers; showing Bank Transfer, UPI and Cash there as well asks the same
 * question twice and invites the one choice that would leave the booking unpaid.
 * Manual methods keep working exactly as before on the booking form itself.
 *
 * This only trims what is LISTED. It runs while FluentCart renders its payment
 * methods, for carts that belong to a booking order and nothing else, so an
 * ordinary shop checkout is untouched. FluentCart then preselects the first
 * method it is given, so a single remaining provider arrives already chosen.
 *
 * Shared hosting: for a cart with no order it returns on the first line, with no
 * query; for a booking cart it is one indexed lookup per page render.
 */
final class CheckoutGatewayFilter {

	const HOOK = 'fluent_cart/checkout_active_payment_methods';

	/** @var callable|null Test seam: fn(int $order_id): bool whether the order belongs to a booking. */
	public static $is_booking_order = null;

	/** @var callable|null Test seam: fn(): string[] ready online provider slugs. */
	public static $ready = null;

	public static function register(): void {
		add_filter( self::HOOK, array( __CLASS__, 'filter' ), 20, 2 );
	}

	/**
	 * @param mixed $methods FluentCart gateway objects, in display order.
	 * @param mixed $context array{cart: object}
	 * @return mixed
	 */
	public static function filter( $methods, $context = array() ) {
		if ( ! is_array( $methods ) || ! $methods ) {
			return $methods;
		}
		$cart     = is_array( $context ) ? ( $context['cart'] ?? null ) : null;
		$order_id = is_object( $cart ) ? (int) ( $cart->order_id ?? 0 ) : 0;
		if ( $order_id < 1 || ! self::booking_order( $order_id ) ) {
			return $methods; // an ordinary shop cart
		}

		$ready = self::ready();
		$kept  = array();
		foreach ( $methods as $key => $method ) {
			$route = is_object( $method ) && method_exists( $method, 'getMeta' ) ? (string) $method->getMeta( 'route' ) : '';
			if ( '' !== $route && in_array( $route, $ready, true ) ) {
				$kept[ $key ] = $method;
			}
		}
		// Reindexed so the first remaining provider is the one FluentCart preselects.
		return array_values( $kept );
	}

	private static function booking_order( int $order_id ): bool {
		if ( is_callable( self::$is_booking_order ) ) {
			return (bool) call_user_func( self::$is_booking_order, $order_id );
		}
		try {
			return (bool) ( new \HVACB\Commerce\OrderLinkStore() )->by_order_id( $order_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function ready(): array {
		if ( is_callable( self::$ready ) ) {
			return (array) call_user_func( self::$ready );
		}
		return NativeGatewayAvailability::ready_slugs();
	}
}
