<?php
namespace HVACB\Rest;

use HVACB\Availability\AvailabilityService;
use HVACB\Availability\StaffPicker;
use HVACB\Booking\BookingMath;
use HVACB\Booking\BookingRepository;
use HVACB\Commerce\OrderReactions;
use HVACB\Booking\BookingService;
use HVACB\Catalogue\LineResolver;
use HVACB\Commerce\SubscriptionCartRules;
use HVACB\Growth\CustomerDirectory;
use HVACB\Payments\PaymentChoice;
use HVACB\Support\Currency;
use HVACB\Support\EmailVerification;
use HVACB\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Public booking API (namespace hvacb/v1). Read routes are open; anything that
 * writes or sends is rate-limited, and a guest can only book after proving
 * their email with a one-time code. Team members booking for a customer use
 * their normal login; the walk-in flag is honoured only for them.
 */
final class BookingController {

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$ns = HVACB_REST_NAMESPACE;
		register_rest_route( $ns, '/staff', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'staff' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/slots', array(
			'methods' => 'GET,POST', 'callback' => array( __CLASS__, 'slots' ), 'permission_callback' => '__return_true',
			'args' => array(
				'date'  => array( 'required' => true, 'validate_callback' => static function ( $v ) { return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ); } ),
				'items' => array( 'required' => true ),
				'staff' => array( 'default' => 0, 'sanitize_callback' => 'absint' ),
			),
		) );
		register_rest_route( $ns, '/booking-tax-preview', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'tax_preview' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/loyalty/booking-quote', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'loyalty_quote' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/booking-address-prefill', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'address_prefill' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/customers/match', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'customer_match' ), 'permission_callback' => static function () { return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ); } ) );
		register_rest_route( $ns, '/otp/send', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'otp_send' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/otp/verify', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'otp_verify' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( $ns, '/bookings', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ), 'permission_callback' => '__return_true' ) );
	}

	/**
	 * The gift is shown only after the requesting browser verified this email, or
	 * for an authorized staff member. Identical logic runs during booking creation.
	 */
	private static function priced_lines_with_gift( array $lines, string $email, LineResolver $resolver, array $cart_kind ): array {
		$email = strtolower( trim( $email ) );
		$verified = '' !== $email && is_email( $email ) && (
			EmailVerification::is_verified( 'booking', $email ) ||
			( is_user_logged_in() && strtolower( (string) wp_get_current_user()->user_email ) === $email ) ||
			( is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) && \HVACB\Loyalty\StaffBenefits::trusted() )
		);
		if ( ! $verified ) { return $lines;
		}
		return \HVACB\Loyalty\FirstBookingOffer::append(
			$lines, $email, $resolver, ! empty( $cart_kind['recurring'] ),
			\HVACB\Booking\EnquiryRules::applies( BookingMath::has_estimate( $lines ), false, BookingService::settings() )
		);
	}

	/**
	 * Display-only quotation using FluentCart's native admin-order price and tax
	 * calculators, with trusted bookable variation IDs (never browser prices).
	 * Actual collected amounts and tax remain owned by the created FluentCart order.
	 */
	public static function tax_preview( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'booking_tax_preview', 80, MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many pricing requests.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body  = (array) $req->get_json_params();
		$items = (array) ( $body['items'] ?? array() );
		if ( ! $items || count( $items ) > 25 ) {
			return new \WP_Error( 'invalid_items', __( 'Select available services to view pricing.', 'hvacb' ), array( 'status' => 400 ) );
		}
		if ( ! class_exists( '\\FluentCart\\App\\Services\\AdminOrderPricing' )
			|| ! class_exists( '\\FluentCart\\App\\Services\\Tax\\AdminOrderTaxService' ) ) {
			return new \WP_Error( 'pricing_unavailable', __( 'Pricing is temporarily unavailable.', 'hvacb' ), array( 'status' => 503 ) );
		}
		$resolver   = new LineResolver();
		$lines = array();
		$orderItems = array();
		$estimate   = false;
		foreach ( $items as $item ) {
			$line = $resolver->resolve( is_array( $item ) ? $item : array() );
			if ( is_wp_error( $line ) ) {
				return new \WP_Error( $line->get_error_code(), $line->get_error_message(), array( 'status' => 400 ) );
			}
			$lines[] = $line;
			$orderItems[] = array(
				'post_id' => (int) $line['product_id'],
				'object_id' => (int) $line['variant_id'],
				'quantity' => (int) $line['quantity'],
			);
			$estimate = $estimate || 'estimate' === $line['pricing_mode'];
		}
		// Validate exactly the server-resolved items, never browser-supplied prices.
		$cart_kind = SubscriptionCartRules::classify( $lines );
		if ( is_wp_error( $cart_kind ) ) { return new \WP_Error( $cart_kind->get_error_code(), $cart_kind->get_error_message(), array( 'status' => 400 ) );
		}
		$lines = self::priced_lines_with_gift( $lines, (string) ( $body['email'] ?? '' ), $resolver, $cart_kind );
		$orderItems = array();
		$complimentary = array();
		foreach ( $lines as $line ) {
			$item = array( 'post_id' => (int) $line['product_id'], 'object_id' => (int) $line['variant_id'], 'quantity' => (int) $line['quantity'] );
			if ( ! empty( $line['complimentary'] ) ) {
				$item['has_custom_price'] = true;
				$item['unit_price'] = 0;
				$complimentary[] = array(
					'variation_id' => (int) $line['variant_id'],
					'name' => (string) $line['name'],
					'original_minor' => (int) ( $line['regular_minor'] ?? 0 ),
					'duration_minutes' => (int) $line['duration_minutes'],
				);
			}
			$orderItems[] = $item;
		}
		// Rewards the customer chose (verified email only) lower the order exactly as the booking will.
		// An owner-authorized team member typing a booking sees the same figures for that customer.
		$loyalty_discount = 0;
		$loy_ctx = \HVACB\Loyalty\BookingLoyalty::context( (string) ( $body['email'] ?? '' ) );
		if ( ! $loy_ctx['verified'] ) {
			$loy_ctx = \HVACB\Loyalty\BookingLoyalty::staff_context( (string) ( $body['email'] ?? '' ) );
		}
		if ( $loy_ctx['verified'] && ! $cart_kind['recurring'] && \HVACB\Growth\RewardsService::enabled()
			&& ! \HVACB\Booking\EnquiryRules::applies( $estimate, false, BookingService::settings() ) ) {
			$lq = \HVACB\Loyalty\BookingLoyalty::quote( $loy_ctx, $lines, absint( $body['plan_cover_minor'] ?? 0 ), absint( $body['redeem_points'] ?? 0 ), \HVACB\Loyalty\BookingLoyalty::clean_ids( $body['reward_ids'] ?? array() ) );
			$loyalty_discount = (int) $lq['total_discount_minor'];
		}
		$referral_discount = 0;
		if ( $loy_ctx['verified'] && ! $cart_kind['recurring'] && ! $estimate ) {
			$referral_discount = \HVACB\Growth\ReferralCheckoutDiscount::calculate(
				(string) ( $body['referral_code'] ?? '' ), (string) ( $body['email'] ?? '' ),
				$lines, 0, $loyalty_discount + absint( $body['plan_cover_minor'] ?? 0 )
			);
		}
		$referral_status = '';
		$referral_message = '';
		$entered_referral = sanitize_text_field( (string) ( $body['referral_code'] ?? '' ) );
		if ( '' !== $entered_referral ) {
			if ( ! $loy_ctx['verified'] ) {
				$referral_status = 'verification_required';
				$referral_message = 'Verify your email to apply a referral code.';
			} elseif ( $referral_discount > 0 ) {
				$referral_status = 'applied';
				$referral_message = 'Your referral code is accepted for this booking.';
			} elseif ( $loy_ctx['verified'] && ! $cart_kind['recurring'] && ! $estimate &&
			\HVACB\Growth\ReferralCheckoutDiscount::eligible(
				$entered_referral, (string) ( $body['email'] ?? '' ), $lines, 0,
				$loyalty_discount + absint( $body['plan_cover_minor'] ?? 0 )
			) ) {
			$friend_benefit = \HVACB\Growth\ReferralCheckoutDiscount::benefit();
			$referral_status = 'accepted';
			$referral_message = 'points' === ( $friend_benefit['kind'] ?? '' )
				? 'Referral accepted: ' . absint( $friend_benefit['points'] ) .
					' points after your booking is completed and fully paid.'
				: 'Referral accepted: your complimentary-service voucher will be issued after booking completion and full payment.';
		} elseif ( $cart_kind['recurring'] || $estimate ) {
				$referral_status = 'unavailable';
				$referral_message = 'Referral discounts apply to eligible fixed-price bookings.';
			} elseif ( $loyalty_discount > 0 || absint( $body['plan_cover_minor'] ?? 0 ) > 0 ) {
				$referral_status = 'not_stackable';
				$referral_message = 'Referral discounts cannot be combined with another reward or plan benefit.';
			} else {
				$valid = \HVACB\Growth\ReferralAttribution::validate( $entered_referral, (string) ( $body['email'] ?? '' ) );
				$referral_status = is_wp_error( $valid ) ? 'invalid' : 'not_eligible';
				$referral_message = is_wp_error( $valid )
					? $valid->get_error_message()
					: 'This booking does not yet meet the minimum spend or eligible-service rules for the referral discount.';
			}
		}
		$loyalty_discount += $referral_discount;
		$priced = \FluentCart\App\Services\AdminOrderPricing::price( array( 'order_items' => $orderItems, 'discount' => array( 'value' => \HVACB\Commerce\OrderAdapter::discount_value( $loyalty_discount ) ) ) );
		if ( is_wp_error( $priced ) && $loyalty_discount > 0 ) {
			$referral_discount = 0; // Never promise a discount FluentCart rejected.
			if ( 'applied' === $referral_status ) {
				$referral_status = 'unavailable';
				$referral_message = 'Native checkout could not apply the referral discount. No referral discount was promised.';
			}
			$loyalty_discount = 0; // FluentCart would not take the discount: show the plain price rather than nothing
			$priced = \FluentCart\App\Services\AdminOrderPricing::price( array( 'order_items' => $orderItems ) );
		}
		if ( is_wp_error( $priced ) ) {
			return new \WP_Error( 'price_unavailable', __( 'Could not calculate the current price.', 'hvacb' ), array( 'status' => 409 ) );
		}
		$taxSettings = ( new \FluentCart\App\Modules\Tax\TaxModule() )->getSettings();
		$store = new \FluentCart\Api\StoreSettings();
		$storeAddress = array(
			'country' => (string) $store->get( 'store_country', '' ),
			'state' => (string) $store->get( 'store_state', '' ),
			'city' => (string) $store->get( 'store_city', '' ),
			'postcode' => (string) $store->get( 'store_postcode', '' ),
		);
		$basis = (string) ( $taxSettings['tax_calculation_basis'] ?? 'shipping' );
		$region = static function ( $input ): array {
			$raw = is_array( $input ) ? $input : array();
			return array(
				'country' => strtoupper( substr( sanitize_text_field( (string) ( $raw['country'] ?? '' ) ), 0, 2 ) ),
				'state' => sanitize_text_field( (string) ( $raw['state'] ?? '' ) ),
				'city' => sanitize_text_field( (string) ( $raw['city'] ?? '' ) ),
				'postcode' => sanitize_text_field( (string) ( $raw['postal_code'] ?? '' ) ),
			);
		};
		$at_customer = 'customer' === sanitize_key( (string) ( $body['service_location'] ?? '' ) );
		$shipping = $at_customer ? $region( $body['service_address'] ?? array() ) : null;
		$billing = $at_customer && ! empty( $body['billing_same_as_service'] )
			? $shipping : $region( $body['billing_address'] ?? array() );
		$address = \FluentCart\App\Services\Tax\AdminOrderTaxService::resolveAddressForBasis( $basis, $billing, $shipping );
		$taxEnabled = 'yes' === (string) ( $taxSettings['enable_tax'] ?? 'no' );
		// A tax quote without an applicable customer location is misleading.
		// Show "address needed", not an apparently final zero-tax amount.
		$missingTaxAddress = $taxEnabled && '' === (string) ( $address['country'] ?? '' );
		$taxItems = array();
		foreach ( (array) $priced['items'] as $item ) {
			$taxItems[] = array(
				'post_id' => (int) ( $item['post_id'] ?? 0 ),
				'object_id' => (int) ( $item['object_id'] ?? 0 ),
				'quantity' => (int) ( $item['quantity'] ?? 1 ),
				'subtotal' => (int) ( $item['unit_price'] ?? 0 ) * (int) ( $item['quantity'] ?? 1 ),
				'discount_total' => (int) ( $item['discount_total'] ?? 0 ) + (int) ( $item['manual_discount'] ?? 0 ),
				'other_info' => (array) ( $item['other_info'] ?? array() ),
			);
		}
		$tax = $missingTaxAddress ? array() : \FluentCart\App\Services\Tax\AdminOrderTaxService::calculate( $taxItems, $address, $taxSettings );
		$subtotal = max( 0, (int) $priced['subtotal'] );
		$taxTotal = max( 0, (int) ( $tax['tax_total'] ?? 0 ) );
		$extraTax = max( 0, (int) ( $tax['exclusive_tax_total'] ?? 0 ) );
		$taxLines = array();
		foreach ( (array) ( $tax['tax_lines'] ?? array() ) as $row ) {
			$taxLines[] = array(
				'label' => sanitize_text_field( (string) ( $row['label'] ?? 'Tax' ) ),
				'rate' => (float) ( $row['rate_percent'] ?? 0 ),
				'amount_minor' => (int) ( $row['tax_amount'] ?? 0 ),
			);
		}
		return rest_ensure_response( array(
			'subtotal_minor' => $subtotal,
			'discount_minor' => $loyalty_discount,
			'referral_discount_minor' => $referral_discount,
			'referral_status' => $referral_status,
			'referral_message' => $referral_message,
			'tax_minor' => $taxTotal,
			'extra_tax_minor' => $extraTax,
			'total_minor' => max( 0, (int) $priced['total'] + $extraTax ),
			'tax_lines' => $taxLines,
			'tax_enabled' => $taxEnabled,
			'address_needed' => $missingTaxAddress,
			'tax_included' => 'included' === (string) ( $taxSettings['tax_inclusion'] ?? '' ),
			'basis' => $basis,
			'has_estimate' => $estimate,
			'complimentary_services' => $complimentary,
		) );
	}

	/**
	 * What a verified customer's rewards would do to THIS cart: balance, what it earns, vouchers and points limits.
	 * Display only. The booking recomputes every figure and never trusts these.
	 */
	public static function loyalty_quote( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'loyalty_quote', 90, MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body  = (array) $req->get_json_params();
		$items = (array) ( $body['items'] ?? array() );
		if ( ! $items || count( $items ) > 25 ) {
			return new \WP_Error( 'invalid_items', __( 'Select available services first.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$resolver = new LineResolver();
		$lines    = array();
		foreach ( $items as $item ) {
			$line = $resolver->resolve( is_array( $item ) ? $item : array() );
			if ( is_wp_error( $line ) ) {
				return new \WP_Error( $line->get_error_code(), $line->get_error_message(), array( 'status' => 400 ) );
			}
			$lines[] = $line;
		}
		$cart_kind = SubscriptionCartRules::classify( $lines );
		if ( is_wp_error( $cart_kind ) ) {
			return new \WP_Error( $cart_kind->get_error_code(), $cart_kind->get_error_message(), array( 'status' => 400 ) );
		}
		$ctx = \HVACB\Loyalty\BookingLoyalty::context( (string) ( $body['email'] ?? '' ) );
		if ( ! $ctx['verified'] ) {
			// An owner-authorized team member typing a booking gets the same rewards
			// listing (balance, usable points, vouchers) the customer would see.
			$ctx = \HVACB\Loyalty\BookingLoyalty::staff_context( (string) ( $body['email'] ?? '' ) );
		} elseif ( is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) && current_user_can( 'hvacb_manage_rewards' )
			&& 0 !== strcasecmp( (string) wp_get_current_user()->user_email, (string) $ctx['email'] ) ) {
			$ctx['staff'] = true; // customer-code mode after the customer verified: the staff channel rules apply
		}
		if ( $cart_kind['recurring'] || \HVACB\Booking\EnquiryRules::applies( BookingMath::has_estimate( $lines ), false, BookingService::settings() ) ) {
			$ctx['verified'] = false; // no rewards on a subscription purchase or a price enquiry
		}
		$out = \HVACB\Loyalty\BookingLoyalty::quote( $ctx, $lines, absint( $body['plan_cover_minor'] ?? 0 ), absint( $body['redeem_points'] ?? 0 ), \HVACB\Loyalty\BookingLoyalty::clean_ids( $body['reward_ids'] ?? array() ) );
		$res = rest_ensure_response( $out );
		$res->header( 'Cache-Control', 'private, no-store' );
		return $res;
	}

	/**
	 * Return the requesting person's saved details from FluentCart (name, service
	 * address, billing address), filled out from their own earlier bookings. Bit CRM
	 * is only written to and is never read here. An email string alone never proves
	 * identity, and phone is never accepted.
	 */
	public static function address_prefill( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'booking_address_prefill', 30, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many address requests.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body = (array) $req->get_json_params();
		$email = strtolower( trim( sanitize_email( (string) ( $body['email'] ?? '' ) ) ) );
		if ( ! is_email( $email ) || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter your email address.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$logged = is_user_logged_in() && 0 === strcasecmp( (string) wp_get_current_user()->user_email, $email );
		if ( ! $logged && ! EmailVerification::is_verified( 'booking', $email ) ) {
			return new \WP_Error( 'verification_required', __( 'Verify your own email first to load saved addresses.', 'hvacb' ), array( 'status' => 403 ) );
		}
		// The OTP/login check above is mandatory before any saved detail is returned.
		$saved     = \HVACB\Identity\VerifiedBookingPrefill::read( $email );
		$addresses = (array) ( $saved['addresses'] ?? array() );
		$profile   = (array) ( $saved['profile'] ?? array() );
		// A genuine signed-in portal customer may have WP profile data when
		// FluentCart has no name or phone for them yet.
		if ( $logged && class_exists( '\\HVACB\\Identity\\PortalCustomer' ) ) {
			$portal = \HVACB\Identity\PortalCustomer::current();
			if ( $portal && 0 === strcasecmp( (string) $portal['email'], $email ) ) {
				$personal = \HVACB\Identity\PortalCustomer::profile( $portal );
				if ( empty( $profile['name'] ) ) { $profile['name'] = (string) ( $personal['name'] ?? '' );
				}
				if ( empty( $profile['phone'] ) ) { $profile['phone'] = (string) ( $personal['phone'] ?? '' );
				}
			}
		}
		// Expose only this verified customer's own non-sensitive marketing status.
		// The public OTP route never reveals whether an email is subscribed.
		$marketing = array( 'status' => 'unavailable', 'consent_requested' => false );
		if ( \HVACB\Marketing\MarketingSync::offers_box() ) {
			$status = \HVACB\Marketing\MarketingSync::state_for( $email );
			$marketing = array(
				'status' => (string) ( $status['status'] ?: 'pending' ),
				'consent_requested' => ! empty( $status['consent_requested'] ),
			);
		}
		// First-time referee is a verified customer with no prior successful
		// booking. Never expose another person's booking history by email alone.
		global $wpdb;
		$previous = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_bookings
			 WHERE customer_email = %s AND status NOT IN ('failed','cancelled') AND is_test = 0 AND email_verified = 1", $email
		) );
		$claimed = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}hvacb_referral_attributions
			 WHERE referee_hash = %s AND business_id = %d",
			hash_hmac( 'sha256', $email, wp_salt( 'auth' ) ),
			absint( get_option( 'hvacb_business_id', 1 ) )
		) );
		$referral = array( 'eligible' => $previous === 0 && $claimed === 0 );
		$response = rest_ensure_response( array( 'addresses' => $addresses, 'saved' => \HVACB\Account\AccountRules::saved_addresses( \HVACB\Identity\VerifiedBookingPrefill::store_addresses( $email ) ), 'profile' => $profile, 'marketing' => $marketing, 'referral' => $referral ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/** Staff typing a booking: has this phone or email booked before? Team only; answers with the last details used. */
	public static function customer_match( $req ) {
		if ( ! RateLimiter::hit( 'customer_match', 120, 60 ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'hvacb' ), array( 'status' => 429 ) );
		}
		global $wpdb;
		$body  = (array) $req->get_json_params();
		$email = strtolower( trim( (string) ( $body['email'] ?? '' ) ) );
		$email = is_email( $email ) && ! \HVACB\Booking\BookingRules::is_sentinel( $email ) ? $email : '';
		$phone = \HVACB\Support\PhoneNormalizer::normalize( (string) ( $body['phone'] ?? '' ) );
		if ( '' === $email && '' === $phone ) {
			return rest_ensure_response( array( 'match' => null ) );
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT customer_name, customer_email, customer_phone, service_address, status, is_test, created_at FROM {$wpdb->prefix}hvacb_bookings WHERE (customer_email = %s AND %s <> '') OR (customer_phone = %s AND %s <> '') ORDER BY id DESC LIMIT 50",
			$email, $email, $phone, $phone
		), ARRAY_A ) ?: array();
		$res = rest_ensure_response( array( 'match' => \HVACB\Booking\CustomerMatch::summarise( $rows, $email, $phone ) ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** The active team profile linked to the signed-in WordPress user, or 0. */
	public static function my_staff_id(): int {
		global $wpdb;
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE wordpress_user_id = %d AND status = 'active' LIMIT 1", $uid ) );
	}

	public static function staff() {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY name", ARRAY_A ) ?: array();
		return rest_ensure_response( array( 'staff' => array_map( static function ( $r ) { return array( 'id' => (int) $r['id'], 'name' => $r['name'] ); }, $rows ) ) );
	}

	/** Open times for a date. With "any" team member, times are merged across everyone free then. */
	public static function slots( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'slots', 120, 60 ) ) { return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body = (array) $req->get_json_params();
		$items = is_array( $body['items'] ?? null ) ? $body['items'] : json_decode( (string) $req['items'], true );
		if ( ! is_array( $items ) || ! $items || count( $items ) > 20 ) { return new \WP_Error( 'invalid_items', __( 'Choose at least one service.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$resolver = new LineResolver();
		$lines    = array();
		foreach ( $items as $sel ) {
			$line = $resolver->resolve( (array) $sel );
			if ( is_wp_error( $line ) ) { return new \WP_Error( $line->get_error_code(), $line->get_error_message(), array( 'status' => 400 ) );
			}
			$lines[] = $line;
		}
		$cart_kind = SubscriptionCartRules::classify( $lines );
		if ( is_wp_error( $cart_kind ) ) { return new \WP_Error( $cart_kind->get_error_code(), $cart_kind->get_error_message(), array( 'status' => 400 ) );
		}
		if ( $cart_kind['recurring'] ) { return new \WP_Error( 'subscription_no_visit_slot', __( 'Purchase a subscription first; book a service appointment separately.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$lines = self::priced_lines_with_gift( $lines, (string) ( $body['email'] ?? '' ), $resolver, $cart_kind );
		$date     = (string) ( $body['date'] ?? $req['date'] );
		$duration = BookingMath::duration( $lines );
		$svc      = new AvailabilityService();
		$wanted   = absint( $body['staff'] ?? $req['staff'] );
		global $wpdb;
		$ids = $wanted ? array( $wanted ) : array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY id" ) ?: array() );
		$by_staff = $svc->slots_by_staff( $ids, $date, $duration );
		$union    = StaffPicker::union( $by_staff );
		$slots    = array();
		foreach ( $union as $time => $who ) { $slots[] = $wanted ? array( 'time' => $time ) : array( 'time' => $time, 'available' => count( $who ) );
		}
		return rest_ensure_response( array(
			'date' => $date, 'duration' => $duration, 'slots' => $slots,
			'complimentary_services' => array_values( array_map( static function ( $line ) {
				return array( 'variation_id' => (int) $line['variant_id'], 'name' => (string) $line['name'],
					'duration_minutes' => (int) $line['duration_minutes'] );
			}, array_filter( $lines, static function ( $line ) { return ! empty( $line['complimentary'] ); } ) ) ),
		) );
	}

	public static function otp_send( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'otp', 10, HOUR_IN_SECONDS ) ) { return new \WP_Error( 'rate_limited', __( 'Too many attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$result = EmailVerification::send( 'booking', (string) $req['email'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function otp_verify( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'otp_verify', 30, HOUR_IN_SECONDS ) ) { return new \WP_Error( 'rate_limited', __( 'Too many attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$result = EmailVerification::verify( 'booking', (string) $req['email'], (string) $req['code'] );
		if ( is_wp_error( $result ) ) { return $result;
		}
		// Customer-only login. Protected WordPress roles may still verify an
		// email for THIS booking, but are never signed in by a booking code.
		$login = \HVACB\Identity\BookingCustomerLogin::after_verified( (string) $req['email'] );
		return rest_ensure_response( array_merge( $result, $login ) );
	}

	public static function create( \WP_REST_Request $req ) {
		$body        = (array) $req->get_json_params();
		$staff_entry = ! empty( $body['staff_entry'] ) && is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' );

		// A front desk shares one shop IP and legitimately records many bookings in a
		// day, so an authorized team member is limited per account and generously.
		// Guests keep the strict shared-IP limit against abuse.
		if ( $staff_entry ) {
			if ( ! RateLimiter::hit( 'bkstaff' . get_current_user_id(), 180, HOUR_IN_SECONDS ) ) {
				return new \WP_Error( 'rate_limited', __( 'This account has placed an unusually high number of bookings this hour. Please wait a few minutes and try again.', 'hvacb' ), array( 'status' => 429 ) );
			}
		} elseif ( ! RateLimiter::hit( 'booking', 10, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many booking attempts. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}

		$email       = strtolower( trim( (string) ( $body['customer_email'] ?? '' ) ) );
		$real_email  = '' !== $email && ! \HVACB\Booking\BookingRules::is_sentinel( $email );

		// A guest proves the email with the one-time code. Staff and logged-in owners of that email skip it.
		$logged_in_owner = is_user_logged_in() && ! $staff_entry && $real_email && strtolower( wp_get_current_user()->user_email ) === $email;
		$verified        = $logged_in_owner || ( $real_email && EmailVerification::is_verified( 'booking', $email ) );
		if ( ! $staff_entry && ! $verified ) { return new \WP_Error( 'email_not_verified', __( 'Please confirm your email address with the code we sent.', 'hvacb' ), array( 'status' => 403 ) );
		}
		// A customer can type their emailed booking code at the counter too: that
		// verifies this email for a staff booking exactly as it does online.
		if ( $staff_entry && $real_email && EmailVerification::is_verified( 'booking', $email ) ) {
			$verified = true;
		}

		// A phone number may legitimately be shared. Never disclose another
		// customer's existence to a public caller or block a verified email
		// because the phone appeared on a different booking. Customer/order/CRM
		// identity is resolved from verified email, never a phone-only match.

		// How the customer will pay. Checked before anything is booked; staff record payments themselves.
		$pay = '';
		if ( ! $staff_entry ) {
			$pay = ( '' === trim( (string) ( $body['payment_method'] ?? '' ) ) && PaymentChoice::zero_due( $body, $email ) )
				? '' : PaymentChoice::validate( (string) ( $body['payment_method'] ?? '' ), (array) ( $body['items'] ?? array() ) );
			if ( is_wp_error( $pay ) ) { return $pay;
			}
		}

		$pay_choice = 'full';
		if ( ! $staff_entry ) {
			$pay_choice = PaymentChoice::validate_intent(
				$pay, sanitize_key( (string) ( $body['payment_choice'] ?? 'full' ) ),
				$body['partial_amount'] ?? null
			);
			if ( is_wp_error( $pay_choice ) ) { return $pay_choice;
			}
		}

		// Team advance booking: the payment plan the customer agreed to (UPI, bank transfer or pay at the visit,
		// full or an advance). Checked exactly as for a customer; it records intent only, never money received.
		$staff_plan = false;
		if ( $staff_entry && ! in_array( sanitize_key( (string) ( $body['entry_state'] ?? '' ) ), array( 'walk_in', 'done' ), true )
			&& '' !== trim( (string) ( $body['payment_method'] ?? '' ) ) ) {
			$plan_method = PaymentChoice::validate( (string) $body['payment_method'], (array) ( $body['items'] ?? array() ) );
			if ( is_wp_error( $plan_method ) ) { return $plan_method;
			}
			if ( \HVACB\Payments\PaymentRules::ONLINE === $plan_method ) {
				return new \WP_Error( 'invalid_payment_method', __( 'Choose UPI, bank transfer or pay at the visit for a team booking.', 'hvacb' ), array( 'status' => 400 ) );
			}
			$plan_choice = PaymentChoice::validate_intent( $plan_method, sanitize_key( (string) ( $body['payment_choice'] ?? 'full' ) ), $body['partial_amount'] ?? null );
			if ( is_wp_error( $plan_choice ) ) { return $plan_choice;
			}
			$pay        = $plan_method;
			$pay_choice = $plan_choice;
			$staff_plan = '' !== $pay;
		}

		// Benefits on a team booking (points, vouchers, a service plan) need the
		// authorization the owner chose under Team: the customer's emailed code,
		// or the standing "trust my team" setting. A single-use staff-redemption
		// token (exact points + cart + email) is still honoured.
		$staff_points_user = 0;
		if ( $staff_entry && ( absint( $body['redeem_points'] ?? 0 ) > 0 || ! empty( $body['reward_ids'] ) || absint( $body['plan_entitlement_id'] ?? 0 ) > 0 ) ) {
			$token = sanitize_text_field( (string) ( $body['staff_redemption_token'] ?? '' ) );
			if ( absint( $body['redeem_points'] ?? 0 ) > 0 && '' !== $token ) {
				$staff_points_user = \HVACB\Loyalty\StaffRedemptionAuth::claim(
					$token, $email, absint( $body['redeem_points'] ), (array) ( $body['items'] ?? array() ),
					get_current_user_id()
				);
				if ( is_wp_error( $staff_points_user ) ) { return $staff_points_user;
				}
				$verified = true; // Customer directly authorized this staff redemption by email OTP.
			} elseif ( \HVACB\Loyalty\StaffBenefits::authorized( $real_email ? $email : '' ) ) {
				if ( absint( $body['redeem_points'] ?? 0 ) > 0 || ! empty( $body['reward_ids'] ) ) {
					if ( ! current_user_can( 'hvacb_manage_rewards' ) ) {
						return new \WP_Error( 'rewards_not_permitted', __( 'Your account is not allowed to apply rewards.', 'hvacb' ), array( 'status' => 403 ) );
					}
					$staff_points_user = $real_email ? (int) ( new CustomerDirectory() )->user_id_for_email( $email ) : 0;
					if ( $staff_points_user < 1 ) {
						return new \WP_Error( 'customer_account_missing', __( 'No rewards account exists for this customer email yet.', 'hvacb' ), array( 'status' => 409 ) );
					}
				}
			} else {
				return new \WP_Error( 'customer_authorization_required', __( 'Ask the customer to verify their email with the code we send them before applying rewards or a plan to this booking.', 'hvacb' ), array( 'status' => 403 ) );
			}
		}
		$user_id = (int) $staff_points_user;
		if ( ! $staff_entry && $verified && $real_email ) {
			$user_id = $logged_in_owner ? get_current_user_id() : (int) ( new CustomerDirectory() )->user_id_for_email( $email );
		}
		// A referral is a claim against the verified customer's first paid
		// booking, not a generic visit/sign-up reward. Validate BEFORE checkout.
		$referral_code = ! $staff_entry && ! empty( $body['referral_code'] )
			? sanitize_text_field( (string) $body['referral_code'] ) : '';
		$existing_referral_booking = null;
		if ( '' !== $referral_code ) {
			$key = sanitize_text_field( (string) ( $body['idempotency_key'] ?? '' ) );
			$previous = '' !== $key ? ( new BookingRepository() )->find_by_idempotency_key( $key ) : null;
			if ( $previous && strtolower( (string) $previous['customer_email'] ) === $email &&
				\HVACB\Growth\ReferralAttribution::already_captured( (int) $previous['id'], $referral_code ) ) {
				$existing_referral_booking = (int) $previous['id'];
			}
			$referral_result = $existing_referral_booking ?: \HVACB\Growth\ReferralAttribution::validate( $referral_code, $email );
			if ( is_wp_error( $referral_result ) ) {
				return new \WP_Error( $referral_result->get_error_code(), $referral_result->get_error_message(), array( 'status' => 400 ) );
			}
		}
		if ( '' !== $referral_code ) {
			// The friend must actually receive a native discount on THIS order,
			// not merely give a referrer credit. Quote the trusted FluentCart lines
			// before reserving a slot or creating the order.
			$resolver = new \HVACB\Catalogue\LineResolver();
			$referral_lines = array();
			foreach ( (array) ( $body['items'] ?? array() ) as $choice ) {
				$line = $resolver->resolve( (array) $choice );
				if ( is_wp_error( $line ) ) { return $line;
				}
				$referral_lines[] = $line;
			}
			$referral_kind = \HVACB\Commerce\SubscriptionCartRules::classify( $referral_lines );
			if ( is_wp_error( $referral_kind ) ) { return $referral_kind;
			}
			if ( ! $referral_kind['recurring'] ) {
				$referral_lines = \HVACB\Loyalty\FirstBookingOffer::append(
					$referral_lines, $email, $resolver, false, false
				);
			}
			$other = absint( $body['redeem_points'] ?? 0 ) > 0 ||
				! empty( $body['reward_ids'] ) || ! empty( $body['plan_entitlement_id'] ) ? 1 : 0;
			if ( ! \HVACB\Growth\ReferralCheckoutDiscount::eligible(
				$referral_code, $email, $referral_lines, 0, $other
			) ) {
				return new \WP_Error( 'referral_discount_unavailable',
					'Your referral benefit cannot be combined with another offer or this selection. Remove the referral code or update your services.',
					array( 'status' => 409 ) );
			}
		}
		$data = array_intersect_key( $body, array_flip( array(
			'customer_name', 'customer_email', 'customer_phone', 'customer_alt_phone', 'booking_mode', 'items', 'staff_id',
			'appointment_date', 'appointment_start_time', 'service_location', 'service_address', 'billing_same_as_service', 'billing_address', 'redeem_points', 'plan_entitlement_id', 'plan_units', 'marketing_opt_in', 'idempotency_key', 'reward_ids',
		) ) );
		// Internal value: already validated above against the native-backed
		// allowlist; never copy the raw browser payment_method into an order note.
		$data['_validated_payment_method'] = $pay;
		// Only an OTP-verified customer may carry a validated referral into
		// native order pricing. Browser-supplied internal keys are never copied.
		$data['_validated_referral_code'] = $referral_code;
		$data['_validated_payment_choice'] = $pay_choice;
		// Team entry state: 'advance' (default), 'walk_in' (happening now) or 'done' (already served).
		// 'done' records the visit and completes it in one step; the customer is then sent only the
		// completion, invoice and points emails, never a booking confirmation or a reminder.
		$entry_state  = $staff_entry ? sanitize_key( (string) ( $body['entry_state'] ?? '' ) ) : '';
		$entry_state  = in_array( $entry_state, array( 'walk_in', 'done' ), true ) ? $entry_state : '';
		$service_date = '';
		if ( 'done' === $entry_state ) {
			$service_date = sanitize_text_field( (string) ( $body['service_date'] ?? '' ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $service_date ) || $service_date > wp_date( 'Y-m-d' ) ) {
				return new \WP_Error( 'invalid_service_date', __( 'Choose the date the service was done. It cannot be in the future.', 'hvacb' ), array( 'status' => 400 ) );
			}
		}
		// Back-dating limit: a technician's own login may record visits only a few days back; managers and owners any.
		if ( 'done' === $entry_state && class_exists( '\\HVACB\\Admin\\Bookings\\Scope' ) && \HVACB\Admin\Bookings\Scope::is_team_member() ) {
			$limit = max( 0, (int) apply_filters( 'hvacb_staff_backdate_days', (int) get_option( 'hvacb_backdate_days', 7 ) ) );
			$age   = (int) floor( ( strtotime( wp_date( 'Y-m-d' ) ) - strtotime( $service_date ) ) / DAY_IN_SECONDS );
			if ( $age > $limit ) {
				return new \WP_Error( 'backdate_limit', sprintf( __( 'You can record a finished visit up to %d days back. Ask a manager to enter older visits.', 'hvacb' ), $limit ), array( 'status' => 403 ) );
			}
		}
		// Money the team already received at entry: nothing yet, part, or full. Recorded on the order after it exists.
		$recv = $staff_entry ? sanitize_key( (string) ( $body['payment_received'] ?? '' ) ) : '';
		$recv = in_array( $recv, array( 'none', 'partial', 'full' ), true ) ? $recv : '';
		$recv_method = '';
		$recv_minor  = 0;
		if ( 'done' === $entry_state && '' === $recv ) {
			return new \WP_Error( 'payment_choice_required', __( 'Say whether the customer has paid: nothing yet, part, or in full.', 'hvacb' ), array( 'status' => 400 ) );
		}
		if ( in_array( $recv, array( 'partial', 'full' ), true ) ) {
			if ( ! current_user_can( 'hvacb_manage_payments' ) ) {
				return new \WP_Error( 'payment_not_permitted', __( 'Your account cannot record payments. Choose "Nothing yet" and ask a manager to record it.', 'hvacb' ), array( 'status' => 403 ) );
			}
			$methods = array( 'cash' => 'offline_payment', 'upi' => 'upi_manual', 'bank' => 'bank_transfer', 'other' => 'other' );
			$recv_method = $methods[ sanitize_key( (string) ( $body['payment_received_method'] ?? '' ) ) ] ?? '';
			if ( '' === $recv_method ) {
				return new \WP_Error( 'payment_method_required', __( 'Choose how the customer paid: cash, UPI, bank or other.', 'hvacb' ), array( 'status' => 400 ) );
			}
			if ( 'partial' === $recv ) {
				$amt = $body['payment_amount'] ?? null;
				if ( ! is_numeric( $amt ) || (float) $amt <= 0 ) {
					return new \WP_Error( 'invalid_advance', __( 'Enter the amount received, greater than zero.', 'hvacb' ), array( 'status' => 400 ) );
				}
				$recv_minor = (int) round( (float) $amt * pow( 10, Currency::decimals() ) );
			}
		}
		// Duplicate guard: the same customer, services and entry within ten minutes is almost always a double tap.
		if ( $staff_entry ) {
			$dup_key = 'hvacb_dup_' . md5( strtolower( $email ) . '|' . \HVACB\Support\PhoneNormalizer::normalize( (string) ( $body['customer_phone'] ?? '' ) ) . '|' . wp_json_encode( $body['items'] ?? array() ) . '|' . $entry_state . '|' . $service_date . '|' . (string) ( $body['appointment_date'] ?? '' ) . (string) ( $body['appointment_start_time'] ?? '' ) );
			if ( get_transient( $dup_key ) && empty( $body['confirm_duplicate'] ) ) {
				return new \WP_Error( 'possible_duplicate', __( 'A booking like this was just entered for the same customer and services. Enter it again only if it is a separate visit.', 'hvacb' ), array( 'status' => 409 ) );
			}
		}
		// Who did / will do the work. Optional. A finished visit with nobody named stays unassigned (it must not be
		// handed to whoever is least busy), except that a technician's own login records it under their own name so
		// they can see it afterwards.
		$data['_no_auto_assign'] = 'done' === $entry_state ? 1 : 0;
		if ( 'done' === $entry_state && ! absint( $data['staff_id'] ?? 0 ) && class_exists( '\\HVACB\\Admin\\Bookings\\Scope' ) && \HVACB\Admin\Bookings\Scope::is_team_member() ) {
			$data['staff_id'] = self::my_staff_id();
		}
		// A finished visit gets no booking confirmation. The notice log is the one place every booking email and
		// every automation announcement is claimed first, so marking these kinds as already handled silences both the
		// email and the hvacb_booking_event announcement for THIS booking only. All other bookings are untouched.
		$quiet_kinds = array();
		if ( 'done' === $entry_state ) {
			$quiet_kinds = array( 'enquiry_received', 'request_received', 'confirmed' );
			if ( 'full' === $recv ) {
				$quiet_kinds[] = 'payment_received'; // paid in full at entry: the invoice already shows it
			}
		}
		$quiet = static function ( $b ) use ( $quiet_kinds ) {
			global $wpdb;
			if ( ! is_array( $b ) || empty( $b['id'] ) ) {
				return;
			}
			foreach ( $quiet_kinds as $kind ) {
				$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}hvacb_notice_log (booking_id, kind, sent_at) VALUES (%d, %s, %s)", (int) $b['id'], $kind, current_time( 'mysql', true ) ) );
			}
		};
		if ( $quiet_kinds ) {
			add_action( 'hvacb_booking_created', $quiet, 10, 1 );
		}
		$booking = ( new BookingService() )->create( $data, array(
			'staff_entry' => $staff_entry, 'actor_user_id' => get_current_user_id(), 'user_id' => $user_id, 'email_verified' => $verified,
		) );
		if ( is_wp_error( $booking ) ) {
			remove_action( 'hvacb_booking_created', $quiet, 10 );
			$status = in_array( $booking->get_error_code(), array( 'slot_unavailable', 'slot_busy', 'first_booking_busy' ), true ) ? 409 : 400;
			return new \WP_Error( $booking->get_error_code(), $booking->get_error_message(), array( 'status' => $status ) );
		}
		// Do not turn a valid native order into a fake booking failure if this
		// secondary attribution write cannot complete; reconciliation can review.
		$referral_recorded = '' !== $referral_code &&
			( \HVACB\Growth\ReferralAttribution::already_captured( (int) $booking['id'], $referral_code )
			  || \HVACB\Growth\ReferralAttribution::capture( (int) $booking['id'], $email, $referral_code ) );
		if ( '' !== $referral_code && ! $referral_recorded ) {
			// Booking/order may already be paid. Never lie to the customer or
			// resubmit the native order; surface the referral to an owner for review.
			do_action( 'hvacb_needs_decision', (int) $booking['id'], 'referral_attribution_missing' );
		}
		if ( $verified && ! $logged_in_owner ) { EmailVerification::consume( 'booking', $email );
		}
		// Benefits a team member applied are part of the booking's own record.
		if ( $staff_entry ) {
			\HVACB\Loyalty\StaffBenefits::log_applied( (array) $booking, get_current_user_id() );
		}

		// FluentCart may include tax or discounts absent from the catalogue subtotal.
		// Reconcile the newly linked native order BEFORE calculating the chosen advance and returning the amount to
		// the customer for UPI/bank payment. OrderCreated fires before the HVACB
		// link is populated, so the normal event handler can miss this first sync.
		$link = ( new BookingRepository() )->order_link( (int) $booking['id'] );
		if ( $link && (int) ( $link['order_id'] ?? 0 ) > 0 ) {
			try {
				OrderReactions::reconcile( (int) $link['order_id'] );
				$booking = ( new BookingRepository() )->find( (int) $booking['id'] ) ?: $booking;
			} catch ( \Throwable $e ) {
				// Booking and order already exist. The existing reconciliation sweep
				// retries failures; do not return a false booking failure and provoke
				// a duplicate order from the customer.
			}
		}

		// The native subscription created by FluentCart is authoritative.
		// Provide only minimal subscription metadata to this verified booking
		// requester, with no separate HVACB recurring-payment record.
		$subscription = null;
		if ( $link && (int) ( $link['order_id'] ?? 0 ) > 0 && class_exists( '\\FluentCart\\App\\Models\\Subscription' ) ) {
			$native = \FluentCart\App\Models\Subscription::query()->where( 'parent_order_id', (int) $link['order_id'] )->first();
			if ( $native ) {
				$subscription = array(
					'id' => (int) $native->id, 'status' => (string) $native->status,
					'interval' => (string) $native->billing_interval,
					'next_billing_date' => (string) $native->next_billing_date,
				);
			}
		}

		$payment_error = '';
		if ( $staff_entry ) {
			set_transient( $dup_key, 1, 10 * MINUTE_IN_SECONDS );
		}
		// A team booking whose customer says they have paid the UPI or bank plan: reported below like the customer's own "I have paid". It is never recorded as money here.
		$plan_received = ! empty( $staff_plan ) && ! empty( $body['plan_received'] );
		if ( in_array( $recv, array( 'partial', 'full' ), true ) && empty( $booking['is_enquiry'] ) ) {
			$due = max( 0, (int) $booking['total_minor'] - (int) $booking['paid_minor'] );
			$amount = 'full' === $recv ? $due : min( $recv_minor, $due );
			if ( $amount < 1 ) {
				$payment_error = __( 'Nothing is owed on this booking, so no payment was recorded.', 'hvacb' );
			} else {
				$paid = \HVACB\Payments\PaymentReview::record_received( (int) $booking['id'], $amount, $recv_method, get_current_user_id() );
				if ( is_wp_error( $paid ) ) {
					$payment_error = $paid->get_error_message();
				}
				$booking = ( new BookingRepository() )->find( (int) $booking['id'] ) ?: $booking;
			}
		}
		$completion_error = '';
		if ( 'done' === $entry_state && empty( $booking['is_enquiry'] ) ) {
			if ( 'requested' === ( $booking['confirmation_status'] ?? '' ) ) {
				\HVACB\Booking\BookingLifecycle::run( (int) $booking['id'], 'confirm' );
			}
			$done = \HVACB\Booking\BookingLifecycle::complete( (int) $booking['id'], $service_date );
			if ( is_wp_error( $done ) ) {
				$completion_error = $done->get_error_message();
			}
			$booking = ( new BookingRepository() )->find( (int) $booking['id'] ) ?: $booking;
		}
		if ( $quiet_kinds ) {
			remove_action( 'hvacb_booking_created', $quiet, 10 );
		}
		$booking = PaymentChoice::record( $booking, $pay, $pay_choice, $body['partial_amount'] ?? null, null !== $subscription );
		// A team booking follows the owner's Payments settings exactly like a customer's: the unpaid hold, and what happens to a report.
		$plan_reported = false;
		if ( $plan_received && empty( $booking['is_enquiry'] ) ) {
			$rep = PaymentChoice::report_by_team( (int) $booking['id'], get_current_user_id() );
			if ( is_wp_error( $rep ) ) {
				$payment_error = $rep->get_error_message();
			} else {
				$plan_reported = true;
			}
			$booking = ( new BookingRepository() )->find( (int) $booking['id'] ) ?: $booking;
		}

		// Team advance booking: show the agreed plan on the confirmation. Only what the screen needs; no payment details.
		$plan_view = null;
		if ( ! empty( $staff_plan ) ) {
			$plan_sum = PaymentChoice::summary( $booking );
			if ( $plan_sum ) {
				$plan_view = array_intersect_key( $plan_sum, array_flip( array( 'method', 'choice', 'paying_now', 'remaining_after_confirmation' ) ) );
			}
		}

		return new \WP_REST_Response( array(
			'referral_recorded' => $referral_recorded,
			'reference' => $booking['booking_id'],
			'status'    => 'requested' === $booking['confirmation_status'] ? 'requested' : 'confirmed',
			'when'      => $booking['appointment_date'] ? $booking['appointment_date'] . ' ' . substr( (string) $booking['appointment_start_time'], 0, 5 ) : '',
			'enquiry'   => ! empty( $booking['is_enquiry'] ),
			'total'     => Currency::format( (int) $booking['total_minor'], $booking['currency'] ),
			'tax'       => Currency::format( (int) $booking['tax_minor'], $booking['currency'] ),
			'paid'      => Currency::format( (int) $booking['paid_minor'], $booking['currency'] ),
			'balance'   => Currency::format( max( 0, (int) $booking['total_minor'] - (int) $booking['paid_minor'] ), $booking['currency'] ),
			'payment'   => $staff_entry ? null : PaymentChoice::summary( $booking ),
			'payment_adjusted' => 'partial' === $pay_choice && 'partial' !== (string) ( $booking['payment_choice'] ?? 'full' ),
			'subscription' => $subscription,
			'plan' => $plan_view,
			'plan_reported' => $plan_reported,
			'entry_state' => $entry_state,
			'completed' => 'completed' === ( $booking['fulfilment_status'] ?? '' ),
			'completion_error' => $completion_error,
			'payment_error' => $payment_error,
		), 201 );
	}
}
