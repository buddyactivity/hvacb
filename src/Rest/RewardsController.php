<?php
namespace HVACB\Rest;

use HVACB\Growth\RedemptionStore;
use HVACB\Growth\RewardsService;
use HVACB\Growth\CustomerDirectory;
use HVACB\Support\EmailVerification;
use HVACB\Loyalty\RewardsPortal;
use HVACB\Loyalty\ScratchService;

defined( 'ABSPATH' ) || exit;

/** GET hvacb/v1/rewards/mine: the signed-in customer's points activity, held rewards and scratch cards. POST rewards/scratch/<id>/reveal opens one card. Never cached. */
final class RewardsController {
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/mine', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'mine' ), 'permission_callback' => static function () { return is_user_logged_in(); } ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/scratch/(?P<id>\d+)/reveal', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'reveal' ), 'permission_callback' => static function () { return is_user_logged_in(); } ) );
		// Purpose- and browser-bound email OTP: no WordPress login is required to view the *owner's* cards.
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/otp/send', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'otp_send' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/otp/verify', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'otp_verify' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/verified', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'mine_verified' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( HVACB_REST_NAMESPACE, '/rewards/scratch/(?P<id>\d+)/reveal-verified', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'reveal_verified' ), 'permission_callback' => '__return_true' ) );
	}

	public static function mine() {
		$uid = get_current_user_id();
		$res = rest_ensure_response( array( 'activity' => self::activity( $uid ), 'rewards' => self::rewards( $uid ), 'scratch' => self::scratch( $uid ) ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	/** A card already issued can still be opened if the owner later pauses the campaign. */
	public static function reveal( \WP_REST_Request $req ) {
		$out = RewardsService::enabled() ? ScratchService::reveal( get_current_user_id(), (int) $req['id'] ) : array( 'ok' => false, 'error' => 'unavailable' );
		$res = rest_ensure_response( $out );
		$res->set_status( ! empty( $out['ok'] ) ? 200 : ( 'not_found' === ( $out['error'] ?? '' ) ? 404 : 409 ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	public static function otp_send( \WP_REST_Request $request ) {
		if ( ! RewardsService::enabled() ) { return new \WP_Error( 'unavailable', 'Rewards are unavailable.', array( 'status' => 503 ) );
		}
		return EmailVerification::send( 'rewards', (string) $request->get_param( 'email' ) );
	}

	public static function otp_verify( \WP_REST_Request $request ) {
		if ( ! RewardsService::enabled() ) { return new \WP_Error( 'unavailable', 'Rewards are unavailable.', array( 'status' => 503 ) );
		}
		return EmailVerification::verify( 'rewards', (string) $request->get_param( 'email' ), (string) $request->get_param( 'code' ) );
	}

	/** Only the email verified in this same browser, for this exact purpose, may read/reveal cards. */
	private static function verified_user( \WP_REST_Request $request ) {
		if ( ! RewardsService::enabled() ) { return new \WP_Error( 'unavailable', 'Rewards are unavailable.', array( 'status' => 503 ) );
		}
		$email = strtolower( trim( sanitize_email( (string) $request->get_param( 'email' ) ) ) );
		if ( ! is_email( $email ) || ! EmailVerification::is_verified( 'rewards', $email ) ) {
			return new \WP_Error( 'verification_required', 'Verify this email address to see your rewards.', array( 'status' => 403 ) );
		}
		$user_id = (int) ( new CustomerDirectory() )->user_id_for_email( $email );
		if ( $user_id < 1 ) {
			return new \WP_Error( 'account_pending', 'Rewards are not linked to this verified email yet.', array( 'status' => 409 ) );
		}
		return $user_id;
	}

	public static function mine_verified( \WP_REST_Request $request ) {
		$uid = self::verified_user( $request );
		if ( is_wp_error( $uid ) ) { return $uid;
		}
		$res = rest_ensure_response( array( 'activity' => self::activity( $uid ), 'rewards' => self::rewards( $uid ), 'scratch' => self::scratch( $uid ) ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	public static function reveal_verified( \WP_REST_Request $request ) {
		$uid = self::verified_user( $request );
		if ( is_wp_error( $uid ) ) { return $uid;
		}
		$out = ScratchService::reveal( $uid, (int) $request['id'] );
		$res = rest_ensure_response( $out );
		$res->set_status( ! empty( $out['ok'] ) ? 200 : ( 'not_found' === ( $out['error'] ?? '' ) ? 404 : 409 ) );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	private static function scratch( int $uid ): array {
		return RewardsService::enabled() ? ScratchService::for_user( $uid ) : array();
	}

	private static function activity( int $uid ): array {
		global $wpdb;
		if ( ! function_exists( 'mycred' ) || ! RewardsService::enabled() ) {
			return array();
		}
		$table = mycred()->log_table ?? '';
		if ( '' === $table ) {
			return array();
		}
		$type = defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ref, creds, time FROM {$table} WHERE user_id = %d AND ctype = %s AND ref LIKE %s ORDER BY id DESC LIMIT 20", $uid, $type, 'hvacb\_%' ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( $rows as $r ) {
			$a = RewardsPortal::activity( $r, wp_date( 'j M Y', (int) $r['time'] ) );
			if ( $a ) {
				$a['label'] = __( $a['label'], 'hvacb' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				$out[]      = $a;
			}
		}
		return array_slice( $out, 0, 15 );
	}

	private static function rewards( int $uid ): array {
		$out = array();
		foreach ( ( new RedemptionStore() )->for_user( $uid ) as $r ) {
			$c = RewardsPortal::reward_card( $r );
			if ( $c ) {
				$c['hint'] = __( $c['hint'], 'hvacb' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				$out[]     = $c;
			}
		}
		return $out;
	}
}
