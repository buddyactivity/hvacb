<?php
namespace HVACB\Profiles;

use HVACB\Account\Account;
use HVACB\Admin\Bookings\Scope;
use HVACB\Booking\BookingRepository;
use HVACB\Plans\EntitlementStore;
use HVACB\Support\EmailVerification;
use HVACB\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/** Wires profiles into booking, completion and privacy tools without changing the booking engine. */
final class Profiles {

	/** @var array|null Unit choices sent with the booking being created in this request. */
	private static $pending = null;

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'before_booking' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'after_booking' ), 10, 3 );
		add_action( 'hvacb_booking_created', array( __CLASS__, 'on_created' ), 5, 1 );
		add_action( 'hvacb_booking_completed', array( ProfileService::class, 'finalize' ), 20, 1 );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( \HVACB\Marketing\EngagementScanner::CRON, array( UnitDates::class, 'run' ), 20 );
		ProfileAdmin::register();
		\HVACB\Admin\Bookings\BookingProfileCard::register();
	}

	/** Judge plans against the units chosen so far (the booking sheet's plan list). Pass null to stop. */
	public static function preview( ?array $choices ): void {
		self::$pending = $choices;
	}

	/** Unit choices of the booking being created now, or null outside one. */
	public static function pending(): ?array {
		return self::$pending;
	}

	/* ---------- booking sheet ---------- */

	public static function enqueue_booking(): void {
		$type = ProfileSettings::type();
		if ( ! $type ) {
			return;
		}
		$services = array();
		foreach ( \HVACB\Catalogue\BookableCatalogue::bookable() as $p ) {
			$pid = (int) $p['product_id'];
			$ask = ProfileSettings::ask( $pid );
			if ( 'none' === $ask ) {
				continue;
			}
			$variants = array();
			foreach ( $p['variants'] as $v ) {
				$variants[ (int) $v['id'] ] = (object) ProfileSettings::mapped( $pid, (int) $v['id'] );
			}
			$services[ $pid ] = array( 'ask' => $ask, 'variants' => (object) $variants );
		}
		$fields = array();
		foreach ( $type['fields'] as $key => $f ) {
			if ( ! empty( $f['capture'] ) ) {
				$fields[] = array( 'key' => $key, 'label' => $f['label'], 'type' => $f['type'], 'options' => (object) ( $f['options'] ?? array() ), 'match' => ! empty( $f['match'] ) );
			}
		}
		$root = dirname( __DIR__, 2 );
		wp_enqueue_script( 'hvacb-booking-profiles', \HVACB\Support\Assets::url( 'assets/js/booking-profiles.js' ), array( 'hvacb-booking' ), (string) filemtime( $root . '/assets/js/booking-profiles.js' ), true );
		wp_add_inline_script( 'hvacb-booking-profiles', 'window.HVACB_PROFILES_CFG = ' . wp_json_encode( array(
			'noun'     => $type['noun'],
			'services' => (object) $services,
			'fields'   => $fields,
			'i18n'     => array(
				/* translators: %s: AC, vehicle or pet */
				'title'   => sprintf( __( 'Which %s is this for?', 'hvacb' ), $type['noun'] ),
				/* translators: %s: unit name */
				'for'     => __( 'For: %s', 'hvacb' ),
				/* translators: %s: AC, vehicle or pet */
				'another' => sprintf( __( 'Different %s?', 'hvacb' ), $type['noun'] ),
				'add'     => __( 'Another one', 'hvacb' ),
				/* translators: %s: AC, vehicle or pet */
				'choose'  => sprintf( __( 'Choose %s', 'hvacb' ), $type['noun'] ),
				'name'    => __( 'Name it (optional), e.g. Bedroom', 'hvacb' ),
				'optional' => __( 'optional', 'hvacb' ),
				/* translators: %s: capacity */
				'switch'  => __( 'Change this service to %s', 'hvacb' ),
				'select'  => __( 'Select', 'hvacb' ),
			),
		) ) . ';', 'before' );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/profiles/mine', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'mine' ), 'permission_callback' => '__return_true' ) );
	}

	/** Saved units, only for a verified email, or for an owner or manager booking on the customer's behalf. */
	public static function mine( \WP_REST_Request $req ) {
		if ( ! RateLimiter::hit( 'profiles_mine', 60, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please try again later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$email = strtolower( trim( sanitize_email( (string) $req['email'] ) ) );
		$type  = ProfileSettings::type();
		$allowed = is_email( $email ) && (
			EmailVerification::is_verified( 'booking', $email )
			|| Account::proved_email() === $email
			|| ( current_user_can( 'hvacb_manage_bookings' ) && 0 === Scope::staff_id() )
		);
		$out = array();
		if ( $type && $allowed ) {
			foreach ( ProfileStore::owned( $email, $type['key'] ) as $p ) {
				$flat   = ProfileRules::flat( $p['values'] );
				$public = array();
				foreach ( $flat as $k => $v ) {
					if ( empty( $type['fields'][ $k ]['private'] ) ) {
						$public[ $k ] = $v;
					}
				}
				$out[] = array( 'id' => (int) $p['id'], 'name' => ProfileRules::name( $type, (string) $p['label'], $flat ), 'summary' => ProfileRules::summary( $type, $flat ), 'values' => (object) $public );
			}
		}
		$res = rest_ensure_response( array( 'profiles' => $out ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	private static function is_booking_post( \WP_REST_Request $request ): bool {
		return 'POST' === $request->get_method() && '/' . HVACB_REST_NAMESPACE . '/bookings' === $request->get_route();
	}

	/** Remember the choices, and enforce services the owner marked as required. */
	public static function before_booking( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::is_booking_post( $request ) || ! ProfileSettings::type() ) {
			return $response;
		}
		$body          = (array) $request->get_json_params();
		self::$pending = (array) ( $body['profiles'] ?? array() );
		if ( ! empty( $body['staff_entry'] ) && current_user_can( 'hvacb_manage_bookings' ) ) {
			return $response;
		}
		$type  = ProfileSettings::type();
		$items = array_filter( (array) ( $body['items'] ?? array() ), 'is_array' );
		$refused = self::plan_refusal( $body, array_slice( $items, 0, 25 ) );
		if ( is_wp_error( $refused ) ) {
			return $refused;
		}
		foreach ( ProfileService::slots( array_slice( $items, 0, 25 ) ) as $key => $slot ) {
			if ( 'required' !== ProfileSettings::ask( $slot['product_id'] ) ) {
				continue;
			}
			$c      = (array) ( self::$pending[ $key ] ?? array() );
			$values = array_merge( ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] ), ProfileRules::clean( $type, $c['values'] ?? array() ) );
			if ( empty( $c['id'] ) && '' === ProfileRules::summary( $type, $values ) ) {
				/* translators: %s: AC, vehicle or pet */
				return new \WP_Error( 'profile_required', sprintf( __( 'Please tell us which %s this booking is for.', 'hvacb' ), $type['noun'] ), array( 'status' => 400 ) );
			}
		}
		return $response;
	}

	/** Say why a one-unit plan cannot be used before payment checks run, which would only ask for a payment method. */
	private static function plan_refusal( array $body, array $items ): ?\WP_Error {
		$id = absint( $body['plan_entitlement_id'] ?? 0 );
		if ( ! $id ) {
			return null;
		}
		$e = EntitlementStore::find( $id );
		if ( $e && ! PlanUnit::active( (int) $e['plan_id'] ) ) {
			return null;
		}
		if ( ! $e || strtolower( trim( (string) $e['customer_email'] ) ) !== strtolower( trim( sanitize_email( (string) ( $body['customer_email'] ?? '' ) ) ) ) ) {
			return null; // not theirs: the booking's own ownership check answers
		}
		$covered = array_filter( $items, static function ( $i ) use ( $e ) { return PlanUnit::covers( (int) $e['plan_id'], (int) ( $i['product_id'] ?? 0 ) ); } );
		$ok      = PlanUnit::check( $e, $covered, false );
		if ( ! is_wp_error( $ok ) ) {
			return null;
		}
		$ok->add_data( array( 'status' => 400 ) );
		return $ok;
	}

	public static function on_created( $booking ): void {
		if ( null !== self::$pending && is_array( $booking ) ) {
			ProfileService::capture( $booking, self::$pending, 'customer' );
		}
	}

	/** A pay-now booking is held and announced later, so keep its choices as soon as the row exists. */
	public static function after_booking( $response, $server, $request ) {
		if ( null !== self::$pending && self::is_booking_post( $request ) && $response instanceof \WP_REST_Response && ! $response->is_error() ) {
			$ref     = (string) ( $response->get_data()['reference'] ?? '' );
			$booking = '' !== $ref ? ( new BookingRepository() )->find_by_public_id( $ref ) : null;
			if ( $booking && ! ProfileStore::visits_for( (int) $booking['id'] ) ) {
				ProfileService::capture( $booking, self::$pending, 'customer' );
			}
			self::$pending = null;
		}
		return $response;
	}

	/* ---------- privacy tools ---------- */

	public static function exporters( $list ) {
		$list['hvacb-profiles'] = array( 'exporter_friendly_name' => __( 'HVACB service profiles', 'hvacb' ), 'callback' => array( __CLASS__, 'export' ) );
		return $list;
	}

	public static function erasers( $list ) {
		$list['hvacb-profiles'] = array( 'eraser_friendly_name' => __( 'HVACB service profiles', 'hvacb' ), 'callback' => array( __CLASS__, 'erase' ) );
		return $list;
	}

	public static function export( $email ): array {
		$data = array();
		foreach ( ProfileStore::by_email( (string) $email ) as $p ) {
			$type  = ProfileTypes::by_key( (string) $p['type'] );
			$items = array( array( 'name' => __( 'Name', 'hvacb' ), 'value' => (string) $p['label'] ) );
			foreach ( ProfileRules::flat( $p['values'] ) as $k => $v ) {
				$items[] = array( 'name' => $type['fields'][ $k ]['label'] ?? $k, 'value' => ProfileRules::display( $type, (string) $k, (string) $v ) );
			}
			$data[] = array( 'group_id' => 'hvacb-profiles', 'group_label' => __( 'Service profiles', 'hvacb' ), 'item_id' => 'profile-' . (int) $p['id'], 'data' => $items );
		}
		foreach ( ProfileStore::by_email( (string) $email ) as $p ) {
			foreach ( ProfileStore::warranties( (int) $p['id'], current_time( 'Y-m-d' ) ) as $w ) {
				$data[] = array( 'group_id' => 'hvacb-warranties', 'group_label' => __( 'Warranties', 'hvacb' ), 'item_id' => 'warranty-' . (int) $p['id'] . '-' . (int) $w['id'], 'data' => array(
					array( 'name' => __( 'What is covered', 'hvacb' ), 'value' => (string) $w['warranty_note'] ),
					array( 'name' => __( 'Valid until', 'hvacb' ), 'value' => function_exists( 'mysql2date' ) && ProfileRules::is_date( (string) $w['warranty_until'] ) ? (string) mysql2date( get_option( 'date_format' ), (string) $w['warranty_until'] ) : (string) $w['warranty_until'] ),
				) );
			}
		}
		return array( 'data' => $data, 'done' => true );
	}

	public static function erase( $email ): array {
		$n = ProfileStore::erase( (string) $email );
		return array( 'items_removed' => $n, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}
}
