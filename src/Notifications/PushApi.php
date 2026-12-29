<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/** First-party subscription API. All routes require active WordPress auth. */
final class PushApi {
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function permitted(): bool {
		return is_user_logged_in() && (bool) RecipientAccess::principal_for( get_current_user_id() );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/preferences', array(
			array( 'methods' => \WP_REST_Server::READABLE,
				'permission_callback' => array( __CLASS__, 'permitted' ),
				'callback' => array( __CLASS__, 'preferences' ) ),
			array( 'methods' => \WP_REST_Server::CREATABLE,
				'permission_callback' => array( __CLASS__, 'permitted' ),
				'callback' => array( __CLASS__, 'save_preferences' ) ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/push/status', array(
			'methods' => \WP_REST_Server::READABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'status' ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/push/devices', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'subscribe' ),
		) );
		register_rest_route( HVACB_REST_NAMESPACE, '/notifications/push/devices/(?P<id>[0-9]+)', array(
			'methods' => \WP_REST_Server::DELETABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback' => array( __CLASS__, 'revoke' ),
			'args' => array( 'id' => array( 'sanitize_callback' => 'absint', 'validate_callback' => 'is_numeric' ) ),
		) );
	}

	public static function preferences() {
		$values = RecipientPreferences::for_user( get_current_user_id() );
		if ( null === $values ) { return new \WP_Error(
			'hvacb_preferences_identity', __( 'Verify your account to edit preferences.', 'hvacb' ),
			array( 'status' => 403 )
		);
		}
		$resp = rest_ensure_response( array( 'preferences' => $values ) );
		$resp->header( 'Cache-Control', 'private, no-store' );
		return $resp;
	}

	public static function save_preferences( \WP_REST_Request $request ) {
		$raw = $request->get_param( 'preferences' );
		if ( ! is_array( $raw ) ) { return new \WP_Error(
			'hvacb_preferences_invalid', __( 'Invalid preferences.', 'hvacb' ),
			array( 'status' => 400 )
		);
		}
		$values = RecipientPreferences::save_current( $raw );
		if ( null === $values ) { return new \WP_Error(
			'hvacb_preferences_save_failed', __( 'Could not save preferences.', 'hvacb' ),
			array( 'status' => 400 )
		);
		}
		$resp = rest_ensure_response( array( 'saved' => true, 'preferences' => $values ) );
		$resp->header( 'Cache-Control', 'private, no-store' );
		return $resp;
	}

	public static function status() {
		$config = PushConfiguration::status();
		$out = array(
			'ready' => (bool) $config['ready'],
			'publicKey' => (string) $config['public_key'],
			'devices' => PushDevices::list_for( get_current_user_id() ),
			'transport' => $config['ready'] ? 'available' : 'not_configured',
		);
		$resp = rest_ensure_response( $out );
		$resp->header( 'Cache-Control', 'private, no-store' );
		return $resp;
	}

	public static function subscribe( \WP_REST_Request $request ) {
		if ( ! PushConfiguration::ready() ) {
			return new \WP_Error( 'hvacb_push_unavailable', __( 'Notifications are not yet configured.', 'hvacb' ), array( 'status' => 503 ) );
		}
		$raw = $request->get_param( 'subscription' );
		if ( ! is_array( $raw ) ) {
			return new \WP_Error( 'hvacb_push_invalid', __( 'Invalid device subscription.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$uid = get_current_user_id();
		$principal = RecipientAccess::principal_for( $uid );
		$claimed = sanitize_key( (string) $request->get_param( 'audience' ) );
		if ( ! $principal || $claimed !== (string) $principal['type'] ) {
			return new \WP_Error( 'hvacb_push_wrong_audience',
				__( 'Please open the correct customer or team app before enabling notifications.', 'hvacb' ),
				array( 'status' => 403 ) );
		}
		$key = 'hvacb_device_' . $uid;
		$attempts = (int) get_transient( $key );
		if ( $attempts >= 12 ) {
			return new \WP_Error( 'hvacb_push_rate_limited', __( 'Too many registration attempts. Please try later.', 'hvacb' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $attempts + 1, HOUR_IN_SECONDS );
		$result = PushDevices::store( $uid, $raw );
		if ( ! $result['ok'] ) {
			return new \WP_Error( 'hvacb_push_' . sanitize_key( $result['error'] ?? 'invalid' ),
				__( 'Could not register this device.', 'hvacb' ), array( 'status' => 400 ) );
		}
		$resp = rest_ensure_response( array( 'subscribed' => true, 'deviceId' => (int) $result['id'] ) );
		$resp->header( 'Cache-Control', 'private, no-store' );
		return $resp;
	}

	public static function revoke( \WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! PushDevices::revoke( get_current_user_id(), $id ) ) {
			return new \WP_Error( 'hvacb_push_device_missing', __( 'Device not found.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$resp = rest_ensure_response( array( 'revoked' => true ) );
		$resp->header( 'Cache-Control', 'private, no-store' );
		return $resp;
	}
}
