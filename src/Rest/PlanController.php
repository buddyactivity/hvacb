<?php
namespace HVACB\Rest;

use HVACB\Catalogue\LineResolver;
use HVACB\Plans\PlanService;
use HVACB\Support\EmailVerification;
use HVACB\Support\PhoneNormalizer;
use HVACB\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * POST hvacb/v1/plans/options: which of this customer's plans would cover the cart, and for how much.
 * Only a signed-in owner of the email, a verified email, or a team member serving a customer may ask,
 * so the answer never reveals what a stranger holds. The amount shown is a preview: the booking recomputes it.
 */
final class PlanController {

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/plans/mine', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'mine' ), 'permission_callback' => static function () { return is_user_logged_in(); } ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/plans/options', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'options' ), 'permission_callback' => '__return_true' ) );
	}

	/** The signed-in customer's own plans and recent history, newest purchases first. Never cached. */
	public static function mine() {
		$res = rest_ensure_response( array( 'plans' => self::my_plans() ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	private static function my_plans(): array {
		if ( ! PlanService::enabled() ) {
			return array();
		}
		$user = wp_get_current_user();
		$out  = array();
		foreach ( PlanService::customer_views( (string) $user->user_email, (int) $user->ID ) as $v ) {
			if ( 'cancelled' === $v['live'] ) {
				continue;
			}
			$next = \HVACB\Plans\VisitRules::is_scheduled( $v['rules']['visits'] ?? array() ) ? \HVACB\Plans\VisitService::next_for( (int) $v['id'] ) : null;
			$ends = $v['expires_on'] ? wp_date( 'j M Y', strtotime( $v['expires_on'] . ' 12:00:00' ) ) : '';
			$card  = \HVACB\Plans\PlanPortal::card( $v, \HVACB\Plans\EntitlementStore::ledger( (int) $v['id'] ), $next, PlanService::unit_word( $v, (int) $v['balance'] ), $ends );
			$card['unit_note'] = class_exists( '\\HVACB\\Profiles\\PlanUnit' ) ? \HVACB\Profiles\PlanUnit::term( (int) $v['id'] ) : '';
			$out[]  = $card;
		}
		return $out;
	}

	public static function options( \WP_REST_Request $req ) {
		if ( ! PlanService::enabled() ) {
			return rest_ensure_response( array( 'verified' => false, 'plans' => array() ) );
		}
		if ( ! RateLimiter::hit( 'plan_options', 60, 60 ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'hvacb' ), array( 'status' => 429 ) );
		}
		$body  = (array) $req->get_json_params();
		$email = strtolower( trim( (string) ( $body['email'] ?? '' ) ) );
		$email = is_email( $email ) && ! \HVACB\Booking\BookingRules::is_sentinel( $email ) ? $email : '';
		$phone = PhoneNormalizer::normalize( (string) ( $body['phone'] ?? '' ) );
		$staff = ! empty( $body['staff_entry'] ) && is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' );
		$owner = ! $staff && '' !== $email && is_user_logged_in() && strtolower( wp_get_current_user()->user_email ) === $email;
		$ok    = $staff || $owner || ( '' !== $email && EmailVerification::is_verified( 'booking', $email ) );
		if ( ! $ok || ( '' === $email && ( ! $staff || '' === $phone ) ) ) {
			return rest_ensure_response( array( 'verified' => false, 'plans' => array() ) );
		}
		$items = (array) ( $body['items'] ?? array() );
		if ( ! $items || count( $items ) > 20 ) {
			return rest_ensure_response( array( 'verified' => true, 'plans' => array() ) );
		}
		$resolver = new LineResolver();
		$lines    = array();
		foreach ( $items as $sel ) {
			$line = $resolver->resolve( (array) $sel );
			if ( is_wp_error( $line ) ) {
				return new \WP_Error( $line->get_error_code(), $line->get_error_message(), array( 'status' => 400 ) );
			}
			$lines[] = $line;
		}
		$user = $owner ? get_current_user_id() : 0;
		$ctx = PlanService::context( $body, $staff ) + array( 'plan_id' => absint( $body['plan_id'] ?? 0 ) );
		$judge = class_exists( '\\HVACB\\Profiles\\Profiles' ) && \HVACB\Profiles\ProfileSettings::type();
		if ( $judge ) {
			\HVACB\Profiles\Profiles::preview( is_array( $body['profiles'] ?? null ) ? $body['profiles'] : array() );
		}
		$plans = PlanService::options( $email, $user, $lines, $staff ? $phone : '', $ctx );
		if ( $judge ) {
			\HVACB\Profiles\Profiles::preview( null );
		}
		return rest_ensure_response( array( 'verified' => true, 'plans' => $plans ) );
	}
}
