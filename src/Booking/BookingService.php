<?php
namespace HVACB\Booking;

use HVACB\Availability\AvailabilityService;
use HVACB\Availability\SlotLock;
use HVACB\Availability\StaffPicker;
use HVACB\Catalogue\LineResolver;
use HVACB\Commerce\OrderAdapter;
use HVACB\Commerce\OrderException;
use HVACB\Commerce\OrderLinkStore;
use HVACB\Commerce\OrderRequest;
use HVACB\Commerce\SubscriptionCartRules;
use HVACB\Core\BusinessContext;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\Services as Loyalty;
use HVACB\Plans\EntitlementStore;
use HVACB\Plans\PlanService;
use HVACB\Support\Currency;
use HVACB\Support\PhoneNormalizer;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * Creates one booking and its one FluentCart order.
 *
 * Order of work (each step can fail closed):
 *  1 validate  2 replay by idempotency key  3 resolve lines from the catalogue
 *  4 under the staff/day lock: re-check the slot, insert the booking as 'pending'
 *  5 spend points + attach rewards + create the order (points go back if it fails)
 *  6 mark the booking 'success' and announce `hvacb_booking_created`.
 * Tax, final total and payment arrive later from the native order via events.
 */
class BookingService {

	/** @var BookingRepository */ private $repo;
	/** @var OrderAdapter */ private $orders;
	/** @var AvailabilityService */ private $availability;
	/** @var LineResolver */ private $resolver;

	public function __construct( $repo = null, $orders = null, $availability = null, $resolver = null ) {
		$this->repo         = $repo ?: new BookingRepository();
		$this->orders       = $orders ?: new OrderAdapter( new OrderLinkStore() );
		$this->availability = $availability ?: new AvailabilityService();
		$this->resolver     = $resolver ?: new LineResolver();
	}

	public static function settings(): array {
		$s = get_option( 'hvacb_booking', array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'require_staff'    => ! empty( $s['require_staff'] ),
			'require_postcode' => ! empty( $s['require_postcode'] ),
			'enquiry_estimates' => ! empty( $s['enquiry_estimates'] ),
			'enquiry_team'     => ! empty( $s['enquiry_team'] ),
			'show_duration'    => ServiceTime::shown( $s ),
		);
	}

	/**
	 * @param array $data  Customer, items, schedule (client input, never prices).
	 * @param array $ctx   staff_entry (bool), actor_user_id, user_id (verified portal user, 0 = guest)
	 * @return array|\WP_Error booking row
	 */
	public function create( array $data, array $ctx = array() ) {
		$email = strtolower( trim( (string) ( $data['customer_email'] ?? '' ) ) );
		return \HVACB\Loyalty\FirstBookingOffer::with_customer_lock( $email, function () use ( $data, $ctx ) {
			return $this->create_under_customer_lock( $data, $ctx );
		} );
	}

	private function create_under_customer_lock( array $data, array $ctx ) {
		$staff_entry = ! empty( $ctx['staff_entry'] );
		$data['_staff_entry'] = $staff_entry ? 1 : 0; // never trust a client-sent flag
		$cfg = self::settings();
		$mode = Assignment::mode();
		$customer_named = ! $staff_entry && AssignmentRules::CUSTOMER === $mode && absint( $data['staff_id'] ?? 0 ) > 0;
		if ( ! $staff_entry && AssignmentRules::CUSTOMER !== $mode ) {
			$data['staff_id'] = 0; // only "customer chooses" lets the booking form name a team member
		}
		$tax = class_exists( '\\FluentCart\\App\\Modules\\Tax\\TaxModule' )
			? ( new \FluentCart\App\Modules\Tax\TaxModule() )->getSettings() : array();

		$bad = BookingRules::validate( $data, array(
			'locations'        => \HVACB\Core\BusinessConfiguration::service_locations(),
			'require_staff'    => $cfg['require_staff'] && ! $staff_entry && AssignmentRules::CUSTOMER === $mode && ! Assignment::allows_any_choice(),
			'require_postcode' => $cfg['require_postcode'],
			'tax_enabled' => 'yes' === (string) ( $tax['enable_tax'] ?? 'no' ),
			'tax_basis' => (string) ( $tax['tax_calculation_basis'] ?? 'shipping' ),
			'phone_valid'      => array( PhoneNormalizer::class, 'is_valid' ),
		) );
		if ( $bad ) { return new \WP_Error( $bad[0], $bad[1] );
		}

		$key = sanitize_text_field( (string) ( $data['idempotency_key'] ?? '' ) );
		if ( '' !== $key && ( $dup = $this->repo->find_by_idempotency_key( $key ) ) ) {
			// A pay-now placeholder replays like a finished booking: the same row, so the
			// customer is shown the same payment step instead of an error.
			if ( in_array( $dup['status'], array( 'success', \HVACB\Payments\OnlineHold::STATUS ), true ) ) { return $dup;
			}
			$link = $this->repo->order_link( (int) $dup['id'] );
			if ( $link && ( (int) ( $link['order_id'] ?? 0 ) > 0 || 'needs_attention' === (string) ( $link['state'] ?? '' ) ) ) {
				return new \WP_Error( 'order_needs_attention', __( 'The store may already have created the order or subscription. Please contact the business rather than placing it again.', 'hvacb' ) );
			}
			return new \WP_Error( 'booking_in_progress', __( 'Your booking is still being created. Please try again later.', 'hvacb' ) );
		}

		// Lines come from the catalogue; a price in the request is ignored.
		$lines = array();
		foreach ( (array) $data['items'] as $sel ) {
			$line = $this->resolver->resolve( (array) $sel );
			if ( is_wp_error( $line ) ) { return $line;
			}
			$lines[] = $line;
		}
		// Native FluentCart 2.2.0 creates only ONE Subscription per admin
		// order. Validate before slot reservation, rewards, customer or order writes.
		$cart_kind = SubscriptionCartRules::classify( $lines );
		if ( is_wp_error( $cart_kind ) ) { return $cart_kind;
		}
		// Native FluentCart counts each successful subscription transaction
		// as one billing cycle; a deposit and balance would count twice.
		if ( $cart_kind['recurring'] && 'partial' === (string) ( $data['_validated_payment_choice'] ?? 'full' ) ) {
			return new \WP_Error( 'subscription_advance_unavailable', __( 'Recurring subscriptions require payment for each billing cycle in full; advances are for one-time bookings only.', 'hvacb' ) );
		}
		$discount_ok = SubscriptionCartRules::validate_discounts( $cart_kind['recurring'], $data );
		if ( is_wp_error( $discount_ok ) ) { return $discount_ok;
		}
		$scheduled = 'scheduled' === $data['booking_mode'];
		if ( $cart_kind['recurring'] && $scheduled ) {
			return new \WP_Error( 'subscription_no_visit_slot', __( 'Purchase the subscription without booking an appointment; book its services separately.', 'hvacb' ) );
		}
		// Pay now: online payment is taken BEFORE the booking exists. The row below is
		// only a placeholder that holds the time (see Payments\OnlineHold); it becomes a
		// real, confirmed booking when the gateway reports payment.
		$method = (string) ( $data['_validated_payment_method'] ?? '' );
		if ( \HVACB\Payments\PaymentRules::ONLINE === $method && $cart_kind['recurring'] ) {
			return new \WP_Error( 'online_unavailable_for_subscription', __( 'Recurring subscriptions cannot be paid for online while booking. Choose another payment method.', 'hvacb' ) );
		}
		$pay_now = \HVACB\Payments\OnlineHold::applies(
			$method, $staff_entry,
			EnquiryRules::applies( BookingMath::has_estimate( $lines ), $staff_entry, $cfg ),
			(bool) $cart_kind['recurring']
		);
		$data['_hold_for_payment'] = $pay_now ? 1 : 0;
		$email = BookingRules::is_sentinel( (string) ( $data['customer_email'] ?? '' ) )
			? '' : strtolower( trim( (string) ( $data['customer_email'] ?? '' ) ) );
		// Same-order free service: resolve from FluentCart BEFORE booking/scheduling.
		if ( ! empty( $ctx['email_verified'] ) || ( $staff_entry && \HVACB\Loyalty\StaffBenefits::authorized( $email ) ) ) {
			$lines = \HVACB\Loyalty\FirstBookingOffer::append(
				$lines, $email, $this->resolver, (bool) $cart_kind['recurring'],
				EnquiryRules::applies( BookingMath::has_estimate( $lines ), $staff_entry, $cfg )
			);
		}
		$duration  = BookingMath::duration( $lines );
		$subtotal  = BookingMath::subtotal( $lines );

		$email =BookingRules::is_sentinel( (string) ( $data['customer_email'] ?? '' ) ) ? '' : strtolower( trim( (string) ( $data['customer_email'] ?? '' ) ) );
		$phone = PhoneNormalizer::normalize( (string) ( $data['customer_phone'] ?? '' ) );
		$alt   = PhoneNormalizer::normalize( (string) ( $data['customer_alt_phone'] ?? '' ) );
		$user  = (int) ( $ctx['user_id'] ?? 0 ); // Nonzero staff user_id only after exact customer OTP redemption authorization.

		$approval_required = \HVACB\Automation\WorkflowPolicies::needs_approval( $data['booking_mode'], $staff_entry );

		$row = array(
			// Stamped rather than left to the column's `DEFAULT 1`, so the booking carries
			// the business its lines, quotes and notices will inherit. On a single-business
			// install this is 1, the same value the default produced.
			'business_id'        => BusinessContext::business_id(),
			'booking_id'         => BookingMath::reference( current_time( 'Y-m-d' ), bin2hex( random_bytes( 4 ) ) ),
			'idempotency_key'    => '' !== $key ? $key : null,
			'status'             => 'pending',
			'booking_mode'       => $data['booking_mode'],
			'source'             => $staff_entry ? 'walk_in' : 'online',
			'created_by'         => $staff_entry ? (int) ( $ctx['actor_user_id'] ?? 0 ) : 0,
			'has_estimate'       => BookingMath::has_estimate( $lines ) ? 1 : 0,
			'marketing_opt_in'   => ( ! $staff_entry && '' !== $email && ! empty( $data['marketing_opt_in'] ) ) ? 1 : 0,
			'is_enquiry'         => EnquiryRules::applies( BookingMath::has_estimate( $lines ), $staff_entry, $cfg ) ? 1 : 0,
			'customer_name'      => sanitize_text_field( (string) $data['customer_name'] ),
			'customer_email'     => $email,
			'customer_phone'     => $phone,
			'customer_alt_phone' => $alt,
			'email_verified'     => ( ! empty( $ctx['email_verified'] ) || ( $staff_entry && '' !== $email && \HVACB\Identity\EmailIdentity::is_verified( $email ) ) ) ? 1 : 0,
			'service_location'   => sanitize_key( (string) ( $data['service_location'] ?? 'business' ) ),
			'service_address'    => isset( $data['service_address'] ) ? wp_json_encode( self::clean_address( $data['service_address'] ) ) : null,
			// Preserve the customer's actual billing choice even for a price enquiry
			// (which has no FluentCart order until its quotation is approved).
			'billing_same_as_service' => ! empty( $data['billing_same_as_service'] ) ? 1 : 0,
			'billing_address'    => ! empty( $data['billing_same_as_service'] ) && 'customer' === (string) ( $data['service_location'] ?? '' )
				? wp_json_encode( self::clean_address( (array) ( $data['service_address'] ?? array() ) ) )
				: ( isset( $data['billing_address'] ) ? wp_json_encode( self::clean_address( (array) $data['billing_address'] ) ) : null ),
			'currency'           => Currency::code(),
			'subtotal_minor'     => $subtotal,
			'total_minor'        => $subtotal, // provisional; tax and discounts are settled from the native order
			// A pay-now booking skips the acceptance step: the customer is paying to book.
			'confirmation_status'=> ( $approval_required && ! $pay_now ) ? 'requested' : 'confirmed',
			'confirmed_at'       => ( $approval_required && ! $pay_now ) ? null : current_time( 'mysql', true ),
		);

		// Who does it. Scheduled bookings choose a person under the slot lock (reserve_scheduled);
		// an immediate job is handed to the least busy person who can do the service when work is automatic.
		// Leaving a booking with nobody on it is normal in every other mode.
		$product_ids = array_values( array_unique( array_filter( array_map( static function ( $l ) {
			return (int) ( $l['product_id'] ?? 0 );
		}, $lines ) ) ) );
		$data['_product_ids']    = $product_ids;
		$data['_customer_named'] = $customer_named ? 1 : 0;
		// A returning customer with a verified email is offered to the team member who first looked after
		// them, when the owner turned that on. It only reorders the candidates: someone who cannot do the
		// service, or is not free, is skipped exactly as before.
		$data['_preferred_staff'] = Assignment::usual_for( $email, ! empty( $row['email_verified'] ) );
		if ( ! $scheduled && ! absint( $data['staff_id'] ?? 0 ) && AssignmentRules::AUTO === $mode && empty( $data['_no_auto_assign'] ) ) {
			$first = Assignment::candidates( $product_ids, (int) $data['_preferred_staff'] );
			if ( $first ) {
				$row['staff_id']     = (int) $first[0];
				$row['staff_source'] = 'auto';
			}
		} elseif ( ! $scheduled && absint( $data['staff_id'] ?? 0 ) > 0 ) {
			// A person named for a booking with no appointment must be active and able to do these services.
			if ( ! in_array( absint( $data['staff_id'] ), array_map( 'intval', Assignment::eligible_ids( $product_ids ) ), true ) ) {
				return new \WP_Error( 'staff_cannot_do', __( 'That team member cannot do these services. Choose someone else.', 'hvacb' ), array( 'status' => 400 ) );
			}
			$row['staff_id']     = absint( $data['staff_id'] );
			$row['staff_source'] = $staff_entry ? 'staff' : 'customer';
		}

		try {
			$booking_id = $scheduled
				? $this->reserve_scheduled( $row, $lines, $data, $duration )
				: $this->repo->create( $row, $lines );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'slot_busy', __( 'This time is being reserved. Please choose another slot.', 'hvacb' ) );
		}
		if ( is_wp_error( $booking_id ) ) { return $booking_id;
		}

		// Reserve verified attribution while holding the SAME per-email lock
		// as booking creation. The DB uniqueness rule now precedes the native
		// order discount, so concurrent first orders cannot claim it twice.
		$referral_code = (string) ( $data['_validated_referral_code'] ?? '' );
		if ( '' !== $referral_code &&
			! \HVACB\Growth\ReferralAttribution::capture( (int) $booking_id, $email, $referral_code ) ) {
			$this->repo->update( (int) $booking_id, array(
				'status' => 'failed', 'idempotency_key' => null,
				'crm_last_error' => 'referral_attribution_unavailable',
			) );
			return new \WP_Error( 'referral_attribution_unavailable',
				'Your referral benefit could not be reserved. Please retry or remove the referral code.' );
		}
		return $this->place_order( (int) $booking_id, $lines, $data, $user, $subtotal, $email, $phone, $ctx );
	}

	/** Step 4: lock the staff/day, re-check the slot, insert. Returns the new id or WP_Error. */
	private function reserve_scheduled( array $row, array $lines, array $data, int $duration ) {
		$date  = (string) $data['appointment_date'];
		$start = (string) $data['appointment_start_time'];
		$av    = AvailabilityService::settings();
		$staff = absint( $data['staff_id'] ?? 0 );
		$mode  = Assignment::mode();
		$by_staff = 'walk_in' === (string) ( $row['source'] ?? '' );
		$products = (array) ( $data['_product_ids'] ?? array() );
		// Everyone who can do these services, least busy first. A person named by the customer or
		// by staff is the only candidate, but only if they can do the service.
		$able = Assignment::eligible_ids( $products );
		if ( $staff ) {
			$pool = in_array( $staff, $able, true ) ? array( $staff ) : array();
		} else {
			// A usual team member (if any, and able) is tried first; the lock loop below falls through to the
			// next person when they are not free at this time.
			$pool = $able ? AssignmentRules::prefer( \HVACB\Team\AssignmentRules::order_by_load( $able, Assignment::load() ), (int) ( $data['_preferred_staff'] ?? 0 ) ) : array();
		}
		if ( ! $pool ) { return new \WP_Error( 'no_staff', __( 'No team member is available for this service.', 'hvacb' ) );
		}
		// When the owner assigns, or the team takes bookings from a shared queue, the slot is held for a suggested
		// person until someone is assigned.
		$held   = in_array( $mode, array( AssignmentRules::OWNER, AssignmentRules::SHARED ), true );
		$source = $by_staff && $staff ? 'staff' : ( $staff && ! $by_staff ? 'customer' : ( $held ? 'suggested' : 'auto' ) );

		// With "any staff" we lock each candidate in turn until one is free.
		foreach ( $pool as $candidate ) {
			$result = SlotLock::with( $candidate, $date, function () use ( $candidate, $date, $start, $duration, $row, $lines, $av, $source ) {
				$free = $this->availability->slots_by_staff( array( $candidate ), $date, $duration );
				$times = array_column( $free[ $candidate ] ?? array(), 'time' );
				if ( ! in_array( $start, $times, true ) ) { return null; // not free for this person
				}
				$window = BookingMath::window( $date, $start, $duration, wp_timezone(), $av['buffer_before'], $av['buffer_after'] );
				return $this->repo->create( array_merge( $row, $window, array( 'staff_id' => $candidate, 'staff_source' => $source ) ), $lines );
			} );
			if ( null !== $result ) { return $result;
			}
		}
		return new \WP_Error( 'slot_unavailable', __( 'That time is no longer available. Please choose another.', 'hvacb' ) );
	}

	/**
	 * Spend the plan the customer chose, if any. The plan covers first; points and rewards then apply to what is left.
	 * Online, only a verified email may use a plan; staff may apply one for the customer. The browser sends only
	 * the entitlement id, never an amount.
	 *
	 * @return array|\WP_Error|null units, cover_minor, entitlement_id; null when no plan was asked for
	 */
	private function apply_plan( int $id, array $lines, array $data, string $email, string $phone, array $ctx ) {
		$want = absint( $data['plan_entitlement_id'] ?? 0 );
		if ( ! $want || ! PlanService::enabled() ) {
			return null;
		}
		$staff = ! empty( $ctx['staff_entry'] );
		$e     = EntitlementStore::find( $want );
		$ent_email = $e ? strtolower( trim( (string) ( $e['customer_email'] ?? '' ) ) ) : '';
		// Shared phone numbers must never grant another email owner's plan.
		// Staff may use a phone-only entitlement only when neither side has
		// an identifying email; the chosen entitlement is still staff-authorized.
		$same_email = $e && '' !== $email && $ent_email === $email;
		$phone_only = $e && $staff && '' === $email
			&& ( '' === $ent_email || BookingRules::is_sentinel( $ent_email ) )
			&& '' !== $phone && (string) ( $e['customer_phone'] ?? '' ) === $phone;
		$mine = $same_email || $phone_only;
		if ( ! $mine || ( ! $staff && empty( $ctx['email_verified'] ) ) ) {
			return new \WP_Error( 'plan_not_yours', __( 'This plan cannot be used for this booking. Please confirm your email address, or ask us to apply it.', 'hvacb' ) );
		}
		$used = PlanService::consume( $want, $id, $lines, $staff ? (int) ( $ctx['actor_user_id'] ?? 0 ) : 0, PlanService::context( $data, $staff ) );
		if ( is_wp_error( $used ) ) {
			return $used;
		}
		$this->repo->update( $id, array( 'entitlement_id' => $want, 'entitlement_units' => $used['units'], 'plan_discount_minor' => $used['cover_minor'] ) );
		return $used;
	}

	/** Step 5-6: plan, points, rewards, the order, then mark the booking successful. */
	private function place_order( int $id, array $lines, array $data, int $user, int $subtotal, string $email, string $phone, array $ctx = array() ) {
		$booking  = $this->repo->find( $id );
		if ( ! empty( $booking['is_enquiry'] ) ) {
			// The price is not final, so no order, plan, points or reward is touched. Staff create the order later.
			$this->repo->update( $id, array( 'status' => 'success' ) );
			$final = $this->repo->find( $id );
			do_action( 'hvacb_booking_created', $final );
			do_action( 'hvacb_booking_enquiry', $final );
			return $final;
		}
		$cart_kind = SubscriptionCartRules::classify( $lines );
		if ( is_wp_error( $cart_kind ) ) { return $cart_kind;
		}
		// A recurring plan purchase is not a service redemption; only the
		// native subscription/order may determine when to grant benefits.
		$plan     = $cart_kind['recurring'] ? null : $this->apply_plan( $id, $lines, $data, $email, $phone, $ctx );
		if ( is_wp_error( $plan ) ) {
			$this->repo->update( $id, array( 'status' => 'failed', 'idempotency_key' => null, 'crm_last_error' => substr( $plan->get_error_code(), 0, 190 ) ) );
			return $plan;
		}
		$plan_cover = $plan ? min( $subtotal, (int) $plan['cover_minor'] ) : 0;
		$base       = $subtotal - $plan_cover; // what points and rewards may reduce
		$directory = new CustomerDirectory();
		$contact  = ! $cart_kind['recurring'] && $user ? (int) $directory->contact_id_for_user( $user ) : 0;
		$rewards  = Loyalty::issuer();
		$attached = null;
		// One money value per point, in minor units, used for both the spend and the record of what was spent.
		$conf      = RewardsService::configuration();
		$dec       = pow( 10, Currency::decimals() );
		$per_point = max( 1, (int) round( (float) $conf['redeem_point_value'] * $dec ) );

		$create = function ( int $points_discount ) use ( $id, $lines, $data, $booking, $email, $phone, $contact, $rewards, &$attached, $subtotal, $base, $plan_cover, $cart_kind, $per_point, $plan ) {
			$reward_discount = 0;
			$free_ids        = array();
			if ( $contact ) {
				$addon_price = array();
				foreach ( $lines as $l ) { $addon_price[ (int) $l['variant_id'] ] = (int) $l['unit_minor'];
				}
				$attached        = $rewards->attach( $contact, $id, $base - $points_discount, $addon_price, \HVACB\Loyalty\BookingLoyalty::clean_ids( $data['reward_ids'] ?? array() ), $lines );
				$reward_discount = (int) $attached['discount_minor'];
				// A free add-on takes one unit of that service off the order. Before this, the reward
				// was marked used but its value never reached the discount.
				foreach ( (array) $attached['free_lines'] as $free_line ) {
					$reward_discount += (int) ( $free_line['value_minor'] ?? 0 );
				}
				$free_ids        = array_column( (array) $attached['free_lines'], 'variation_id' );
			}
			// One native FluentCart discount amount; do not stack a friend's first
			// booking benefit with a voucher, points, plan or free first-order gift.
			$referral_discount = ! $cart_kind['recurring']
				? \HVACB\Growth\ReferralCheckoutDiscount::calculate(
					(string) ( $data['_validated_referral_code'] ?? '' ), $email, $lines, $id,
					$plan_cover + $points_discount + $reward_discount
				) : 0;
			if ( '' !== (string) ( $data['_validated_referral_code'] ?? '' ) &&
				! \HVACB\Growth\ReferralCheckoutDiscount::eligible(
					(string) $data['_validated_referral_code'], $email, $lines, $id,
					$plan_cover + $points_discount + $reward_discount
				) ) {
				throw new OrderException( 'referral_discount_unavailable',
					'The selected referral benefit cannot be applied to this booking.' );
			}
			$discount = min( $subtotal, $plan_cover + $points_discount + $reward_discount + $referral_discount );
			// Plan-covered units are priced on their own order lines, so the invoice shows each service's real cover.
			// Whatever cannot be priced that way stays in the single order discount. Any problem here simply means
			// the old behaviour (everything in the discount), never a failed booking.
			$cover_price = array( 'units' => array(), 'priced_minor' => 0 );
			try {
				if ( $plan && $plan_cover > 0 && ! empty( $plan['lines'] ) ) {
					$cp = \HVACB\Plans\CoverPricing::split( (array) $plan['lines'], $lines );
					if ( $cp['priced_minor'] > 0 && $cp['priced_minor'] <= $plan_cover && $cp['priced_minor'] <= $discount ) {
						$cover_price = $cp;
					}
				}
			} catch ( \Throwable $e ) {
				$cover_price = array( 'units' => array(), 'priced_minor' => 0 );
			}
			$order_lines = array();
			foreach ( $lines as $l ) {
				$order_lines[] = array(
					'variation_id' => $l['variant_id'], 'quantity' => $l['quantity'],
					'free' => in_array( (int) $l['variant_id'], $free_ids, true ),
					'complimentary' => ! empty( $l['complimentary'] ),
					'covered_unit_minor' => $cover_price['units'][ (int) $l['variant_id'] ] ?? null,
				);
			}
			$addr = (array) ( $data['service_address'] ?? array() );
			// FluentCart admin order creation always uses offline_payment; preserve
			// the VALIDATED customer selection in its native order note instead.
			$chosen_manual = \HVACB\Payments\PaymentRules::order_note_label( (string) ( $data['_validated_payment_method'] ?? '' ) );
			$order_note = 'Booking ' . $booking['booking_id'] . ( '' !== $chosen_manual ? ' | Customer chose: ' . $chosen_manual : '' );
			if ( $referral_discount > 0 ) {
				$order_note .= ' | Verified referred-friend first-booking discount: ' . $referral_discount . ' minor units';
			}
			foreach ( $lines as $item ) {
				if ( ! empty( $item['complimentary'] ) ) {
					$order_note .= ' | First-booking loyalty: ' . sanitize_text_field( (string) $item['name'] ) .
						' included free with qualifying paid HVAC services.';
				}
			}
			if ( $cover_price['priced_minor'] > 0 ) {
				$order_note .= ' | Plan cover of ' . $cover_price['priced_minor'] . ' minor units is taken off the covered service lines.';
			}
			$request = OrderRequest::from_array( array(
				'booking_id'     => $id,
				'request_key'    => (string) $booking['booking_id'],
				'customer'       => array(
					'email' => '' !== $email ? $email : self::placeholder_email( $phone, $id ),
					'name'  => $booking['customer_name'], 'phone' => $phone,
					'service_location' => $data['service_location'] ?? 'business',
					'address' => self::order_address( $addr ),
					'billing_same_as_service' => ! empty( $data['billing_same_as_service'] ),
					'billing_address' => self::order_address( (array) ( $data['billing_address'] ?? array() ) ),
				),
				'lines'          => $order_lines,
				'discount_minor' => max( 0, $discount - $cover_price['priced_minor'] ),
				'priced_cover_minor' => $cover_price['priced_minor'],
				'note'           => $order_note,
				'actor_user_id'  => (int) $booking['created_by'],
				'subscription_variation_id' => (int) $cart_kind['variation_id'],
				// Always validated by BookingController against owner Payments setup.
				'manual_method' => (string) ( $data['_validated_payment_method'] ?? '' ),
			) );
			$res = $this->orders->create( $request );
			// redeemed_points records what was REALLY debited (points_discount is exactly points x value),
			// never what was requested: a later cancel or expiry returns exactly this many points.
			$this->repo->update( $id, array(
				'discount_minor'  => $discount,
				'total_minor'     => $subtotal - $discount,
				'redeemed_points' => intdiv( max( 0, $points_discount ), $per_point ),
			) );
			return $res;
		};

		try {
			$requested = absint( $data['redeem_points'] ?? 0 );
			// One reward only (the owner's setting): a chosen voucher replaces points, exactly as the booking sheet's preview works it out.
			if ( RewardsService::one_reward_only() && \HVACB\Loyalty\BookingLoyalty::clean_ids( $data['reward_ids'] ?? array() ) ) { $requested = 0;
			}
			if ( ! $cart_kind['recurring'] && $user && $requested > 0 && RewardsService::balance_redeem_enabled() && RewardsService::redeem_channel_allows( ! empty( $ctx['staff_entry'] ) ) ) {
				$eligible_points_base = $conf['redemption_variations']
					? min( $base, \HVACB\Loyalty\RewardEligibility::subtotal( $lines, $conf['redemption_variations'] ) )
					: $base;
				$cap = BookingMath::redeem_cap( $requested, $eligible_points_base, $per_point, (int) $conf['redeem_percentage'], (int) round( (float) $conf['redeem_max_discount'] * $dec ), (int) round( (float) $conf['redeem_min_booking_amount'] * $dec ) );
				// The owner types the minimum balance as money; the pipeline compares points. Round the money to a
				// whole stored amount first so a value like 158.36 never becomes 15836.000000000002 and costs a point.
				$min_balance_points = (int) ceil( round( (float) $conf['redeem_min_balance'] * $dec ) / $per_point );
				Loyalty::pipeline()->redeem( $user, $id, $cap, $base, $per_point, $create, 0, $min_balance_points );
			} else {
				$create( 0 );
			}
		} catch ( OrderException $e ) {
			return $this->fail( $id, $e->error_code(), $rewards );
		} catch ( \Throwable $e ) {
			return $this->fail( $id, 'order_failed', $rewards );
		}

		if ( ! empty( $data['_hold_for_payment'] ) ) {
			// Pay now: keep the time and the order, but do not announce a booking yet.
			// Nothing is emailed, synced to the CRM or shown to staff until the gateway
			// confirms payment (OnlineActivation) or the hold lapses (HoldSweep).
			$this->repo->update( $id, array(
				'status'                  => \HVACB\Payments\OnlineHold::STATUS,
				'payment_hold_expires_at' => \HVACB\Payments\PaymentRules::hold_expiry(
					\HVACB\Payments\PaymentRules::ONLINE, time(),
					\HVACB\Payments\OnlineHold::minutes( \HVACB\Payments\PaymentSettings::get() )
				),
			) );
			return $this->repo->find( $id );
		}

		$this->repo->update( $id, array( 'status' => 'success' ) );
		$final = $this->repo->find( $id );
		do_action( 'hvacb_booking_created', $final );
		return $final;
	}


	private function fail( int $id, string $code, $rewards ) {
		// If a native order may already exist, retain the submission key:
		// a client retry must never create a second native subscription.
		$link = $this->repo->order_link( $id );
		$ambiguous = $link && ( (int) ( $link['order_id'] ?? 0 ) > 0 || 'needs_attention' === (string) ( $link['state'] ?? '' ) );
		$fields = array( 'status' => 'failed', 'crm_last_error' => substr( $code, 0, 190 ) );
		if ( ! $ambiguous ) {
			$fields['idempotency_key'] = null;
			\HVACB\Growth\ReferralAttribution::release_failed( $id );
		}
		$this->repo->update( $id, $fields );
		$rewards->release_booking( $id );
		PlanService::reverse( $id, true ); // a booking that never completed gives its plan unit back
		$address_errors = array(
			'billing_address_required' => __( 'Please enter your billing address so we can calculate the correct tax.', 'hvacb' ),
			'tax_address_required' => __( 'Please enter the address needed to calculate tax before booking.', 'hvacb' ),
			'incomplete_address' => __( 'Please complete your street, city, and country code in your service or billing address.', 'hvacb' ),
			'fluentcart_address_missing' => __( 'Your address could not be saved to the order. Please review it and try again.', 'hvacb' ),
		);
		if ( $ambiguous ) {
			return new \WP_Error( 'order_needs_attention', __( 'The store may have created the order or subscription. Your request needs staff review; please do not submit another purchase.', 'hvacb' ) );
		}
		return new \WP_Error( isset( $address_errors[ $code ] ) ? $code : 'order_failed', $address_errors[ $code ] ?? __( 'We could not complete your booking. Please try again or contact us.', 'hvacb' ) );
	}

	/** Convert the booking's own snapshot keys to FluentCart's native address keys. */
	private static function order_address( array $a ): array {
		return array(
			'line1' => sanitize_text_field( (string) ( $a['address_line1'] ?? '' ) ),
			'line2' => sanitize_text_field( (string) ( $a['address_line2'] ?? '' ) ),
			'city' => sanitize_text_field( (string) ( $a['city'] ?? '' ) ),
			'state' => sanitize_text_field( (string) ( $a['state'] ?? '' ) ),
			'postcode' => sanitize_text_field( (string) ( $a['postal_code'] ?? '' ) ),
			'country' => strtoupper( sanitize_text_field( (string) ( $a['country'] ?? '' ) ) ),
		);
	}

	/** Only known address fields, each a plain short string. */
	private static function clean_address( $a ): array {
		$out = array();
		foreach ( array( 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country' ) as $k ) {
			$v = is_array( $a ) ? ( $a[ $k ] ?? '' ) : ( 'address_line1' === $k && is_string( $a ) ? $a : '' );
			$out[ $k ] = mb_substr( sanitize_text_field( (string) $v ), 0, 191 );
		}
		return $out;
	}

	/** Walk-ins without email still need a unique address for the order. */
	public static function placeholder_email( string $phone, int $booking_row_id ): string {
		$digits = preg_replace( '/\D+/', '', $phone );
		return ( '' !== $digits ? 'p' . $digits : 'b' . $booking_row_id ) . '@' . BookingRules::SENTINEL_DOMAIN;
	}
}
