<?php
namespace HVACB\Commerce;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Creates native FluentCart orders through FluentCart's own admin REST routes
 * (price preview, then create), never its models. Idempotent per request key;
 * fails closed on any ambiguous state.
 *
 * The transport is injectable so the flow is unit-testable without WordPress.
 * Default transport: rest_do_request() under a scoped manage_options grant for
 * that one call only (see CapabilityGrant).
 */
final class OrderAdapter {
	const NS = '/fluent-cart/v2';

	/** @var OrderLinkStore */ private $links;
	/** @var callable */ private $transport;

	/** @param callable|null $transport fn(string $method, string $route, array $body): array{status:int,data:array} */
	public function __construct( OrderLinkStore $links, $transport = null ) {
		$this->links     = $links;
		$this->transport = $transport ?: array( $this, 'rest_transport' );
	}

	/**
	 * @return array{order_id:int,link_id:int,replayed:bool}
	 * @throws OrderException
	 */
	public function create( OrderRequest $r ) {
		$existing = $this->links->by_key_hash( $r->request_key_hash() );
		if ( $existing ) {
			return $this->replay( $existing, $r );
		}
		$link_id = $this->links->insert_intent( $r );
		if ( ! $link_id ) {
			// Lost a race with a concurrent identical request: never create twice.
			$existing = $this->links->by_key_hash( $r->request_key_hash() );
			if ( $existing ) {
				return $this->replay( $existing, $r );
			}
			throw new OrderException( 'link_unavailable', 'Could not reserve the order link.' );
		}

		try {
			$customer_id = $this->customer_id( $r->customer );
			$address_ids = $this->customer_address_ids( $customer_id, $r->customer );
			$body = array_merge( $this->build_body( $r, $customer_id ), $address_ids );
			try {
				$quote = $this->call( 'POST', '/orders/price', $body );
			} catch ( OrderException $e ) {
				// The discount label is only an explanation on the invoice; never let it be the reason a booking fails.
				if ( empty( $body['discount']['label'] ) ) {
					throw $e;
				}
				unset( $body['discount']['label'], $body['discount']['reason'] );
				$quote = $this->call( 'POST', '/orders/price', $body );
			}
			$body['quote_revision'] = $quote['quote_revision'] ?? ( $quote['data']['quote_revision'] ?? null );
			$body['total_amount']   = $quote['total_amount'] ?? 0; // FluentCart re-prices and rejects the save unless the shown total comes back
			$created = $this->call( 'POST', '/orders', $body );
			$order_id = (int) ( $created['order_id'] ?? $created['order']['id'] ?? $created['data']['id'] ?? $created['id'] ?? 0 );
			if ( $order_id < 1 ) {
				throw new OrderException( 'order_id_missing', 'The store did not return an order id.' );
			}
		} catch ( OrderException $e ) {
			// Ambiguous failure after the order may exist is flagged, never retried blindly.
			$this->links->update( $link_id, array( 'state' => OrderLinkStore::ATTENTION, 'last_error' => substr( $e->error_code(), 0, 191 ) ) );
			throw $e;
		}

		// An order exists at this point; persist that identity BEFORE attaching
		// native order-address snapshots so a failed sync cannot create a second
		// order on retry.
		$this->links->update( $link_id, array( 'state' => OrderLinkStore::CREATED, 'order_id' => $order_id ) );
		if ( $r->subscription_variation_id ) {
			// A successful native order response alone is NOT proof a recurring
			// subscription was created. AdminOrderProcessor silently skips it
			// for unsupported carts, so verify before declaring booking success.
			$sub_class = '\FluentCart\App\Models\Subscription';
			$sub = class_exists( $sub_class ) ? $sub_class::query()->where( 'parent_order_id', $order_id )->first() : null;
			if ( ! $sub || (int) $sub->variation_id !== $r->subscription_variation_id ) {
				$this->links->update( $link_id, array( 'state' => OrderLinkStore::ATTENTION, 'last_error' => 'native_subscription_missing' ) );
				throw new OrderException( 'native_subscription_missing', 'The store created an order but did not confirm its recurring subscription. Staff review required; do not retry checkout.' );
			}
			// Admin Create Order is natively offline_payment, irrespective of
			// whether the business's booking UI offered UPI/bank/pay at business.
			// Remember ONLY the chosen instruction method on FluentCart's own
			// subscription metadata, not in a second billing engine. The native
			// order/transaction and its renewal invoices remain the money authority.
			if ( '' !== $r->manual_method ) {
				try {
					$sub->updateMeta( 'hvacb_manual_payment_choice', $r->manual_method );
				} catch ( \Throwable $e ) {
					$this->links->update( $link_id, array( 'state' => OrderLinkStore::ATTENTION, 'last_error' => 'subscription_payment_preference_failed' ) );
					throw new OrderException( 'subscription_payment_preference_failed', 'The store created the subscription but could not save the selected manual method. Staff review required.' );
				}
			}
		}
		try {
			foreach ( $address_ids as $key => $address_id ) {
				$type = 'shipping_address_id' === $key ? 'shipping' : 'billing';
				$this->call( 'POST', '/orders/' . $order_id . '/update-address-id',
					array( 'address_id' => (int) $address_id, 'address_type' => $type ) );
			}
		} catch ( OrderException $e ) {
			// Never pretend a quoted order has a valid address/tax snapshot if
			// FluentCart rejected its native address association.
			$this->links->update( $link_id, array( 'state' => OrderLinkStore::ATTENTION,
				'last_error' => substr( 'address: ' . $e->error_code(), 0, 191 ) ) );
			throw new OrderException( 'order_address_needs_attention',
				'The order was created but its native address requires staff review.' );
		}

		// FluentCart 2.2.0's admin Create Order API ignores the posted note
		// and hardcodes offline_payment. Attach the validated manual-method
		// description via its separate native Notes API, never by altering
		// a payment-method column or fabricating a paid transaction.
		if ( '' !== $r->note ) {
			try {
				$this->call( 'POST', '/notes/attach', array(
					'order_id' => $order_id,
					'note'     => $r->note,
				) );
			} catch ( OrderException $e ) {
				// Booking/order were already created: a note error must never
				// provoke a duplicate checkout. The HVACB booking remains the
				// authoritative record of the customer's selected method.
				error_log( '[HVACB] Native order note sync failed for order #' . $order_id . ': ' . $e->error_code() );
			}
		}
		return array( 'order_id' => $order_id, 'link_id' => $link_id, 'replayed' => false );
	}

	private function replay( array $link, OrderRequest $r ) {
		if ( ! hash_equals( (string) $link['payload_hash'], $r->payload_hash() ) ) {
			throw new OrderException( 'key_reused', 'This request key was already used with different content.' );
		}
		if ( in_array( $link['state'], array( OrderLinkStore::CREATED, OrderLinkStore::READY ), true ) && (int) $link['order_id'] > 0 ) {
			return array( 'order_id' => (int) $link['order_id'], 'link_id' => (int) $link['id'], 'replayed' => true );
		}
		// preparing or needs_attention: outcome unknown, so fail closed.
		throw new OrderException( 'needs_attention', 'An earlier attempt did not finish; a person must check it.' );
	}

	/**
	 * FluentCart orders belong to an existing FluentCart customer: find the one with this email, or create it.
	 *
	 * @throws OrderException
	 */
	private function customer_id( array $c ): int {
		$email = (string) ( $c['email'] ?? '' );
		if ( $found = $this->find_customer_id( $email ) ) {
			return $found;
		}
		$name  = trim( (string) ( $c['name'] ?? '' ) );
		$parts = preg_split( '/\s+/', $name, 2 ) ?: array();
		$addr  = (array) ( $c['address'] ?? array() );
		$made  = $this->call( 'POST', '/customers', array_filter( array(
			'full_name'  => '' !== $name ? $name : $email,
			'first_name' => $parts[0] ?? ( '' !== $name ? $name : $email ),
			'last_name'  => $parts[1] ?? '',
			'email'      => $email,
			'city'       => $addr['city'] ?? '',
			'state'      => $addr['state'] ?? '',
			'postcode'   => $addr['postcode'] ?? '',
			'country'    => $addr['country'] ?? '',
		), static function ( $v ) { return '' !== $v; } ) );
		$id = (int) ( $made['data']['id'] ?? $made['id'] ?? 0 );
		if ( $id < 1 ) {
			throw new OrderException( 'customer_missing', 'The store did not return a customer id.' );
		}
		return $id;
	}

	/** The FluentCart customer with this email, 0 when none. FluentCart's customer search is by name, so the email is matched on its table. */
	private function find_customer_id( string $email ): int {
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $wpdb->prefix . 'fct_customers WHERE email = %s LIMIT 1', $email ) );
		}
		$list = $this->call( 'GET', '/customers', array( 'search' => $email ) );
		foreach ( (array) ( $list['customers']['data'] ?? array() ) as $row ) {
			if ( 0 === strcasecmp( (string) ( $row['email'] ?? '' ), $email ) ) {
				return (int) ( $row['id'] ?? 0 );
			}
		}
		return 0;
	}

	/**
	 * Native FluentCart address records are the source for order snapshots and
	 * tax. A service site is shipping, NOT silently the customer's billing site.
	 * Explicitly chosen billing details are kept separate, and saved primary
	 * billing addresses are reused but never overwritten.
	 */
	private function customer_address_ids( int $customer_id, array $customer ): array {
		$service = (array) ( $customer['address'] ?? array() );
		$at_customer = 'customer' === (string) ( $customer['service_location'] ?? 'business' );
		$ids = array();
		if ( $at_customer ) {
			$ids['shipping_address_id'] = $this->ensure_customer_address( $customer_id, 'shipping', $service, $customer );
		}

		$explicit_billing = (array) ( $customer['billing_address'] ?? array() );
		if ( $at_customer && ! empty( $customer['billing_same_as_service'] ) ) {
			$explicit_billing = $service;
		}
		if ( '' !== trim( (string) ( $explicit_billing['line1'] ?? '' ) ) ) {
			$ids['billing_address_id'] = $this->ensure_customer_address( $customer_id, 'billing', $explicit_billing, $customer );
		} else {
			// A saved address is reused only when it is this customer's: an old record under another name
			// (a test or a previous contact on the same email) must not end up on the invoice.
			$stored = array_values( array_filter( $this->get_customer_addresses( $customer_id, 'billing' ), function ( $entry ) use ( $customer ) {
				$had = trim( (string) ( $entry['name'] ?? '' ) );
				$now = trim( (string) ( $customer['name'] ?? '' ) );
				return '' === $had || '' === $now || 0 === strcasecmp( $had, $now );
			} ) );
			foreach ( $stored as $entry ) {
				if ( ! empty( $entry['is_primary'] ) ) {
					$ids['billing_address_id'] = (int) $entry['id'];
					break;
				}
			}
			if ( empty( $ids['billing_address_id'] ) && $stored ) {
				$ids['billing_address_id'] = (int) ( $stored[0]['id'] ?? 0 );
			}
		}
		// Do not make a tax-free order simply because the address required by
		// FluentCart's configured jurisdiction is missing. No money is recorded.
		if ( class_exists( '\FluentCart\App\Modules\Tax\TaxModule' ) &&
			method_exists( '\FluentCart\App\Modules\Tax\TaxModule', 'getSettings' ) ) {
			try {
				$tax = ( new \FluentCart\App\Modules\Tax\TaxModule() )->getSettings();
			} catch ( \Throwable $e ) {
				throw new OrderException( 'tax_settings_unavailable', 'Tax settings could not be verified.' );
			}
			$basis = (string) ( $tax['tax_calculation_basis'] ?? 'shipping' );
			if ( 'yes' === (string) ( $tax['enable_tax'] ?? 'no' ) &&
				'store' !== $basis && empty( $ids['billing_address_id'] ) && empty( $ids['shipping_address_id'] ) ) {
				throw new OrderException( 'tax_address_required', 'A billing or service address is required for this tax configuration.' );
			}
			if ( 'yes' === (string) ( $tax['enable_tax'] ?? 'no' ) && 'billing' === $basis && empty( $ids['billing_address_id'] ) ) {
				throw new OrderException( 'billing_address_required', 'The configured tax basis requires a billing address.' );
			}
		}
		return array_filter( $ids );
	}

	/** Native GET/POST customer-address routes; no direct insert to FluentCart tables. */
	private function get_customer_addresses( int $customer_id, string $type ): array {
		$result = $this->call( 'GET', '/customers/' . $customer_id . '/address', array( 'type' => $type ) );
		$list = $result['addresses'] ?? $result['data']['addresses'] ?? array();
		return array_values( array_filter( (array) $list, 'is_array' ) );
	}

	/**
	 * FluentCart keys a country's states by CODE ("MH") and refuses anything else with
	 * "Invalid state code." The booking form lets a customer type the full name
	 * ("Maharashtra"), so resolve a name to its code here, once, for every address sent.
	 * A value that matches nothing is returned unchanged for FluentCart to judge.
	 */
	public static function state_code( $country, $state ) {
		$state = trim( (string) $state );
		$class = '\FluentCart\App\Services\Localization\LocalizationManager';
		if ( '' === $state || ! class_exists( $class ) ) {
			return $state;
		}
		try {
			$states = (array) $class::getInstance()->countryStates( (string) $country );
		} catch ( \Throwable $e ) {
			return $state;
		}
		if ( ! $states || isset( $states[ $state ] ) ) {
			return $state;
		}
		foreach ( $states as $code => $name ) {
			if ( 0 === strcasecmp( (string) $code, $state ) || 0 === strcasecmp( (string) $name, $state ) ) {
				return (string) $code;
			}
		}
		return $state;
	}

	private function ensure_customer_address( int $customer_id, string $type, array $a, array $customer ): int {
		$street = trim( (string) ( $a['line1'] ?? '' ) );
		$city = trim( (string) ( $a['city'] ?? '' ) );
		$country = strtoupper( trim( (string) ( $a['country'] ?? '' ) ) );
		if ( '' === $street || '' === $city || ! preg_match( '/^[A-Z]{2}$/D', $country ) ) {
			throw new OrderException( 'incomplete_address', 'Enter a street, city, and two-letter country code for the order address.' );
		}
		$existing = $this->get_customer_addresses( $customer_id, $type );
		$parts = array(
			'address_1' => $street, 'address_2' => trim( (string) ( $a['line2'] ?? '' ) ),
			'city' => $city, 'state' => self::state_code( $country, $a['state'] ?? '' ),
			'postcode' => trim( (string) ( $a['postcode'] ?? '' ) ), 'country' => $country,
		);
		foreach ( $existing as $row ) {
			$same = true;
			foreach ( $parts as $field => $value ) {
				if ( strcasecmp( trim( (string) ( $row[ $field ] ?? '' ) ), $value ) !== 0 ) {
					$same = false;
					break;
				}
			}
			if ( $same && (int) ( $row['id'] ?? 0 ) > 0 ) { return (int) $row['id'];
			}
		}
		// Preserve an existing primary shipping/billing address. Native FluentCart
		// makes the first address primary if none exists; later addresses are not.
		$created = $this->call( 'POST', '/customers/' . $customer_id . '/address', $parts + array(
			'type' => $type,
			'name' => (string) ( $customer['name'] ?: $customer['email'] ),
			'email' => (string) $customer['email'],
			'is_primary' => 0,
			'label' => 'Booking',
		) );
		$id = (int) ( $created['data']['data']['id'] ?? $created['data']['id'] ?? $created['id'] ?? 0 );
		if ( $id < 1 ) {
			// A previous attempt may have created the address but returned an
			// unexpected response. Read it back before treating it as missing.
			foreach ( $this->get_customer_addresses( $customer_id, $type ) as $row ) {
				$ok = true;
				foreach ( $parts as $field => $value ) {
					if ( strcasecmp( trim( (string) ( $row[ $field ] ?? '' ) ), $value ) !== 0 ) { $ok = false; break; }
				}
				if ( $ok ) { return (int) $row['id'];
				}
			}
			throw new OrderException( 'fluentcart_address_missing', 'The store did not confirm the saved address.' );
		}
		return $id;
	}

	/** The product (post) a FluentCart variation belongs to; 0 when unknown. */
	private function post_id_for( int $variation_id ): int {
		global $wpdb;
		if ( $variation_id > 0 && isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM ' . $wpdb->prefix . 'fct_product_variations WHERE id = %d', $variation_id ) );
		}
		return 0;
	}

	/**
	 * FluentCart's manual discount `value` is a DECIMAL in major currency units:
	 * FluentCart multiplies it by 100 (Helper::toCent) before pricing. HVACB holds
	 * every amount in minor units, so a minor-unit value sent as-is is 100 times too
	 * large and is refused (or over-applied when small). Convert exactly here, once.
	 * Verified live on 2026-10-27: 10000 minor sent as 100 gives a 100.00 discount.
	 *
	 * @param int $minor Discount in minor units (hundredths), never negative.
	 * @return int|float 0 when there is no discount, else the decimal amount.
	 */
	public static function discount_value( $minor ) {
		$minor = max( 0, (int) $minor );
		return $minor > 0 ? round( $minor / 100, 2 ) : 0;
	}

	/** Label and reason FluentCart prints beside the discount on the invoice; empty when they cannot be worked out. */
	private function discount_reason( OrderRequest $r ): array {
		try {
			if ( (int) $r->booking_id < 1 ) {
				return array();
			}
			$b = ( new \HVACB\Booking\BookingRepository() )->find( (int) $r->booking_id );
			if ( ! $b ) {
				return array();
			}
			$s = \HVACB\Loyalty\RewardLabels::discount_summary( (int) $r->booking_id, (int) $r->discount_minor,
				max( 0, (int) ( $b['plan_discount_minor'] ?? 0 ) - (int) $r->priced_cover_minor ), (int) ( $b['redeemed_points'] ?? 0 ), (string) ( $b['currency'] ?? '' ) );
			return '' !== $s['label'] ? $s : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/** Pure: the FluentCart admin payload for this request. */
	public function build_body( OrderRequest $r, int $customer_id = 0 ) {
		$items = array();
		$approved = array();
		if ( $r->approved_quote_id ) {
			$quote = \HVACB\Booking\QuoteDrafts::for_booking( $r->booking_id );
			if ( ! $quote || (int) $quote['id'] !== (int) $r->approved_quote_id
				|| 'approved' !== (string) $quote['status']
				|| (int) $quote['decision_version'] !== (int) $quote['version'] ) {
				throw new OrderException( 'quote_approval_missing', 'A current approved quotation is required.' );
			}
			$option = \HVACB\Booking\QuoteOptions::choice( $quote );
			if ( ! $option || ( \HVACB\Booking\QuoteOptions::enabled( $quote )
				&& ! \HVACB\Booking\QuoteOptions::valid_selection( $quote, (string) ( $quote['selected_option_key'] ?? '' ) ) ) ) {
				throw new OrderException( 'quote_option_unapproved', 'Select and approve exactly one quote option.' );
			}
			$approved = array_values( array_filter( (array) $option['lines'], static function ( $line ) {
				return 'custom' !== (string) ( $line['kind'] ?? '' );
			} ) );
			if ( count( $approved ) !== count( $r->lines ) ) {
				throw new OrderException( 'quote_lines_changed', 'Quoted items differ from the approved scope.' );
			}
		}
		foreach ( $r->lines as $index => $l ) {
			$item = array(
				'object_id' => $l['variation_id'],
				'quantity'  => $l['quantity'],
			);
			if ( $r->approved_quote_id ) {
				$line = $approved[ $index ] ?? array();
				if ( (int) ( $line['variation_id'] ?? 0 ) !== (int) $l['variation_id']
					|| (int) ( $line['quantity'] ?? 0 ) !== (int) $l['quantity']
					|| ! isset( $line['unit_minor'] ) || (int) $line['unit_minor'] < 0 ) {
					throw new OrderException( 'quote_line_mismatch', 'Approved item or price does not match.' );
				}
				$item['has_custom_price'] = true;
				$item['unit_price'] = (int) $line['unit_minor'];
			}
			// Native FluentCart prices free promotional service lines at zero BEFORE tax.
			// This marker is only set by the trusted server-side booking rule.
			if ( ! empty( $l['complimentary'] ) ) {
				$item['has_custom_price'] = true;
				$item['unit_price'] = 0;
			}
			// A unit the customer's plan pays for is priced down on its own line, so the invoice shows each
				// covered service at its real price. Set only by the trusted server-side booking rule.
				if ( isset( $l['covered_unit_minor'] ) && null !== $l['covered_unit_minor'] && empty( $l['complimentary'] ) && ! $r->approved_quote_id ) {
					$item['has_custom_price'] = true;
					$item['unit_price'] = (int) $l['covered_unit_minor'];
				}
				if ( $post_id = $this->post_id_for( (int) $l['variation_id'] ) ) {
				$item['post_id'] = $post_id; // FluentCart stores the product on every order line and refuses a line without it
			}
			$items[] = $item;
		}
		return array(
			'customer_id'   => $customer_id,
			'order_items'   => $items,
			'discount'      => array( 'value' => self::discount_value( $r->discount_minor ) ) + ( (int) $r->discount_minor > 0 ? $this->discount_reason( $r ) : array() ),
			'note'          => $r->note,
			'payment_method'=> 'offline_payment',
		);
	}

	private function call( $method, $path, array $body ) {
		$res = call_user_func( $this->transport, $method, self::NS . $path, $body );
		$status = (int) ( $res['status'] ?? 0 );
		if ( $status < 200 || $status >= 300 ) {
			$data = (array) ( $res['data'] ?? array() );
			$code = (string) ( $data['code'] ?? 'http_' . $status );
			self::log_refusal( $method, $path, $status, $code, $data );
			throw new OrderException( $code, 'The store refused the request.' );
		}
		return (array) ( $res['data'] ?? array() );
	}

	/**
	 * A refusal reaches the customer as "needs staff review", which says nothing about
	 * the cause. Record which call failed and what FluentCart answered, so a failed
	 * booking can be diagnosed without replaying it. FluentCart nests its validation
	 * errors differently per route, so the whole RESPONSE is logged (capped). The
	 * request body is never logged: it carries the customer's name, email and address.
	 */
	private static function log_refusal( $method, $path, $status, $code, array $data ) {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data );
		error_log( '[HVACB] FluentCart refused ' . $method . ' ' . $path . ' with ' . $status . ' (' . $code . '): ' . substr( (string) $json, 0, 900 ) );
	}

	/** Default transport: in-process REST dispatch. */
	public function rest_transport( $method, $route, array $body ) {
		$req = new \WP_REST_Request( $method, $route );
		$req->set_header( 'content-type', 'application/json' );
		if ( 'GET' === $method ) {
			$req->set_query_params( $body );
		} else {
			$req->set_body_params( $body );
		}
		$resp = CapabilityGrant::run( static function () use ( $req ) {
			return rest_do_request( $req );
		} );
		return array( 'status' => $resp->get_status(), 'data' => (array) $resp->get_data() );
	}
}
