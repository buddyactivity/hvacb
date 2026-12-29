<?php
/**
 * Non-sending, administrator-only release preflight for the existing
 * HVACB booking API and FluentCart pricing flow.
 *
 * No bookings, orders, contacts, deals, payments or workflow actions are created.
 * Public-route probes may increment WordPress rate-limiter transients.
 */
namespace HVACB\QA;

defined( 'ABSPATH' ) || exit;

final class ReleasePreflight {
	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'ability' ) );
	}

	public static function category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category( 'hvacb-release-qa', array(
				'label' => 'HVACB Release QA',
				'description' => 'Safe, isolated booking pricing and access checks before staging transactions.',
			) );
		}
	}

	public static function ability(): void {
		wp_register_ability( 'hvacb-release-qa/booking-preflight', array(
			'label' => 'Verify booking price preview and guest booking access restrictions',
			'description' => 'Select one existing active fixed-price bookable FluentCart variation; call HVACB native price/tax preview; prove a fake guest cannot spoof staff booking or match CRM customers. No order, contact or customer booking is created; rate limiter counters may change.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array {
				return self::run();
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'hvacb_manage_bookings' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array(
				'type' => 'object', 'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'store_test_mode' => array( 'type' => 'boolean' ),
					'active_fixed_variation_found' => array( 'type' => 'boolean' ),
					'price_preview_ok' => array( 'type' => 'boolean' ),
					'availability_preview_responded' => array( 'type' => 'boolean' ),
					'bookable_slots_found_next_week' => array( 'type' => 'boolean' ),
					'guest_staff_spoof_blocked' => array( 'type' => 'boolean' ),
					'guest_customer_match_blocked' => array( 'type' => 'boolean' ),
					'no_synthetic_booking_written' => array( 'type' => 'boolean' ),
					'no_synthetic_crm_contact_written' => array( 'type' => 'boolean' ),
					'no_outbound_email_attempted' => array( 'type' => 'boolean' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa', 'sub_group_label' => 'HVACB Release QA' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		) );
		wp_register_ability( 'hvacb-release-qa/fix-smoke', array(
			'label' => 'Verify installed email wording and booking-only FluentCart completion filter',
			'description' => 'Read-only on live site: call existing PHP subject renderer and installed order status filter against existing complete, unfinished, and unrelated order IDs. No wp_mail, checkout, or database writes.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array {
				return self::verify_installed_fixes();
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'hvacb_manage_bookings' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array(
				'type' => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'request_subject_correct' => array( 'type' => 'boolean' ),
					'booking_noun_preserved' => array( 'type' => 'boolean' ),
					'completion_filter_registered' => array( 'type' => 'boolean' ),
					'unfinished_hvacb_order_blocked' => array( 'type' => 'boolean' ),
					'completed_hvacb_order_allowed' => array( 'type' => 'boolean' ),
					'unrelated_digital_order_allowed' => array( 'type' => 'boolean' ),
					'upstream_disable_preserved' => array( 'type' => 'boolean' ),
					'no_email_sent' => array( 'type' => 'boolean' ),
					'no_order_changed' => array( 'type' => 'boolean' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa', 'sub_group_label' => 'HVACB Release QA' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		) );
	}

	/**
	 * Only aggregate/synthetic output; deliberately no customer data or API secrets.
	 */
	public static function verify_installed_fixes(): array {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return array( 'success' => false, 'error' => 'admin_only' );
		}
		global $wpdb;
		$vars = array_fill_keys( array( 'name', 'business', 'phone', 'reference', 'services', 'when',
			'where', 'map', 'staff', 'total', 'paid', 'refunded', 'link', 'word', 'saved' ), '' );
		$vars['reference'] = 'HVACB-QA-NO-SEND';
		$vars['word'] = 'service request';
		$a = \HVACB\Notifications\BookingEmail::build( 'request_received', $vars );
		$vars['word'] = 'booking';
		$b = \HVACB\Notifications\BookingEmail::build( 'request_received', $vars );
		$result = array(
			'request_subject_correct' => is_array( $a )
				&& 'We received your service request HVACB-QA-NO-SEND' === (string) ( $a['subject'] ?? '' ),
			'booking_noun_preserved' => is_array( $b )
				&& 'We received your booking request HVACB-QA-NO-SEND' === (string) ( $b['subject'] ?? '' ),
			'completion_filter_registered' => false,
			'unfinished_hvacb_order_blocked' => false,
			'completed_hvacb_order_allowed' => false,
			'unrelated_digital_order_allowed' => false,
			'upstream_disable_preserved' => false,
			'no_email_sent' => true,
			'no_order_changed' => true,
		);
		$callback = array( \HVACB\Commerce\BookingDigitalCompletionGuard::class, 'filter' );
		$result['completion_filter_registered'] = false !== has_filter(
			'fluent_cart/order_status/auto_complete_digital_order', $callback
		);
		$tables = array(
			'links' => $wpdb->prefix . 'hvacb_order_links',
			'bookings' => $wpdb->prefix . 'hvacb_bookings',
			'orders' => $wpdb->prefix . 'fct_orders',
		);
		$unfinished = (int) $wpdb->get_var( "SELECT l.order_id FROM {$tables['links']} l
			INNER JOIN {$tables['bookings']} b ON b.id=l.booking_id
			INNER JOIN {$tables['orders']} o ON o.id=l.order_id
			WHERE l.role='primary' AND l.provider='fluentcart'
				AND b.status='success' AND b.fulfilment_status<>'completed'
				AND o.fulfillment_type='digital'
			ORDER BY b.id DESC LIMIT 1" );
		$completed = (int) $wpdb->get_var( "SELECT l.order_id FROM {$tables['links']} l
			INNER JOIN {$tables['bookings']} b ON b.id=l.booking_id
			INNER JOIN {$tables['orders']} o ON o.id=l.order_id
			WHERE l.role='primary' AND l.provider='fluentcart'
				AND b.fulfilment_status='completed' AND o.fulfillment_type='digital'
			ORDER BY b.id DESC LIMIT 1" );
		$unrelated = (int) $wpdb->get_var( "SELECT o.id FROM {$tables['orders']} o
			LEFT JOIN {$tables['links']} l ON l.order_id=o.id AND l.provider='fluentcart'
			WHERE l.id IS NULL AND o.fulfillment_type='digital'
			ORDER BY o.id DESC LIMIT 1" );
		$result['comparison_cases_found'] = $unfinished > 0 && $completed > 0 && $unrelated > 0;
		if ( $result['comparison_cases_found'] ) {
			$make = static function ( int $id ): array {
				return array( 'order' => (object) array( 'id' => $id ) );
			};
			// apply_filters evaluates the *installed* WordPress callback and only
			// reads the associated rows. No transaction or status mutation occurs.
			$result['unfinished_hvacb_order_blocked'] = false === apply_filters(
				'fluent_cart/order_status/auto_complete_digital_order', true, $make( $unfinished ) );
			$result['completed_hvacb_order_allowed'] = true === apply_filters(
				'fluent_cart/order_status/auto_complete_digital_order', true, $make( $completed ) );
			$result['unrelated_digital_order_allowed'] = true === apply_filters(
				'fluent_cart/order_status/auto_complete_digital_order', true, $make( $unrelated ) );
			$result['upstream_disable_preserved'] = false === apply_filters(
				'fluent_cart/order_status/auto_complete_digital_order', false, $make( $unrelated ) );
		}
		$result['success'] = $result['request_subject_correct']
			&& $result['booking_noun_preserved'] && $result['completion_filter_registered']
			&& ! empty( $result['comparison_cases_found'] )
			&& $result['unfinished_hvacb_order_blocked']
			&& $result['completed_hvacb_order_allowed']
			&& $result['unrelated_digital_order_allowed']
			&& $result['upstream_disable_preserved'];
		return $result;
	}

	public static function run(): array {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return array( 'success' => false, 'error' => 'admin_only' );
		}
		global $wpdb;
		$store = get_option( 'fluent_cart_store_settings', array() );
		$test_mode = is_array( $store ) && 'test' === (string) ( $store['order_mode'] ?? '' );
		$result = array(
			'success' => false,
			'store_test_mode' => $test_mode,
			'active_fixed_variation_found' => false,
			'price_preview_ok' => false,
			'availability_preview_responded' => false,
			'bookable_slots_found_next_week' => false,
			'guest_staff_spoof_blocked' => false,
			'guest_customer_match_blocked' => false,
			'no_synthetic_booking_written' => false,
			'no_synthetic_crm_contact_written' => false,
			'no_outbound_email_attempted' => true,
			'pricing_uses_native_fluentcart' => true,
			'no_payment_attempted' => true,
			'no_new_order_attempted' => true,
			'note' => 'Public-route negative probes may update short-lived rate-limiter transients.',
		);
		if ( ! $test_mode ) {
			$result['error'] = 'fluentcart_store_not_in_test_mode';
			return $result;
		}

		// Never trust a caller-supplied product or price: read available published
		// fixed-price products and apply HVACB's own LineResolver allowlist.
		$variants = $wpdb->get_results(
			"SELECT v.post_id, v.id AS variant_id
			FROM {$wpdb->prefix}fct_product_variations v
			INNER JOIN {$wpdb->posts} p ON p.ID = v.post_id
			WHERE p.post_type = 'fluent-products'
				AND p.post_status = 'publish'
				AND v.item_status = 'active'
				AND v.item_price > 0
				AND v.payment_type <> 'subscription'
			ORDER BY v.item_price ASC, v.id ASC LIMIT 40",
			ARRAY_A
		) ?: array();
		$line = null;
		foreach ( $variants as $v ) {
			$candidate = ( new \HVACB\Catalogue\LineResolver() )->resolve( array(
				'product_id' => (int) $v['post_id'],
				'variant_id' => (int) $v['variant_id'],
				'quantity' => 1,
			) );
			if ( ! is_wp_error( $candidate ) && 'fixed' === (string) ( $candidate['pricing_mode'] ?? '' ) ) {
				$line = $candidate;
				break;
			}
		}
		if ( $line ) {
			$result['active_fixed_variation_found'] = true;
			$result['variation_id'] = (int) $line['variant_id'];
			$result['product_id'] = (int) $line['product_id'];
			$result['catalogue_price_minor'] = (int) $line['unit_minor'];

			$price_request = new \WP_REST_Request( 'POST', '/hvacb/v1/booking-tax-preview' );
			$price_request->set_header( 'Content-Type', 'application/json' );
			$price_request->set_body( wp_json_encode( array(
				'items' => array( array(
					'product_id' => (int) $line['product_id'],
					'variant_id' => (int) $line['variant_id'],
					'quantity' => 1,
				) ),
				'service_location' => 'business',
				'billing_address' => array(
					'address_line1' => 'Example Street', 'city' => 'Sample City',
					'state' => 'MH', 'country' => 'IN', 'postal_code' => '401303',
				),
			) ) );
			try {
				$price_response = \HVACB\Rest\BookingController::tax_preview( $price_request );
				$result['price_preview_ok'] = ! is_wp_error( $price_response )
					&& $price_response instanceof \WP_REST_Response
					&& is_array( $price_response->get_data() )
					&& (int) ( $price_response->get_data()['total_minor'] ?? -1 ) >= 0
					&& (int) ( $price_response->get_data()['subtotal_minor'] ?? -1 ) === (int) $line['line_minor'];
				if ( $result['price_preview_ok'] ) {
					$quote = (array) $price_response->get_data();
					$result['quoted_subtotal_minor'] = (int) ( $quote['subtotal_minor'] ?? 0 );
					$result['quoted_tax_minor'] = (int) ( $quote['tax_minor'] ?? 0 );
					$result['quoted_total_minor'] = (int) ( $quote['total_minor'] ?? 0 );
					$result['tax_address_needed'] = (bool) ( $quote['address_needed'] ?? false );
				} else {
					$result['pricing_error'] = is_wp_error( $price_response )
						? (string) $price_response->get_error_code()
						: 'preview_missing_or_inconsistent';
				}
			} catch ( \Throwable $e ) {
				$result['pricing_error'] = 'preview_threw_exception';
			}
			// The real availability engine must answer for at least one date.
			// No slot is reserved or held by this display-only preview.
			for ( $days = 2; $days <= 8; ++$days ) {
				$date = wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
				$slot_request = new \WP_REST_Request( 'POST', '/hvacb/v1/slots' );
				$slot_request->set_header( 'Content-Type', 'application/json' );
				$slot_request->set_body( wp_json_encode( array(
					'date' => $date,
					'items' => array( array(
						'product_id' => (int) $line['product_id'],
						'variant_id' => (int) $line['variant_id'],
						'quantity' => 1,
					) ),
					'staff' => 0,
				) ) );
				try {
					$slot_response = \HVACB\Rest\BookingController::slots( $slot_request );
					if ( is_wp_error( $slot_response ) ) {
						$result['availability_error'] = (string) $slot_response->get_error_code();
						break;
					}
					$sdata = $slot_response instanceof \WP_REST_Response ? $slot_response->get_data() : null;
					if ( ! is_array( $sdata ) || ! isset( $sdata['slots'] ) || ! is_array( $sdata['slots'] ) ) {
						$result['availability_error'] = 'unexpected_slots_payload';
						break;
					}
					$result['availability_preview_responded'] = true;
					$result['last_checked_slot_date'] = $date;
					if ( count( $sdata['slots'] ) > 0 ) {
						$result['bookable_slots_found_next_week'] = true;
						$result['first_available_slot_date'] = $date;
						$result['slot_count_on_first_available_date'] = count( $sdata['slots'] );
						break;
					}
				} catch ( \Throwable $e ) {
					$result['availability_error'] = 'slots_preview_exception';
					break;
				}
			}
		} else {
			$result['pricing_error'] = 'no_published_fixed_bookable_variation_found';
		}

		// A distinct, nonexistent synthetic domain is never an actual customer.
		// Attempting staff_entry=1 as a logged-out visitor must fail at the
		// email OTP check before creating anything.
		$synthetic_email = 'qa-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 18 ) . '@example.invalid';
		$old_user = get_current_user_id();
		try {
			wp_set_current_user( 0 );
			$booking_request = new \WP_REST_Request( 'POST', '/hvacb/v1/bookings' );
			$booking_request->set_header( 'Content-Type', 'application/json' );
			$booking_request->set_body( wp_json_encode( array(
				'staff_entry' => true,
				'customer_email' => $synthetic_email,
				'customer_name' => 'Example Customer',
				'booking_mode' => 'immediate',
				'items' => array(),
			) ) );
			$booking_denied = \HVACB\Rest\BookingController::create( $booking_request );
			$result['guest_staff_spoof_blocked'] = is_wp_error( $booking_denied )
				&& 'email_not_verified' === $booking_denied->get_error_code();

			$match_request = new \WP_REST_Request( 'POST', '/hvacb/v1/customers/match' );
			$match_request->set_header( 'Content-Type', 'application/json' );
			$match_request->set_body( wp_json_encode( array( 'email' => $synthetic_email ) ) );
			$match_result = rest_do_request( $match_request );
			$result['guest_customer_match_blocked'] = $match_result instanceof \WP_REST_Response
				&& in_array( (int) $match_result->get_status(), array( 401, 403 ), true );
		} catch ( \Throwable $e ) {
			$result['guest_probe_error'] = 'guest_rest_probe_exception';
		} finally {
			wp_set_current_user( $old_user );
		}
		$result['no_synthetic_booking_written'] = 0 === (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings WHERE customer_email = %s", $synthetic_email
		) );
		$result['no_synthetic_crm_contact_written'] = 0 === (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bit_crm_contacts WHERE email = %s", $synthetic_email
		) );
		$result['success'] = $test_mode && ! empty( $result['price_preview_ok'] )
			&& ! empty( $result['guest_staff_spoof_blocked'] )
			&& ! empty( $result['guest_customer_match_blocked'] )
			&& ! empty( $result['no_synthetic_booking_written'] )
			&& ! empty( $result['no_synthetic_crm_contact_written'] );
		return $result;
	}
}
