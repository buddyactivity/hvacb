<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Immutable, validated input for creating one FluentCart order from one booking.
 * Never carries client-supplied prices: lines are variation ids and quantities,
 * prices come from the FluentCart catalogue. Only HVACB-owned reductions
 * (points, plan cover, reward codes) are passed, in minor units.
 */
final class OrderRequest {
	/** @var int */ public $booking_id;
	/** @var string */ public $request_key;
	/** @var array */ public $customer;
	/** @var array<int,array{variation_id:int,quantity:int,free:bool}> */ public $lines;
	/** @var int */ public $discount_minor;
	/** Plan cover already taken off the lines themselves (covered units are priced down); not part of discount_minor. */
	/** @var int */ public $priced_cover_minor = 0;
	/** @var string */ public $note;
	/** @var int */ public $actor_user_id;
	/** @var int */ public $subscription_variation_id;
	/** @var string */ public $manual_method;
	/** Approved and database-verified quote source, never a browser-supplied amount. */ public $approved_quote_id = 0;

	private function __construct() {}

	/**
	 * @param array $in booking_id, request_key, customer{email,name,phone,address{...}}, lines[], discount_minor, note, actor_user_id
	 * @throws OrderException
	 */
	public static function from_array( array $in ) {
		$r = new self();
		$r->booking_id = (int) ( $in['booking_id'] ?? 0 );
		$r->request_key = trim( (string) ( $in['request_key'] ?? '' ) );
		if ( $r->booking_id < 1 || '' === $r->request_key ) {
			throw new OrderException( 'invalid_request', 'Booking and request key are required.' );
		}
		foreach ( array( 'price', 'prices', 'total', 'tax', 'unit_price' ) as $forbidden ) {
			if ( array_key_exists( $forbidden, $in ) ) {
				throw new OrderException( 'client_price_rejected', 'Prices are never accepted from the caller.' );
			}
		}
		$c = (array) ( $in['customer'] ?? array() );
		$email = strtolower( trim( (string) ( $c['email'] ?? '' ) ) );
		if ( '' === $email || false === strpos( $email, '@' ) ) {
			throw new OrderException( 'invalid_customer', 'A customer email is required.' );
		}
		$a = (array) ( $c['address'] ?? array() );
		$bill = (array) ( $c['billing_address'] ?? array() );
		$clean = static function ( array $source ): array {
			return array(
				'line1' => mb_substr( sanitize_text_field( (string) ( $source['line1'] ?? '' ) ), 0, 190 ),
				'line2' => mb_substr( sanitize_text_field( (string) ( $source['line2'] ?? '' ) ), 0, 190 ),
				'city' => mb_substr( sanitize_text_field( (string) ( $source['city'] ?? '' ) ), 0, 100 ),
				'state' => mb_substr( sanitize_text_field( (string) ( $source['state'] ?? '' ) ), 0, 100 ),
				'postcode' => mb_substr( sanitize_text_field( (string) ( $source['postcode'] ?? '' ) ), 0, 30 ),
				'country' => strtoupper( mb_substr( sanitize_text_field( (string) ( $source['country'] ?? '' ) ), 0, 2 ) ),
			);
		};
		$r->customer = array(
			'email'   => $email,
			'name'    => trim( (string) ( $c['name'] ?? '' ) ),
			'phone'   => trim( (string) ( $c['phone'] ?? '' ) ),
			'service_location' => 'customer' === (string) ( $c['service_location'] ?? '' ) ? 'customer' : 'business',
			'address' => $clean( $a ),
			'billing_address' => $clean( $bill ),
			'billing_same_as_service' => ! empty( $c['billing_same_as_service'] ) && 'customer' === (string) ( $c['service_location'] ?? '' ),
		);
		$lines = array();
		foreach ( (array) ( $in['lines'] ?? array() ) as $l ) {
			$vid = (int) ( $l['variation_id'] ?? 0 );
			$qty = (int) ( $l['quantity'] ?? 0 );
			if ( $vid < 1 || $qty < 1 || $qty > 999 ) {
				throw new OrderException( 'invalid_line', 'Each line needs a variation and a quantity of 1 to 999.' );
			}
			$lines[] = array(
				'variation_id' => $vid, 'quantity' => $qty, 'free' => ! empty( $l['free'] ),
				'complimentary' => ! empty( $l['complimentary'] ),
				'covered_unit_minor' => isset( $l['covered_unit_minor'] ) ? max( 0, (int) $l['covered_unit_minor'] ) : null,
			);
		}
		if ( ! $lines ) {
			throw new OrderException( 'no_lines', 'An order needs at least one line.' );
		}
		$r->lines = $lines;
		$r->discount_minor = (int) ( $in['discount_minor'] ?? 0 );
		$r->priced_cover_minor = max( 0, (int) ( $in['priced_cover_minor'] ?? 0 ) );
		if ( $r->discount_minor < 0 ) {
			throw new OrderException( 'invalid_discount', 'Discount cannot be negative.' );
		}
		// A zero-decimal currency (for example yen) takes whole units only; FluentCart refuses anything else.
		// Rounded down, so a customer is never given more than they earned.
		if ( function_exists( 'get_option' ) && class_exists( '\\HVACB\\Support\\Currency' ) ) {
			$r->discount_minor = \HVACB\Support\Currency::fit_discount( $r->discount_minor );
		}
		$r->note = trim( (string) ( $in['note'] ?? '' ) );
		$r->actor_user_id = (int) ( $in['actor_user_id'] ?? 0 );
		$r->approved_quote_id = max( 0, (int) ( $in['approved_quote_id'] ?? 0 ) );
		$r->subscription_variation_id = max( 0, (int) ( $in['subscription_variation_id'] ?? 0 ) );
		$choice = (string) ( $in['manual_method'] ?? '' );
		$r->manual_method = in_array( $choice, array( 'upi', 'bank', 'pay_at_visit' ), true ) ? $choice : '';
		if ( $r->subscription_variation_id && ( 1 !== count( $lines ) || (int) $lines[0]['quantity'] !== 1
			|| (int) $lines[0]['variation_id'] !== $r->subscription_variation_id ) ) {
			throw new OrderException( 'subscription_cart_limit', 'Only one recurring variation can be purchased per subscription order.' );
		}
		return $r;
	}

	public function request_key_hash() {
		return hash( 'sha256', $this->booking_id . '|' . $this->request_key );
	}

	/** Same request key with a different payload must be refused, not replayed. */
	public function payload_hash() {
		$lines = $this->lines;
		usort( $lines, function ( $x, $y ) {
			return array( $x['variation_id'], (int) $x['free'] ) <=> array( $y['variation_id'], (int) $y['free'] );
		} );
		return hash( 'sha256', wp_json_encode_safe( array( $this->customer, $lines, $this->discount_minor, $this->subscription_variation_id, $this->manual_method, $this->approved_quote_id ) ) );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_json_encode_safe' ) ) {
	function wp_json_encode_safe( $v ) {
		return function_exists( 'wp_json_encode' ) ? wp_json_encode( $v ) : json_encode( $v );
	}
}
