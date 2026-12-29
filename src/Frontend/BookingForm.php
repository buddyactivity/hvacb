<?php
namespace HVACB\Frontend;

use HVACB\Booking\BookingService;
use HVACB\Catalogue\BookableCatalogue;
use HVACB\Core\BusinessConfiguration;
use HVACB\Payments\PaymentChoice;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * The cart bar and booking sheet printed inside the storefront. The storefront shows the products;
 * this script owns the cart and the steps to book. The script gets a list of what can be booked (from
 * FluentCart, read once per page) only to label the cart: the price a customer pays is always read
 * again from FluentCart on the server when the booking is made.
 */
final class BookingForm {

	/** Called while the storefront page's assets are queued. */
	public static function enqueue(): void {
		$css = HVACB_PATH . 'assets/css/booking.css';
		$js  = HVACB_PATH . 'assets/js/booking.js';
		$ext = HVACB_PATH . 'assets/js/booking-extras.js';
		$rew = HVACB_PATH . 'assets/js/booking-rewards.js';
		wp_enqueue_style( 'hvacb-booking', \HVACB\Support\Assets::url( 'assets/css/booking.css' ), array(), file_exists( $css ) ? (string) filemtime( $css ) : HVACB_VERSION );
		wp_enqueue_script( 'hvacb-booking', \HVACB\Support\Assets::url( 'assets/js/booking.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : HVACB_VERSION, true );
		// Add to calendar, WhatsApp step and the folded-answer look. Loads after booking.js and only adds to it.
		if ( file_exists( $ext ) ) {
			wp_enqueue_script( 'hvacb-booking-extras', \HVACB\Support\Assets::url( 'assets/js/booking-extras.js' ), array( 'hvacb-booking' ), (string) filemtime( $ext ), true );
		}
		// What the booking earns or unlocks (spend tiers, first-booking service, milestones). Display only.
		if ( file_exists( $rew ) ) {
			wp_enqueue_script( 'hvacb-booking-rewards', \HVACB\Support\Assets::url( 'assets/js/booking-rewards.js' ), array( 'hvacb-booking' ), (string) filemtime( $rew ), true );
		}

		\HVACB\Profiles\Profiles::enqueue_booking(); // which AC, vehicle or pet; only for industries that use it

		$user            = is_user_logged_in() ? wp_get_current_user() : null;
		$can_staff_entry = $user && current_user_can( 'hvacb_manage_bookings' );
		// Staff-assisted booking is entered through an explicit, permission-gated
		// page URL. Opening the public storefront never implies staff entry.
		// A signed-in team member books FOR A CUSTOMER by default; "Myself" opens the page with hvacb_staff_booking=0.
		$staff_booking = $can_staff_entry
			&& ( ! isset( $_GET['hvacb_staff_booking'] ) || '0' !== sanitize_text_field( wp_unslash( $_GET['hvacb_staff_booking'] ) ) );
		$page_url = get_permalink( get_queried_object_id() ) ?: home_url( '/' );
		$native_tax = class_exists( '\\FluentCart\\App\\Modules\\Tax\\TaxModule' ) ? ( new \FluentCart\App\Modules\Tax\TaxModule() )->getSettings() : array();
		$business = \HVACB\Core\BusinessContext::get();
		$brand    = \HVACB\Storefront\Brand::get();
		$config          = array(
			'rest'       => esc_url_raw( rest_url( HVACB_REST_NAMESPACE ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'ajaxNonceUrl' => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
			'currency'   => array( 'symbol' => Currency::symbol(), 'decimals' => Currency::decimals() ),
			'scheduled'  => BusinessConfiguration::appointments_active(),
			'locations'  => array_values( BusinessConfiguration::service_locations() ),
			'acceptance' => array( 'immediate' => \HVACB\Automation\WorkflowPolicies::booking_mode( 'immediate' ),
				'scheduled' => \HVACB\Automation\WorkflowPolicies::booking_mode( 'scheduled' ) ),
			'requirePostcode' => ! empty( BookingService::settings()['require_postcode'] ),
			'showDuration' => \HVACB\Booking\ServiceTime::shown() || (bool) $staff_booking, // the team always sees it
			'requireStaff' => ! empty( BookingService::settings()['require_staff'] ),
			'taxBasis' => sanitize_key( (string) ( $native_tax['tax_calculation_basis'] ?? 'shipping' ) ),
			'taxEnabled' => 'yes' === (string) ( $native_tax['enable_tax'] ?? 'no' ),
			// Business city, state, postal code and country are editable suggestions, not verified customer address facts.
			'addressDefaults' => array(
				'city' => $business->getCity(), 'state' => $business->getState(),
				'postal_code' => $business->getPostalCode(), 'country' => $business->getCountry(),
			),
			// Labels and address rules follow the business country. 'US' switches the form to
			// State dropdown + ZIP code with the country fixed; any other country keeps the existing form.
			'region' => array( 'country' => in_array( strtoupper( trim( (string) $business->getCountry() ) ), array( 'US', 'USA', 'UNITED STATES', 'UNITED STATES OF AMERICA' ), true ) ? 'US' : strtoupper( substr( trim( (string) $business->getCountry() ), 0, 2 ) ) ),
			// Customer storefront self-booking and staff-assisted customer booking
			// are distinct entry points, not a per-booking customer/staff toggle.
			'staffMode'     => (bool) $staff_booking,
			'canRecordPayments' => $can_staff_entry && current_user_can( 'hvacb_manage_payments' ),
			'staffPaymentUrl' => $can_staff_entry && current_user_can( 'hvacb_manage_payments' ) ? esc_url_raw( admin_url( 'admin.php?page=hvacb-payments-to-check' ) ) : '',
			'canStaffEntry' => (bool) $can_staff_entry,
			// The signed-in person's own team profile (0 when they have none), and whether they are a technician
			// whose own bookings are the only ones they see. Used for the "Me" button on team entries.
			'myStaffId'     => $can_staff_entry ? (int) \HVACB\Rest\BookingController::my_staff_id() : 0,
			'staffIsTech'   => (bool) ( $can_staff_entry && class_exists( '\\HVACB\\Admin\\Bookings\\Scope' ) && \HVACB\Admin\Bookings\Scope::is_team_member() ),
			'canStaffRedeem' => (bool) ( $staff_booking && current_user_can( 'hvacb_manage_rewards' ) && \HVACB\Growth\RewardsService::balance_redeem_enabled() && \HVACB\Growth\RewardsService::redeem_channel_allows( true ) ),
			// How a team member may apply a customer's benefits: the owner's choice under Team.
			// trusted: apply directly for the identified customer (verifying stays optional);
			// otherwise: the customer verifies their email first, then the rewards list loads.
			'staffBenefits' => array(
				'mode'    => \HVACB\Loyalty\StaffBenefits::mode(),
				'trusted' => \HVACB\Loyalty\StaffBenefits::trusted(),
			),
			'staffUrl'      => $can_staff_entry ? esc_url_raw( add_query_arg( 'hvacb_staff_booking', '1', $page_url ) ) : '',
			'customerUrl'   => esc_url_raw( add_query_arg( 'hvacb_staff_booking', '0', $page_url ) ),
			'user'          => ! $staff_booking ? \HVACB\Identity\BookingCustomerLogin::current() : null,
			'lines'      => self::lines(),
			'loyalty'    => array(
			'enabled' => \HVACB\Growth\RewardsService::enabled(),
			'redeem'  => \HVACB\Growth\RewardsService::balance_redeem_enabled() && \HVACB\Growth\RewardsService::redeem_channel_allows( false ),
			'point'   => \HVACB\Growth\RewardsService::point_label( 1 ),
			'points'  => \HVACB\Growth\RewardsService::point_label( 2 ),
		),
		'referralEnabled' => \HVACB\Growth\ReferralAttribution::settings()['referral_enabled'] && \HVACB\Growth\RewardsService::enabled() && ! $staff_booking,
		'referralTerms' => ( static function () {
			$r = \HVACB\Growth\ReferralAttribution::settings();
			$benefit = $r['friend_benefit'];
			$factor = 10 ** \HVACB\Support\Currency::decimals();
			return array(
				'kind' => (string) $benefit['kind'],
				'percent' => (float) ( $benefit['percent'] ?? 0 ),
				'cap_minor' => (int) round( (float) ( $benefit['cap'] ?? 0 ) * $factor ),
				'amount_minor' => (int) round( (float) ( $benefit['amount'] ?? 0 ) * $factor ),
				'points' => (int) ( $benefit['points'] ?? 0 ),
				'valid_days' => (int) ( $benefit['valid_days'] ?? 0 ),
				'min_minor' => (int) $r['referral_min_minor'],
			);
		} )(),
		'plansOn'    => \HVACB\Plans\PlanService::enabled(),
			'offersOn'   => \HVACB\Marketing\MarketingSync::offers_box(),
			'payment'    => PaymentChoice::client_config() + array( 'enquiry' => ! empty( BookingService::settings()['enquiry_estimates'] ) ),
			// Booked-screen extras. whatsapp.enabled is false unless the owner switched it on AND a valid number exists.
			'whatsapp'     => \HVACB\Booking\WhatsAppShare::client_config(),
			// The owner's earning rule, so the sheet can preview "+N points" under the cart.
			'earn'         => \HVACB\Loyalty\EarnPreview::client_config(),
			// The owner's public reward rules (spend tiers, first-booking service, milestones), so the sheet can say what a booking earns.
			'rewardPlan'   => \HVACB\Loyalty\RewardPlan::client_config(),
			'timezone'     => wp_timezone_string(),
			'businessName' => (string) ( $brand['name'] ?? '' ),
			'businessAddress' => (string) ( $brand['address'] ?? '' ),
			'i18n'       => array(
				'cart'      => __( 'Your cart', 'hvacb' ),
				'time'      => __( 'Date & time', 'hvacb' ),
				'details'   => __( 'Your contact details', 'hvacb' ),
				'review'    => __( 'Review', 'hvacb' ),
				'item'      => __( 'item', 'hvacb' ),
				'items'     => __( 'items', 'hvacb' ),
				'from'      => __( 'From', 'hvacb' ),
				'empty'     => __( 'Your cart is empty.', 'hvacb' ),
				'removeOne' => __( 'Remove one', 'hvacb' ),
				'addOne'    => __( 'Add one', 'hvacb' ),
				'added'     => __( 'Added', 'hvacb' ),
				'close'     => __( 'Close', 'hvacb' ),
				'offers'    => __( 'Send me offers and updates by email. I can unsubscribe at any time.', 'hvacb' ),
				'estimateNote' => __( 'The amount shown is indicative. We will confirm the final price before any payment is due.', 'hvacb' ),
				'enquiryDone'  => __( 'Enquiry received', 'hvacb' ),
				'enquiryNote'  => __( 'We will confirm the final price and get back to you shortly.', 'hvacb' ),
				'planUse'   => __( 'Use my %1$s (%2$s %3$s left)', 'hvacb' ),
				'planSave'  => __( 'covers %s', 'hvacb' ),
				'planCheck' => __( 'Checking your plans…', 'hvacb' ),
				'planCover' => __( 'Plan cover', 'hvacb' ),
				'toPay'     => __( 'To pay', 'hvacb' ),
			),
		);
		wp_add_inline_script( 'hvacb-booking', 'window.HVACB_BOOKING = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/** variant id => what the cart needs to label a line. Only options that can really be booked. */
	private static function lines(): array {
		$out = array();
		foreach ( BookableCatalogue::bookable() as $p ) {
			foreach ( $p['variants'] as $v ) {
				$out[ (string) $v['id'] ] = array(
					'product_id' => $p['product_id'], 'variant_id' => $v['id'], 'name' => $p['name'], 'title' => $v['title'],
					'price' => $v['price'], 'original' => $v['original'], 'duration' => $v['duration'], 'mode' => $v['pricing_mode'], 'combo' => (bool) $v['bundle_items'],
					'interval' => $v['interval'], 'times' => $v['times'], 'trial_days' => $v['trial_days'], 'signup_fee' => $v['signup_fee'],
				);
			}
		}
		return $out;
	}

	/** The floating cart bar (hidden until the cart has something) and the empty sheet the script fills. */
	public static function sheet(): string {
		ob_start();
		?>
		<div class="sc-float" id="sc-float" hidden>
			<button type="button" class="sc-float-btn" id="sc-view-order">
				<span class="sc-float-label">
					<strong><span id="sc-cart-count">0</span> <span id="sc-cart-unit"><?php esc_html_e( 'items', 'hvacb' ); ?></span></strong>
					<small id="sc-cart-minutes"></small>
				</span>
				<span class="sc-float-total" id="sc-cart-total"></span>
				<span class="sc-float-arrow"><?php esc_html_e( 'View cart', 'hvacb' ); ?> &rarr;</span>
			</button>
		</div>
		<div class="hb-sheet" id="hvacb-sheet" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'Your booking', 'hvacb' ); ?>" hidden>
			<div class="hb-sheet-scrim" data-hb-close></div>
			<div class="hb-sheet-panel">
				<div class="hb-sheet-header">
					<div class="hb-sheet-heading"><strong><?php esc_html_e( 'Complete your booking', 'hvacb' ); ?></strong><span><?php esc_html_e( 'Review your appointment, details and payment preferences.', 'hvacb' ); ?></span></div>
					<button type="button" class="hb-sheet-x" data-hb-close aria-label="<?php esc_attr_e( 'Close', 'hvacb' ); ?>">&times;</button>
				</div>
				<div id="hvacb-booking" class="hvacb-booking" aria-live="polite"><noscript><?php esc_html_e( 'Please enable JavaScript to book online.', 'hvacb' ); ?></noscript></div>
				<div class="hb-sheet-footer" id="hb-fixed-footer" hidden>
					<div class="hb-fixed-totals"><small><?php esc_html_e( 'Booking total', 'hvacb' ); ?></small><strong id="hb-fixed-total"></strong></div>
					<button type="button" class="hb-btn hb-fixed-action" id="hb-fixed-action"><?php esc_html_e( 'Continue', 'hvacb' ); ?></button>
					<p class="hb-fixed-hint" id="hb-fixed-hint" role="status"></p>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
