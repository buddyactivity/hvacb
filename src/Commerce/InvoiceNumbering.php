<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Makes FluentCart number every order at creation (approved G1 decision 3). */
final class InvoiceNumbering {
	public static function register() {
		add_filter( 'fluent_cart/create_receipt_number_on_order_create', '__return_true' );
	}
}
