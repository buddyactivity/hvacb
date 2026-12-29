<?php
namespace HVACB\Analytics;

use HVACB\Admin\Bookings\Scope;
use HVACB\Admin\DashboardData;

defined( 'ABSPATH' ) || exit;

/** GET hvacb/v1/dashboard: every figure the Owner Dashboard shows for one date range and one comparison. Read-only. */
final class DashboardApi {
	const CACHE_PREFIX = 'hvacb_dash2_';

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( HVACB_REST_NAMESPACE, '/dashboard', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get' ),
			'permission_callback' => array( __CLASS__, 'can' ),
			'args'                => array(
				'preset'    => array( 'type' => 'string', 'enum' => Period::PRESETS, 'default' => 'l30' ),
				'month'     => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 11 ),
				'year'      => array( 'type' => 'integer', 'minimum' => 2000, 'maximum' => 2100 ),
				'year_only' => array( 'type' => 'integer', 'minimum' => 2000, 'maximum' => 2100 ),
				'from'      => array( 'type' => 'string', 'validate_callback' => array( __CLASS__, 'date_ok' ) ),
				'to'        => array( 'type' => 'string', 'validate_callback' => array( __CLASS__, 'date_ok' ) ),
				'cmp'       => array( 'type' => 'string', 'enum' => Period::COMPARE, 'default' => 'prev' ),
				'cs'        => array( 'type' => 'string', 'validate_callback' => array( __CLASS__, 'date_ok' ) ),
				'ce'        => array( 'type' => 'string', 'validate_callback' => array( __CLASS__, 'date_ok' ) ),
				'gran'      => array( 'type' => 'string', 'enum' => array( 'auto', 'day', 'week', 'month', 'year' ), 'default' => 'auto' ),
			),
		) );
	}

	public static function date_ok( $v ): bool {
		return '' === $v || Period::valid_date( $v );
	}

	/** Owner and managers only. A team member sees their own limited view, never the business figures. */
	public static function can(): bool {
		return is_user_logged_in() && current_user_can( 'hvacb_manage_bookings' ) && 0 === (int) Scope::staff_id();
	}

	public static function get( \WP_REST_Request $r ) {
		$today = current_time( 'Y-m-d' );
		$first = Metrics::first_date();
		$q     = array(
			'preset' => (string) $r->get_param( 'preset' ), 'month' => $r->get_param( 'month' ), 'year' => $r->get_param( 'year' ),
			'year_only' => $r->get_param( 'year_only' ), 'from' => (string) $r->get_param( 'from' ), 'to' => (string) $r->get_param( 'to' ),
		);
		$p     = Period::resolve( $q, $today, $first );
		$cmp   = Period::compare( $p, (string) $r->get_param( 'cmp' ), (string) $r->get_param( 'cs' ), (string) $r->get_param( 'ce' ) );
		$gran  = Period::gran_for( $p['days'], (string) $r->get_param( 'gran' ) );

		$key    = self::CACHE_PREFIX . md5( wp_json_encode( array( $p, $cmp, $gran, $first, (int) get_option( 'hvacb_dash_ver', 0 ) ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			$cached['cached'] = true;
			$cached['live']   = Metrics::live(); // live figures are never cached
			return rest_ensure_response( $cached );
		}

		$has_data = '' !== $first;
		$now      = $has_data && $p['e'] >= $first ? Metrics::snapshot( $p['s'], $p['e'] ) : null;
		$prev     = null; $cmp_missing = false; $cmp_partial = false;
		if ( $cmp ) {
			if ( ! $has_data || $cmp['e'] < $first ) {
				$cmp_missing = true;
			} else {
				$prev        = Metrics::snapshot( $cmp['s'], $cmp['e'] );
				$cmp_partial = $cmp['s'] < $first;
			}
		}
		$series      = $now ? Metrics::series( $p['s'], $p['e'], $gran ) : null;
		$prev_series = $prev ? Metrics::series( $cmp['s'], $cmp['e'], $gran ) : null;

		$out = array(
			'ok'          => true,
			'cached'      => false,
			'generated'   => gmdate( 'c' ),
			'today'       => $today,
			'data_start'  => $first,
			'currency'    => DashboardData::currency(),
			'period'      => $p,
			'compare'     => $cmp,
			'gran'        => $gran,
			'now'         => $now,
			'prev'        => $prev,
			'cmp_missing' => $cmp_missing,
			'cmp_partial' => $cmp_partial,
			'series'      => $series,
			'prev_series' => $prev_series,
			'services'    => $now ? Metrics::services( $p['s'], $p['e'] ) : array(),
			'team'        => $now ? Metrics::team( $p['s'], $p['e'] ) : array(),
			'busy'        => $now ? Metrics::busy( $p['s'], $p['e'] ) : array( 'grid' => array(), 'total' => 0 ),
			'rewards'     => $now ? Metrics::rewards( $p['s'], $p['e'] ) : null,
		);
		// Periods that include today change all day: keep them 5 minutes. Finished periods change rarely: 1 hour.
		set_transient( $key, $out, $p['e'] >= $today ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		$out['live'] = Metrics::live();
		return rest_ensure_response( $out );
	}
}
