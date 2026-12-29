<?php
namespace HVACB\Account;

use HVACB\Booking\BookingRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Where a customer opens the receipt for a booking: the store's own receipt page.
 *
 * FluentCart is the source of truth for invoices and billing, so we only point at its receipt.
 * The link carries the order's private code (the same link the store emails), so it is handed
 * only to the customer whose own booking this is, which the account has already proved.
 */
final class Receipts {

	/** The receipt link for a booking row, or '' when it has no store order yet. */
	public static function url( array $booking ): string {
		if ( ! class_exists( '\FluentCart\App\Models\Order' ) || (int) ( $booking['id'] ?? 0 ) < 1 ) {
			return '';
		}
		$link = ( new BookingRepository() )->order_link( (int) $booking['id'] );
		if ( ! $link || ! in_array( (string) $link['state'], array( 'created', 'ready' ), true ) || (int) ( $link['order_id'] ?? 0 ) < 1 ) {
			return '';
		}
		$order = \FluentCart\App\Models\Order::query()->find( (int) $link['order_id'] );
		if ( ! $order || '' === (string) $order->uuid ) {
			return '';
		}
		return self::build( home_url(), (string) $order->uuid );
	}

	/** The store's receipt address for an order code. */
	public static function build( string $home, string $uuid ): string {
		return add_query_arg( array( 'fluent-cart' => 'receipt', 'order_hash' => $uuid ), $home );
	}
}
