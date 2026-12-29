<?php
namespace HVACB\Rest;

use HVACB\Loyalty\StatementService;

defined( 'ABSPATH' ) || exit;

/**
 * GET hvacb/v1/ledger/contact/<id>: one customer's loyalty statement, for the Bit CRM contact page panel.
 * Read-only. Needs the "Rewards and loyalty" permission, and Staff only get customers they own (same rule as the ledger page).
 */
final class LedgerController {

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			HVACB_REST_NAMESPACE,
			'/ledger/contact/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'contact' ),
				'permission_callback' => static function () {
					return current_user_can( 'hvacb_manage_rewards' );
				},
			)
		);
	}

	public static function contact( \WP_REST_Request $req ) {
		$id = (int) $req['id'];
		if ( ! StatementService::can_view( $id ) ) {
			return new \WP_Error( 'not_found', __( 'Customer not found.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$stmt = StatementService::build( $id );
		if ( ! $stmt ) {
			return new \WP_Error( 'not_found', __( 'Customer not found.', 'hvacb' ), array( 'status' => 404 ) );
		}
		$f    = array(
			'view' => sanitize_key( (string) $req->get_param( 'view' ) ),
			'type' => sanitize_key( (string) $req->get_param( 'type' ) ),
			'from' => sanitize_text_field( (string) $req->get_param( 'from' ) ),
			'to'   => sanitize_text_field( (string) $req->get_param( 'to' ) ),
			'q'    => sanitize_text_field( (string) $req->get_param( 'q' ) ),
		);
		$rows  = StatementService::filter( $stmt['rows'], $f );
		$total = count( $rows );
		$page  = max( 1, (int) $req->get_param( 'page' ) );
		$rows  = array_slice( $rows, ( $page - 1 ) * StatementService::PER_PAGE, StatementService::PER_PAGE );

		$res = rest_ensure_response(
			array(
				'name'     => $stmt['contact']['name'],
				'summary'  => StatementService::summary_text( $stmt ),
				'no_email' => '' === $stmt['contact']['email'],
				'total'    => $total,
				'pages'    => (int) ceil( $total / StatementService::PER_PAGE ),
				'page'     => $page,
				'rows'     => array_map( array( StatementService::class, 'present' ), $rows ),
				'full_url' => add_query_arg( array( 'page' => 'hvacb-rewards-settings', 'tab' => 'history', 'customer' => $id ), admin_url( 'admin.php' ) ),
			)
		);
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}
}
