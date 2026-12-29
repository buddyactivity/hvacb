<?php
namespace HVACB\Plans;

use HVACB\Availability\AvailabilityService;
use HVACB\Booking\BookingService;
use HVACB\Catalogue\BookableCatalogue;
use HVACB\Core\BusinessConfiguration;
use HVACB\Storefront\Brand;
use HVACB\Support\SignedLink;

defined( 'ABSPATH' ) || exit;

/**
 * Suggest and confirm: for a plan in "suggest" mode, a due visit gets a few suggested times (held for a while),
 * the customer taps one in an email, and only then is the booking made and the plan unit spent.
 * Nothing is ever booked without the tap. If a suggestion cannot be made (no service to book, no free time,
 * no address on file) the normal reminder goes out instead, so the customer is never left uninformed.
 */
final class VisitOffers {
	const ACTION  = 'hvacb_visit_pick';
	const PURPOSE = 'visit_offer';

	public static function register(): void {
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'page' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'page' ) );
	}

	private static function t(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_visit_offers';
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Free every unused offer of a visit (a new set is about to be made, or the visit is booked or closed). */
	public static function release( int $visit_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status = 'released', updated_at = %s WHERE visit_id = %d AND status = 'offered'", self::now(), $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Nightly tidy: holds that ran out. */
	public static function expire(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status = 'expired', updated_at = %s WHERE status = 'offered' AND held_until < %s", self::now(), self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Visit ids that have suggestions waiting, for the Visits due list. */
	public static function waiting( array $visit_ids ): array {
		global $wpdb;
		$visit_ids = array_values( array_filter( array_map( 'intval', $visit_ids ) ) );
		if ( ! $visit_ids ) {
			return array();
		}
		$in = implode( ',', $visit_ids );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT visit_id FROM ' . self::t() . " WHERE status = 'offered' AND held_until >= %s AND visit_id IN ($in)", self::now() ) ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}


	/** The service a visit books: the first bookable, non-estimate service in the plan's "can be used on" list. */
	private static function service_for( array $e ): ?array {
		$scope = PlanStore::scope( (int) $e['plan_id'], 'use' );
		foreach ( $scope as $r ) {
			if ( 'service' !== ( $r['ref_type'] ?? '' ) ) {
				continue;
			}
			foreach ( BookableCatalogue::bookable() as $p ) {
				if ( (int) $p['product_id'] !== (int) $r['ref_id'] ) {
					continue;
				}
				foreach ( $p['variants'] as $v ) {
					if ( 'fixed' === ( $v['pricing_mode'] ?? '' ) ) { // bookable() already limits this to options that can be booked now
						return array( 'product_id' => (int) $p['product_id'], 'variant_id' => (int) $v['id'], 'quantity' => 1, 'duration' => (int) $v['duration'] );
					}
				}
			}
		}
		return null;
	}

	/** The customer's latest real booking: phone, usual person, usual time and where it was. */
	private static function last_booking( string $email ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT customer_name, customer_phone, staff_id, service_location, service_address, starts_at_utc FROM ' . $wpdb->prefix . "hvacb_bookings WHERE customer_email = %s AND is_test = 0 AND status <> 'failed' ORDER BY id DESC LIMIT 1", strtolower( $email ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/**
	 * Where the visit would happen: the customer's address when we have it and the owner allows it, otherwise the business.
	 * @return array{location:string,address:array|null}|null null when neither works
	 */
	private static function place( ?array $last ): ?array {
		$allowed = BusinessConfiguration::service_locations();
		$addr    = $last && ! empty( $last['service_address'] ) ? json_decode( (string) $last['service_address'], true ) : null;
		$addr    = is_array( $addr ) && '' !== trim( (string) ( $addr['address_line1'] ?? '' ) ) ? $addr : null;
		$prefers = $last['service_location'] ?? '';
		if ( 'customer' === $prefers && $addr && in_array( 'customer', $allowed, true ) ) {
			return array( 'location' => 'customer', 'address' => $addr );
		}
		if ( in_array( 'business', $allowed, true ) ) {
			return array( 'location' => 'business', 'address' => null );
		}
		if ( $addr && in_array( 'customer', $allowed, true ) ) {
			return array( 'location' => 'customer', 'address' => $addr );
		}
		return null;
	}

	private static function active_staff(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY id" ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Make and send the suggestions for one visit. False when nothing could be offered (the caller then sends the plain reminder).
	 */
	public static function send_offer( array $visit, array $e, array $v ): bool {
		$email = strtolower( (string) $e['customer_email'] );
		if ( ! is_email( $email ) || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			return false;
		}
		$svc  = self::service_for( $e );
		$last = self::last_booking( $email );
		$place = self::place( $last );
		$phone = '' !== trim( (string) $e['customer_phone'] ) ? $e['customer_phone'] : (string) ( $last['customer_phone'] ?? '' );
		if ( ! $svc || ! $place || '' === trim( $phone ) ) {
			return false;
		}
		$range = SuggestRules::range( PlanService::today(), (string) $visit['due_on'], (string) $visit['window_ends_on'] );
		$staff = self::active_staff();
		if ( ! $range || ! $staff ) {
			return false;
		}
		self::release( (int) $visit['id'] ); // holds from an earlier set go back first, so they do not block these
		$prefer_staff = (int) ( $last['staff_id'] ?? 0 );
		$prefer_time  = ! empty( $last['starts_at_utc'] ) ? wp_date( 'H:i', strtotime( $last['starts_at_utc'] . ' UTC' ) ) : '';
		$av   = new AvailabilityService();
		$days = array();
		$cursor = $range[0];
		for ( $i = 0; $i < SuggestRules::MAX_SCAN_DAYS && $cursor <= $range[1]; $i++ ) {
			$by_staff = $av->slots_by_staff( $staff, $cursor, (int) $svc['duration'] );
			$slots    = array();
			foreach ( \HVACB\Availability\StaffPicker::union( $by_staff ) as $time => $ids ) {
				$slots[] = array( 'time' => $time, 'staff_id' => SuggestRules::staff_for( $ids, $prefer_staff ) );
			}
			$days[] = array( 'date' => $cursor, 'slots' => $slots );
			$cursor = ( new \DateTimeImmutable( $cursor ) )->modify( '+1 day' )->format( 'Y-m-d' );
			if ( count( SuggestRules::pick( $days, (int) $v['suggest_count'], $prefer_time ) ) >= (int) $v['suggest_count'] ) {
				break;
			}
		}
		$picked = SuggestRules::pick( $days, (int) $v['suggest_count'], $prefer_time );
		if ( ! $picked ) {
			return false;
		}
		global $wpdb;
		$hold  = max( 1, (int) $v['hold_hours'] );
		$until = gmdate( 'Y-m-d H:i:s', time() + $hold * HOUR_IN_SECONDS );
		$slots = array();
		foreach ( $picked as $p ) {
			$wpdb->insert( self::t(), array( 'visit_id' => (int) $visit['id'], 'entitlement_id' => (int) $e['id'], 'staff_id' => $p['staff_id'], 'slot_date' => $p['date'], 'slot_time' => $p['time'], 'duration_min' => (int) $svc['duration'], 'status' => 'offered', 'held_until' => $until, 'created_at' => self::now(), 'updated_at' => self::now() ) );
			$id      = (int) $wpdb->insert_id;
			$slots[] = array( 'label' => SuggestRules::label( $p['date'], $p['time'] ), 'url' => add_query_arg( array( 'action' => self::ACTION, 't' => SignedLink::make( 'o' . $id, self::PURPOSE, $hold * HOUR_IN_SECONDS ) ), admin_url( 'admin-post.php' ) ) );
		}
		$sent = PlanMail::send( 'visit_offer', (int) $e['id'], 0, array( 'due' => VisitService::date( $visit['due_on'] ), 'window_end' => VisitService::date( $visit['window_ends_on'] ), 'slots' => $slots, 'hold' => $hold . ' ' . _n( 'hour', 'hours', $hold, 'hvacb' ) ) );
		if ( ! $sent ) {
			self::release( (int) $visit['id'] );
		}
		return $sent;
	}

	// ----- the customer's page -------------------------------------------------------------------------------

	private static function card( string $title, string $text, string $form = '' ): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		status_header( 200 );
		$brand = Brand::get()['name'];
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>body{font-family:system-ui,sans-serif;background:#f4f5f7;margin:0;padding:24px;color:#111}main{max-width:440px;margin:8vh auto;background:#fff;border-radius:12px;padding:28px;box-shadow:0 2px 12px rgba(0,0,0,.08)}h1{font-size:22px;margin:0 0 10px}p{line-height:1.5}button{margin-top:8px;padding:12px 22px;background:#1d4ed8;color:#fff;border:0;border-radius:6px;font-size:16px;font-weight:600;cursor:pointer}small{color:#666}a{color:#1d4ed8}</style></head><body><main><small>' . esc_html( $brand ) . '</small><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p>' . $form . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped above; $form is built from escaped parts
		exit;
	}

	private static function other_times_link(): string {
		$url = \HVACB\Storefront\Settings::page_url( 'home' ) ?: home_url( '/' );
		return '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Choose another time', 'hvacb' ) . '</a></p>';
	}

	/** GET shows the chosen time with a button (so mail scanners opening the link book nothing); POST makes the booking. */
	public static function page(): void {
		global $wpdb;
		$token = isset( $_REQUEST['t'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- the signed token is the proof
		$ref   = SignedLink::verify( $token, self::PURPOSE );
		$oid   = $ref && 0 === strpos( $ref, 'o' ) ? (int) substr( $ref, 1 ) : 0;
		$offer = $oid ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $oid ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $offer ) {
			self::card( __( 'This link has expired', 'hvacb' ), __( 'Please contact us and we will find a time for you.', 'hvacb' ) );
		}
		$when = SuggestRules::label( $offer['slot_date'], $offer['slot_time'] );
		if ( 'taken' === $offer['status'] && ! empty( $offer['booking_id'] ) ) {
			self::card( __( 'Already booked', 'hvacb' ), sprintf( /* translators: %s: date and time */ __( 'Your visit is booked for %s. We have emailed you the details.', 'hvacb' ), $when ) );
		}
		if ( ! SuggestRules::open( (string) $offer['status'], (string) $offer['held_until'], self::now() ) ) {
			self::card( __( 'This time is no longer held', 'hvacb' ), __( 'We will send you fresh times shortly, or you can choose one yourself.', 'hvacb' ), self::other_times_link() );
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="t" value="' . esc_attr( $token ) . '"><button type="submit">' . esc_html__( 'Confirm this time', 'hvacb' ) . '</button></form>' . self::other_times_link();
			self::card( __( 'Confirm your visit', 'hvacb' ), $when, $form );
		}
		$res = self::confirm( $offer );
		if ( is_wp_error( $res ) ) {
			self::card( __( 'We could not book that time', 'hvacb' ), $res->get_error_message(), self::other_times_link() );
		}
		self::card( __( 'Your visit is booked', 'hvacb' ), sprintf( /* translators: 1: date and time, 2: booking reference */ __( '%1$s. Your reference is %2$s. We have emailed you the details.', 'hvacb' ), $when, $res['booking_id'] ) );
	}

	/** Claim the offer, make the booking, spend the plan unit. @return array|\WP_Error the booking row */
	private static function confirm( array $offer ) {
		global $wpdb;
		$e     = EntitlementStore::find( (int) $offer['entitlement_id'] );
		$visit = VisitStore::find( (int) $offer['visit_id'] );
		if ( ! $e || ! $visit || ! in_array( $visit['status'], VisitStore::OPEN, true ) ) {
			return new \WP_Error( 'visit_closed', __( 'This visit has already been booked or is no longer open. Please contact us.', 'hvacb' ) );
		}
		$svc   = self::service_for( $e );
		$last  = self::last_booking( strtolower( (string) $e['customer_email'] ) );
		$place = self::place( $last );
		if ( ! $svc || ! $place ) {
			return new \WP_Error( 'cannot_book', __( 'We could not set this up automatically. Please contact us.', 'hvacb' ) );
		}
		// Claim first, once: two taps (or a scanner and a person) can never book twice.
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status = 'taken', updated_at = %s WHERE id = %d AND status = 'offered' AND held_until >= %s", self::now(), (int) $offer['id'], self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== (int) $claimed ) {
			return new \WP_Error( 'taken', __( 'This time is no longer held. Please choose another.', 'hvacb' ) );
		}
		$data = array(
			'booking_mode' => 'scheduled', 'appointment_date' => $offer['slot_date'], 'appointment_start_time' => $offer['slot_time'], 'staff_id' => (int) $offer['staff_id'],
			'items' => array( array( 'product_id' => $svc['product_id'], 'variant_id' => $svc['variant_id'], 'quantity' => 1 ) ),
			'customer_name' => '' !== trim( (string) $e['customer_name'] ) ? $e['customer_name'] : (string) ( $last['customer_name'] ?? '' ),
			'customer_email' => $e['customer_email'], 'customer_phone' => '' !== trim( (string) $e['customer_phone'] ) ? $e['customer_phone'] : (string) ( $last['customer_phone'] ?? '' ),
			'service_location' => $place['location'], 'plan_entitlement_id' => (int) $e['id'], 'idempotency_key' => 'visit-offer-' . (int) $offer['id'],
		);
		if ( $place['address'] ) {
			$data['service_address'] = $place['address'];
		}
		// Opening the emailed link proves the customer owns that address, which is what a plan needs online.
		$booking = ( new BookingService() )->create( $data, array( 'email_verified' => true, 'user_id' => 0 ) );
		if ( is_wp_error( $booking ) ) {
			$wpdb->update( self::t(), array( 'status' => 'released', 'updated_at' => self::now() ), array( 'id' => (int) $offer['id'] ) );
			return new \WP_Error( $booking->get_error_code(), 'slot_unavailable' === $booking->get_error_code() || 'slot_busy' === $booking->get_error_code()
				? __( 'Sorry, that time was just taken. Please choose another time.', 'hvacb' )
				: __( 'We could not book that time. Please choose another, or contact us.', 'hvacb' ) );
		}
		$wpdb->update( self::t(), array( 'booking_id' => (int) $booking['id'], 'updated_at' => self::now() ), array( 'id' => (int) $offer['id'] ) );
		self::release( (int) $visit['id'] );
		// The plan fills the earliest open visit when a unit is spent; make sure it is this one.
		foreach ( VisitStore::for_booking( (int) $booking['id'] ) as $slot ) {
			if ( (int) $slot['id'] !== (int) $visit['id'] ) {
				VisitStore::update( (int) $slot['id'], array( 'booking_id' => null, 'status' => 'upcoming' ) );
			}
		}
		VisitStore::update( (int) $visit['id'], array( 'status' => 'booked', 'booking_id' => (int) $booking['id'] ) );
		return $booking;
	}
}
