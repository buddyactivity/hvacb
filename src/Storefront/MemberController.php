<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * GET hvacb/v1/storefront/me: the signed-in customer's name and points. The page asks for it after it
 * paints, so the public HTML is the same for everyone and can be cached.
 */
final class MemberController {
	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/storefront/me', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'me' ),
			'permission_callback' => static function () { return is_user_logged_in(); },
		) );
	}

	public static function me( \WP_REST_Request $request ) {
		$user     = wp_get_current_user();
		$response = rest_ensure_response( array(
			'name'        => (string) $user->display_name,
			'first'       => (string) ( get_user_meta( $user->ID, 'first_name', true ) ?: $user->display_name ),
			'email'       => (string) $user->user_email,
			'rewards_url' => Settings::page_url( 'rewards' ),
			'rewards'     => Rewards::member( (int) $user->ID ),
			'plans'       => (array) apply_filters( 'hvacb_storefront_member_plans', array(), $user ),
		) );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
