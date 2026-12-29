<?php
namespace HVACB\Rest;

use HVACB\Notifications\InboxLanes;
use HVACB\Notifications\InboxQuery;
use HVACB\Notifications\NotificationThreads;
use HVACB\Reputation\Cases;

defined( 'ABSPATH' ) || exit;

/**
 * The Inbox screen's own endpoints, so marking something read or putting it
 * aside does not reload the page. Every route is logged-in, capability-checked
 * and nonce-checked by WordPress through the REST cookie nonce; the read model
 * re-checks per-row access on top of that.
 *
 * Nothing here sends a message or moves money. Booking actions keep going
 * through BookingActions, which has its own per-booking nonces.
 */
final class InboxRoutes {

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function permitted(): bool {
		return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' );
	}

	public static function routes(): void {
		$namespace = HVACB_REST_NAMESPACE;

		register_rest_route( $namespace, '/inbox', array(
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'list_rows' ),
			'args'                => array(
				'lane'   => array( 'sanitize_callback' => 'sanitize_key' ),
				'filter' => array( 'sanitize_callback' => 'sanitize_key' ),
				'offset' => array( 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $namespace, '/inbox/threads/(?P<id>[0-9]+)/read', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'mark_read' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );

		register_rest_route( $namespace, '/inbox/threads/(?P<id>[0-9]+)/timeline', array(
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'timeline' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );

		register_rest_route( $namespace, '/inbox/threads/(?P<id>[0-9]+)/snooze', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'snooze' ),
			'args'                => array(
				'id'    => array( 'sanitize_callback' => 'absint' ),
				'hours' => array( 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( $namespace, '/inbox/read-all', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'read_all' ),
		) );

		register_rest_route( $namespace, '/inbox/cases/(?P<id>[0-9]+)/status', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'permission_callback' => array( __CLASS__, 'permitted' ),
			'callback'            => array( __CLASS__, 'case_status' ),
			'args'                => array(
				'id'     => array( 'sanitize_callback' => 'absint' ),
				'status' => array( 'sanitize_callback' => 'sanitize_key' ),
			),
		) );
	}

	private static function privately( array $payload ) {
		$response = rest_ensure_response( $payload );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	public static function list_rows( \WP_REST_Request $request ) {
		$lane = (string) $request->get_param( 'lane' );
		if ( '' !== $lane && ! in_array( $lane, InboxLanes::lanes(), true ) ) {
			$lane = '';
		}
		$filter = (string) $request->get_param( 'filter' );
		if ( ! in_array( $filter, array( 'all', 'mine', 'unassigned' ), true ) ) {
			$filter = 'all';
		}
		$page = InboxQuery::page(
			get_current_user_id(),
			$lane,
			$filter,
			(int) $request->get_param( 'offset' )
		);
		return self::privately( $page );
	}

	public static function mark_read( \WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! NotificationThreads::mark_read( get_current_user_id(), $id ) ) {
			return new \WP_Error( 'hvacb_inbox_read_failed', __( 'That update is no longer available to your account.', 'hvacb' ), array( 'status' => 404 ) );
		}
		return self::privately( array( 'read' => true, 'thread' => $id ) );
	}

	public static function timeline( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$events = InboxQuery::timeline( get_current_user_id(), $id );
		if ( ! $events ) {
			return new \WP_Error( 'hvacb_inbox_timeline_empty', __( 'There is no history you can see for this job.', 'hvacb' ), array( 'status' => 404 ) );
		}
		return self::privately( array( 'events' => $events ) );
	}

	public static function snooze( \WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$hours = (int) $request->get_param( 'hours' );
		$ok    = 0 === $hours
			? InboxQuery::unsnooze( get_current_user_id(), $id )
			: InboxQuery::snooze( get_current_user_id(), $id, $hours );
		if ( ! $ok ) {
			return new \WP_Error( 'hvacb_inbox_snooze_failed', __( 'That update could not be put aside. Pick one of the offered times.', 'hvacb' ), array( 'status' => 400 ) );
		}
		return self::privately( array( 'snoozed' => $hours > 0, 'hours' => $hours ) );
	}

	public static function read_all() {
		return self::privately( array( 'marked' => InboxQuery::mark_all_read( get_current_user_id() ) ) );
	}

	public static function case_status( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$status = (string) $request->get_param( 'status' );
		if ( ! Cases::update_status( $id, $status ) ) {
			return new \WP_Error( 'hvacb_inbox_case_failed', __( 'That status change was not allowed.', 'hvacb' ), array( 'status' => 400 ) );
		}
		return self::privately( array( 'status' => $status ) );
	}
}
