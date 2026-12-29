<?php
/**
 * Shared-hosting load harness. Dev-tools only (see DevTools): seeds synthetic bookings and
 * order links, times the real background-sweep and dashboard queries, and removes everything
 * it created. Every row it writes carries a marker so cleanup is exact:
 *
 *   bookings.source     = 'perfseed'   (and is_test = 1)
 *   order_links.provider = 'perfseed'
 *
 * It writes with raw bulk SQL and fires no booking hooks, so no email, CRM sync, loyalty
 * posting or notification is ever triggered by seeding.
 *
 * @package HVACB
 */

namespace HVACB\QA;

defined( 'ABSPATH' ) || exit;

final class PerfHarness {

	const MARKER   = 'perfseed';
	const MAX_SEED = 60000;

	public static function register(): void {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
	}

	private static function bookings(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_bookings';
	}

	private static function links(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_order_links';
	}

	/** Rows this harness owns, per table. */
	public static function counts(): array {
		global $wpdb;
		$b = self::bookings();
		$l = self::links();
		return array(
			'seeded_bookings'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$b} WHERE source = %s", self::MARKER ) ),
			'seeded_order_links' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$l} WHERE provider = %s", self::MARKER ) ),
			'total_bookings'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$b}" ),
			'total_order_links'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l}" ),
		);
	}

	/**
	 * Grow the seeded set to $target rows by repeated doubling.
	 *
	 * @param int $target Desired number of seeded bookings.
	 */
	public static function seed( int $target ): array {
		global $wpdb;
		$target = max( 0, min( self::MAX_SEED, $target ) );
		$b      = self::bookings();
		$l      = self::links();
		$t0     = microtime( true );

		$have = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$b} WHERE source = %s", self::MARKER ) );
		if ( 0 === $have && $target > 0 ) {
			if ( false === self::seed_first_row() ) {
				return array( 'success' => false, 'error' => 'seed_row_failed', 'db_error' => $wpdb->last_error );
			}
			$have = 1;
		}

		$steps = 0;
		while ( $have > 0 && $have < $target && $steps < 40 ) {
			$want = min( $have, $target - $have );
			// Doubling copy. UUID() keeps the unique keys unique; the date spread keeps
			// index selectivity realistic rather than every row sharing one day.
			$sql = "INSERT INTO {$b}
				(business_id, booking_id, idempotency_key, status, booking_mode, source, is_test,
				 customer_name, customer_email, customer_phone, appointment_date,
				 currency, subtotal_minor, total_minor, paid_minor, payment_state, payment_method,
				 confirmation_status, fulfilment_status, completed_at, created_at, updated_at)
				SELECT business_id,
				       CONCAT('PERF-', UUID()),
				       CONCAT('PERF-', UUID()),
				       status, booking_mode, source, 1,
				       customer_name,
				       CONCAT('perf', FLOOR(RAND()*100000), '@seed.invalid'),
				       customer_phone,
				       DATE_SUB(CURDATE(), INTERVAL FLOOR(RAND()*365) DAY),
				       currency, subtotal_minor, total_minor, paid_minor, payment_state, payment_method,
				       confirmation_status, fulfilment_status,
				       DATE_SUB(UTC_TIMESTAMP(), INTERVAL FLOOR(RAND()*365) DAY),
				       DATE_SUB(UTC_TIMESTAMP(), INTERVAL FLOOR(RAND()*365) DAY),
				       UTC_TIMESTAMP()
				  FROM (SELECT * FROM {$b} WHERE source = %s LIMIT %d) AS s";
			if ( false === $wpdb->query( $wpdb->prepare( $sql, self::MARKER, $want ) ) ) { // phpcs:ignore WordPress.DB
				return array( 'success' => false, 'error' => 'double_failed', 'db_error' => $wpdb->last_error, 'at' => $have );
			}
			$have += $want;
			++$steps;
		}

		// One order link per seeded booking that has none yet. About 1 in 50 is left in the
		// state the five-minute sweep looks for, which is the realistic worst case.
		$linked = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB
			"INSERT INTO {$l}
				(booking_id, role, provider, state, order_id, request_key_hash, payload_hash,
				 paid_event_fired, cancel_done, last_synced_at, created_at, updated_at)
			 SELECT b.id, 'primary', %s,
			        CASE WHEN b.id %% 50 = 0 THEN 'created' WHEN b.id %% 97 = 0 THEN 'ready' ELSE 'settled' END,
			        b.id,
			        SHA2(CONCAT('perf', b.id, UUID()), 256),
			        SHA2(CONCAT('pay', b.id), 256),
			        CASE WHEN b.id %% 50 = 0 OR b.id %% 97 = 0 THEN 0 ELSE 1 END,
			        0,
			        CASE WHEN b.id %% 50 = 0 THEN NULL ELSE UTC_TIMESTAMP() END,
			        b.created_at, UTC_TIMESTAMP()
			   FROM {$b} b
			   LEFT JOIN {$l} x ON x.booking_id = b.id AND x.provider = %s
			  WHERE b.source = %s AND x.id IS NULL",
			self::MARKER, self::MARKER, self::MARKER
		) );

		$out                     = self::counts();
		$out['success']          = true;
		$out['requested_target'] = $target;
		$out['doubling_steps']   = $steps;
		$out['links_inserted']   = false === $linked ? 0 : (int) $linked;
		$out['seconds']          = round( microtime( true ) - $t0, 3 );
		if ( false === $linked ) {
			$out['link_error'] = $wpdb->last_error;
		}
		return $out;
	}

	/** The single template row every later copy is made from. */
	private static function seed_first_row() {
		global $wpdb;
		$now = current_time( 'mysql', true );
		return $wpdb->insert( // phpcs:ignore WordPress.DB
			self::bookings(),
			array(
				'business_id'         => (int) get_option( 'hvacb_business_id', 1 ),
				'booking_id'          => 'PERF-' . wp_generate_uuid4(),
				'idempotency_key'     => 'PERF-' . wp_generate_uuid4(),
				'status'              => 'success',
				'booking_mode'        => 'scheduled',
				'source'              => self::MARKER,
				'is_test'             => 1,
				'customer_name'       => 'Perf Seed',
				'customer_email'      => 'perf0@seed.invalid',
				'customer_phone'      => '0000000000',
				'appointment_date'    => gmdate( 'Y-m-d' ),
				'currency'            => 'INR',
				'subtotal_minor'      => 250000,
				'total_minor'         => 250000,
				'paid_minor'          => 250000,
				'payment_state'       => 'paid',
				'payment_method'      => 'online',
				'confirmation_status' => 'confirmed',
				'fulfilment_status'   => 'completed',
				'completed_at'        => $now,
				'created_at'          => $now,
				'updated_at'          => $now,
			)
		);
	}

	/** Remove every row this harness created. */
	public static function cleanup(): array {
		global $wpdb;
		$t0    = microtime( true );
		$links = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::links() . ' WHERE provider = %s', self::MARKER ) ); // phpcs:ignore WordPress.DB
		$rows  = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::bookings() . ' WHERE source = %s', self::MARKER ) ); // phpcs:ignore WordPress.DB
		$out            = self::counts();
		$out['success'] = true;
		$out['deleted'] = array(
			'order_links' => false === $links ? 0 : (int) $links,
			'bookings'    => false === $rows ? 0 : (int) $rows,
		);
		$out['seconds'] = round( microtime( true ) - $t0, 3 );
		return $out;
	}

	/** The real queries the plugin runs in the background and on the dashboard. */
	private static function queries(): array {
		global $wpdb;
		$b = self::bookings();
		$l = self::links();
		$o = $wpdb->prefix . 'fct_orders';
		return array(
			'order_sweep_5min'       => "SELECT order_id FROM {$l}
				WHERE state IN ('created','ready') AND order_id IS NOT NULL AND cancel_done = 0
				AND (paid_event_fired = 0 OR last_synced_at IS NULL OR last_synced_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY))
				ORDER BY updated_at DESC LIMIT 50",
			'completed_sweep_5min'   => "SELECT b.id FROM {$b} b
				INNER JOIN {$l} l ON l.booking_id=b.id AND l.role='primary'
				INNER JOIN {$o} o ON o.id=l.order_id
				WHERE b.status='success' AND b.is_test=0 AND b.is_enquiry=0
				  AND b.fulfilment_status='completed' AND b.completed_at >= (UTC_TIMESTAMP() - INTERVAL 7 DAY)
				  AND l.state IN ('created','ready') AND o.type='payment'
				  AND o.payment_status='paid' AND o.status IN ('processing','on-hold','on_hold')
				  AND o.total_refund=0
				ORDER BY b.completed_at DESC LIMIT 40",
			'hold_sweep_5min'        => "SELECT id FROM {$b}
				WHERE payment_method IN ('upi','bank') AND payment_hold_expires_at IS NOT NULL
				  AND payment_hold_expires_at <= UTC_TIMESTAMP() AND status = 'success' AND paid_minor = 0
				  AND payment_evidence_status NOT IN ('reported','accepted')
				ORDER BY payment_hold_expires_at LIMIT 50",
			'dash_orders_stuck'      => "SELECT COUNT(*) FROM {$l} WHERE state = 'needs_attention'",
			'dash_repeat_customers'  => "SELECT COUNT(*) total, COALESCE(SUM(n > 1),0) repeaters FROM
				(SELECT LOWER(b.customer_email) e, COUNT(*) n FROM {$b} b
				 WHERE b.is_test = 0 AND b.customer_email <> '' GROUP BY e) x",
			'dash_repeat_revenue'    => "SELECT COUNT(*) n FROM {$b} b
				WHERE b.is_test = 0 AND b.customer_email <> '' AND b.confirmation_status = 'confirmed'
				  AND EXISTS (SELECT 1 FROM {$b} o WHERE LOWER(o.customer_email) = LOWER(b.customer_email)
				              AND o.id < b.id AND o.is_test = 0)",
			'dash_months'            => "SELECT DATE_FORMAT(b.created_at,'%Y-%m-01') m, COUNT(*) n
				FROM {$b} b WHERE b.is_test = 0 AND b.created_at >= (UTC_TIMESTAMP() - INTERVAL 13 MONTH) GROUP BY m",
		);
	}

	/**
	 * Time each query and return its plan. Read-only.
	 *
	 * @param int $runs Timed repeats per query (median reported).
	 */
	public static function bench( int $runs = 3 ): array {
		global $wpdb;
		$runs    = max( 1, min( 10, $runs ) );
		$results = array();
		foreach ( self::queries() as $name => $sql ) {
			$times = array();
			$rows  = 0;
			$err   = '';
			for ( $i = 0; $i < $runs; $i++ ) {
				$t = microtime( true );
				$r = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
				$times[] = ( microtime( true ) - $t ) * 1000;
				if ( $wpdb->last_error ) {
					$err = $wpdb->last_error;
					break;
				}
				$rows = is_array( $r ) ? count( $r ) : 0;
			}
			sort( $times );
			$plan     = $err ? array() : (array) $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
			$scan     = false;
			$filesort = false;
			$examined = 0;
			foreach ( $plan as $step ) {
				if ( 'ALL' === ( $step['type'] ?? '' ) ) {
					$scan = true;
				}
				if ( false !== strpos( (string) ( $step['Extra'] ?? '' ), 'filesort' ) ) {
					$filesort = true;
				}
				$examined += (int) ( $step['rows'] ?? 0 );
			}
			$results[ $name ] = array(
				'median_ms'      => round( $times[ (int) floor( count( $times ) / 2 ) ], 2 ),
				'max_ms'         => round( end( $times ), 2 ),
				'rows_returned'  => $rows,
				'rows_examined'  => $examined,
				'full_scan'      => $scan,
				'filesort'       => $filesort,
				'keys_used'      => implode( ',', array_filter( array_map( static function ( $s ) {
					return (string) ( $s['key'] ?? '' );
				}, $plan ) ) ),
				'error'          => $err,
			);
		}
		return array(
			'success'     => true,
			'runs'        => $runs,
			'scale'       => self::counts(),
			'php_peak_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
			'queries'     => $results,
		);
	}

	/** Indexes present on the tables this harness exercises. */
	public static function indexes(): array {
		global $wpdb;
		$out = array();
		foreach ( array( 'bookings', 'order_links' ) as $t ) {
			$table = $wpdb->prefix . 'hvacb_' . $t;
			$rows  = (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB
			$by    = array();
			foreach ( $rows as $r ) {
				$by[ (string) $r['Key_name'] ][] = (string) $r['Column_name'];
			}
			foreach ( $by as $k => $cols ) {
				$out[ $t ][] = $k . '(' . implode( ',', $cols ) . ')';
			}
		}
		$out['schema_version_installed'] = (int) get_option( 'hvacb_schema_version', 0 );
		$out['schema_version_code']      = \HVACB\Database\Schema::VERSION;
		return $out;
	}

	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$permission = static function (): bool {
			return current_user_can( 'manage_options' );
		};
		$meta = static function ( bool $readonly, bool $destructive ): array {
			return array(
				'show_in_rest' => true,
				'acrossai'     => array(
					'tab_group'       => 'other',
					'sub_group'       => 'hvacb-release-qa',
					'sub_group_label' => 'HVACB Release QA',
				),
				'mcp'          => array( 'public' => false, 'type' => 'tool' ),
				'annotations'  => array( 'readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => false ),
			);
		};
		$obj = array( 'type' => 'object', 'properties' => array( 'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true );

		wp_register_ability( 'hvacb-release-qa/perf-seed', array(
			'label'               => 'Seed synthetic bookings for load testing',
			'description'         => 'Bulk-inserts marked synthetic bookings and order links (source/provider = perfseed, is_test = 1) with raw SQL. Fires no booking hooks, so no email, CRM, loyalty or notification work happens. Removable with perf-cleanup.',
			'category'            => 'hvacb-release-qa',
			'permission_callback' => $permission,
			'execute_callback'    => static function ( array $input = array() ): array {
				return self::seed( (int) ( $input['target'] ?? 0 ) );
			},
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'target' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_SEED, 'description' => 'Total seeded bookings wanted.' ),
				),
				'required'             => array( 'target' ),
				'additionalProperties' => false,
			),
			'output_schema'       => $obj,
			'meta'                => $meta( false, false ),
		) );

		wp_register_ability( 'hvacb-release-qa/perf-bench', array(
			'label'               => 'Time the background sweep and dashboard queries',
			'description'         => 'Read-only. Runs the real five-minute sweep queries and the heaviest dashboard aggregates, reporting median time, rows examined, index used, full-scan and filesort flags.',
			'category'            => 'hvacb-release-qa',
			'permission_callback' => $permission,
			'execute_callback'    => static function ( array $input = array() ): array {
				return self::bench( (int) ( $input['runs'] ?? 3 ) );
			},
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array( 'runs' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10 ) ),
				'additionalProperties' => false,
			),
			'output_schema'       => $obj,
			'meta'                => $meta( true, false ),
		) );

		wp_register_ability( 'hvacb-release-qa/perf-indexes', array(
			'label'               => 'List indexes on the booking and order-link tables',
			'description'         => 'Read-only. Reports every index on the bookings and order_links tables plus the installed and code schema versions.',
			'category'            => 'hvacb-release-qa',
			'permission_callback' => $permission,
			'execute_callback'    => static function ( array $input = array() ): array {
				return array( 'success' => true ) + self::indexes();
			},
			'input_schema'        => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema'       => $obj,
			'meta'                => $meta( true, false ),
		) );

		wp_register_ability( 'hvacb-release-qa/perf-cleanup', array(
			'label'               => 'Delete every synthetic load-test row',
			'description'         => 'Deletes only rows this harness created (bookings.source = perfseed, order_links.provider = perfseed). Leaves all other data untouched.',
			'category'            => 'hvacb-release-qa',
			'permission_callback' => $permission,
			'execute_callback'    => static function ( array $input = array() ): array {
				return self::cleanup();
			},
			'input_schema'        => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema'       => $obj,
			'meta'                => $meta( false, true ),
		) );
	}
}
