<?php
namespace HVACB\Rest;

use HVACB\Availability\AvailabilityService;
use HVACB\Availability\StaffPicker;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * Takes over /staff and /slots so the booking form follows "How is work assigned?":
 * the public list of team members exists only when customers choose, and times come only
 * from people who can do the services in the cart. Same response shapes as before.
 */
final class AssignmentRoutes {

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ), 20 );
		// Choosing a person is optional for the customer ("anyone available" is always allowed).
		add_filter( 'option_hvacb_booking', array( __CLASS__, 'optional_choice' ) );
	}

	public static function optional_choice( $value ) {
		if ( is_array( $value ) ) {
			$value['require_staff'] = 0;
		}
		return $value;
	}

	public static function routes(): void {
		$ns = HVACB_REST_NAMESPACE;
		register_rest_route( $ns, '/staff', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'staff' ), 'permission_callback' => '__return_true' ), true );
		register_rest_route( $ns, '/slots', array(
			'methods' => 'GET,POST', 'callback' => array( __CLASS__, 'slots' ), 'permission_callback' => '__return_true',
			'args' => array(
				'date'  => array( 'required' => true, 'validate_callback' => static function ( $v ) { return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ); } ),
				'items' => array( 'required' => true ),
				'staff' => array( 'default' => 0, 'sanitize_callback' => 'absint' ),
			),
		), true );
	}

	private static function is_team(): bool {
		return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' );
	}

	public static function staff() {
		global $wpdb;
		$mode = Assignment::mode();
		$rows = array();
		if ( self::is_team() || AssignmentRules::CUSTOMER === $mode ) {
			$rows = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}hvacb_staff WHERE status = 'active' ORDER BY name", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$limits = Assignment::restrictions();
		$res    = rest_ensure_response( array(
			'staff'       => array_map( static function ( $r ) use ( $limits ) {
				return array( 'id' => (int) $r['id'], 'name' => $r['name'], 'services' => array_values( $limits[ (int) $r['id'] ] ?? array() ) );
			}, $rows ),
			'mode'        => $mode,
			'word'        => Assignment::word(),
			'word_plural' => Assignment::word( true ),
		) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function slots( \WP_REST_Request $req ) {
		$original = BookingController::slots( $req );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$data  = $original instanceof \WP_REST_Response ? $original->get_data() : (array) $original;
		$body  = (array) $req->get_json_params();
		$items = is_array( $body['items'] ?? null ) ? $body['items'] : json_decode( (string) $req['items'], true );
		$pids  = array();
		foreach ( (array) $items as $sel ) {
			$pids[] = absint( ( (array) $sel )['product_id'] ?? 0 );
		}
		$pids      = array_values( array_filter( array_unique( $pids ) ) );
		$asked     = absint( $body['staff'] ?? $req['staff'] );
		$wanted    = ( self::is_team() || AssignmentRules::CUSTOMER === Assignment::mode() ) ? $asked : 0;
		$limits    = Assignment::restrictions();
		if ( ! $limits && $wanted === $asked ) {
			return $original; // nobody is restricted: the original answer is already right
		}
		$able = Assignment::eligible_ids( $pids );
		$ids  = $wanted ? ( in_array( $wanted, $able, true ) ? array( $wanted ) : array() ) : $able;
		$slots = array();
		if ( $ids ) {
			$by_staff = ( new AvailabilityService() )->slots_by_staff( $ids, (string) $data['date'], (int) $data['duration'] );
			foreach ( StaffPicker::union( $by_staff ) as $time => $who ) {
				$slots[] = $wanted ? array( 'time' => $time ) : array( 'time' => $time, 'available' => count( $who ) );
			}
		}
		$data['slots'] = $slots;
		return rest_ensure_response( $data );
	}
}
