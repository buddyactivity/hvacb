<?php
/**
 * A private, append-only record of sensitive actions: who did what, and when.
 *
 * Recorded: permission changes, user and role changes, CSV exports, refunds, reward-request decisions, and the
 * booking actions that move money or change a job (cancel, decline, no-show, complete, reschedule, assign, payments).
 * Rows are only ever added; the only deletion is the automatic clean-up of rows past KEEP_DAYS.
 * Logging can never break the action being logged: every failure is swallowed.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class AuditLog {
	const SCHEMA_OPTION = 'hvacb_audit_schema';
	const SCHEMA        = '1';
	const PRUNE_HOOK    = 'hvacb_audit_prune';
	const KEEP_DAYS     = 365;

	/** Booking buttons worth a record. Routine ones (confirm, start, take, verification email) are left out. */
	const BOOKING_SENSITIVE = array( 'cancel', 'decline', 'no_show', 'complete', 'reschedule', 'assign', 'payment_accept', 'payment_decline', 'closeout_recheck', 'create_order', 'send_invoice' );

	/** @var array|null The booking action in progress on this request. */
	private static $booking = null;

	/** @var bool A new user is being inserted on this request (see note_creating). */
	private static $creating = false;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_audit_log';
	}

	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 3 );
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune' ) );
		add_action( 'set_user_role', array( __CLASS__, 'on_set_role' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'on_add_role' ), 10, 2 );
		add_action( 'remove_user_role', array( __CLASS__, 'on_remove_role' ), 10, 2 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_filter( 'wp_pre_insert_user_data', array( __CLASS__, 'note_creating' ), 10, 2 );
		add_action( 'hvacb_booking_created', array( __CLASS__, 'on_booking_created' ), 20, 1 );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ), 10, 1 );
		// Run before the handlers themselves (priority 10), so the outcome can be read from their redirect or headers.
		add_action( 'admin_post_hvacb_booking_action', array( __CLASS__, 'begin_booking' ), 1 );
		add_action( 'admin_post_hvacb_bl_export', array( __CLASS__, 'begin_export' ), 1 );
		add_action( 'admin_post_hvacb_bl_bulk', array( __CLASS__, 'begin_export' ), 1 );
		// Money and points: refunds mirrored from the store, and staff decisions on reward requests.
		add_action( 'hvacb_order_refunded', array( __CLASS__, 'on_refund' ), 20, 3 );
		add_action( 'admin_post_hvacb_reward_decide', array( __CLASS__, 'begin_reward' ), 1 );
		if ( is_admin() ) {
			\HVACB\Admin\AuditLogPage::register();
		}
	}

	/** Creates the table once, and schedules the daily clean-up. */
	public static function maybe_install(): void {
		if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
		if ( get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  business_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_role varchar(60) NOT NULL DEFAULT '',
  action varchar(60) NOT NULL,
  object_type varchar(40) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  summary varchar(255) NOT NULL DEFAULT '',
  details text DEFAULT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created_at),
  KEY actor (user_id,created_at),
  KEY action_time (action,created_at)
) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
		}
	}

	private static function cut( string $s, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}

	/**
	 * Adds one row. Never throws and never blocks the action being recorded.
	 *
	 * @param string $action      Short machine name, e.g. 'export', 'booking_cancel'.
	 * @param string $summary     One plain sentence for the Activity log screen. No customer names, emails or phones.
	 * @param array  $details     Extra facts, stored as JSON.
	 * @param string $object_type e.g. 'booking', 'user'.
	 * @param int    $object_id
	 */
	public static function record( string $action, string $summary, array $details = array(), string $object_type = '', int $object_id = 0 ): void {
		try {
			global $wpdb;
			$uid  = get_current_user_id();
			$role = '';
			if ( $uid ) {
				$u = get_userdata( $uid );
				if ( $u && ! empty( $u->roles ) ) {
					$role = (string) reset( $u->roles );
				}
			}
			$json = array() !== $details ? wp_json_encode( $details ) : null;
			if ( is_string( $json ) && strlen( $json ) > 4000 ) {
				$json = wp_json_encode( array( 'truncated' => true ) );
			}
			$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$prev = $wpdb->suppress_errors( true );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::table(),
				array(
					'business_id' => (int) get_option( 'hvacb_business_id', 0 ),
					'user_id'     => $uid,
					'user_role'   => self::cut( $role, 60 ),
					'action'      => self::cut( sanitize_key( $action ), 60 ),
					'object_type' => self::cut( sanitize_key( $object_type ), 40 ),
					'object_id'   => max( 0, $object_id ),
					'summary'     => self::cut( sanitize_text_field( $summary ), 255 ),
					'details'     => $json ? $json : null,
					'ip'          => self::cut( $ip, 45 ),
					'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				),
				array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);
			$wpdb->suppress_errors( $prev );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Removes rows older than KEEP_DAYS. Returns how many. */
	public static function prune(): int {
		global $wpdb;
		$t   = self::table();
		$cut = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$n   = $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s", $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_numeric( $n ) ? (int) $n : 0;
	}

	/** @return array{rows: array, total: int} Newest first. */
	public static function query( string $action = '', int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$t      = self::table();
		$where  = '' !== $action ? $wpdb->prepare( 'WHERE action = %s', $action ) : '';
		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * $per_page;
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array( 'rows' => is_array( $rows ) ? $rows : array(), 'total' => $total );
	}

	/** @return string[] The actions that appear in the log, for the filter. */
	public static function actions_present(): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_col( "SELECT DISTINCT action FROM {$t} ORDER BY action" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	// ---------------------------------------------------------------- booking buttons

	public static function begin_booking(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- read only; the handler verifies its own nonce, and nothing is written until it redirects with a result
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id = isset( $_REQUEST['booking'] ) ? absint( $_REQUEST['booking'] ) : 0;
		// phpcs:enable
		if ( ! $id || ! in_array( $do, self::BOOKING_SENSITIVE, true ) ) {
			return;
		}
		self::$booking = array( 'id' => $id, 'do' => $do );
		add_filter( 'wp_redirect', array( __CLASS__, 'finish_booking' ), 10, 2 );
	}

	/** The handler redirects with hvacb_done, hvacb_error or hvacb_wait; that is the outcome. */
	public static function finish_booking( $location, $status = 302 ) {
		if ( is_array( self::$booking ) ) {
			$b             = self::$booking;
			self::$booking = null;
			remove_filter( 'wp_redirect', array( __CLASS__, 'finish_booking' ), 10 );
			$args  = array();
			$query = wp_parse_url( (string) $location, PHP_URL_QUERY );
			if ( is_string( $query ) && '' !== $query ) {
				wp_parse_str( $query, $args );
			}
			$result  = isset( $args['hvacb_error'] ) ? 'failed' : ( isset( $args['hvacb_wait'] ) ? 'held' : 'done' );
			$details = array( 'result' => $result );
			if ( 'failed' === $result ) {
				$details['reason'] = self::cut( sanitize_text_field( rawurldecode( (string) $args['hvacb_error'] ) ), 200 );
			}
			self::record(
				'booking_' . $b['do'],
				sprintf( 'Booking #%d: %s (%s)', $b['id'], str_replace( '_', ' ', $b['do'] ), $result ),
				$details,
				'booking',
				$b['id']
			);
		}
		return $location;
	}

	// ---------------------------------------------------------------- CSV export

	public static function begin_export(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- read only; counts what was selected, nothing is trusted from it
		$selected = isset( $_POST['ids'] ) ? count( (array) $_POST['ids'] ) : 0;
		// phpcs:enable
		register_shutdown_function( array( __CLASS__, 'finish_export' ), $selected, null );
	}

	/**
	 * Runs when the request ends. An export that went through has sent a .csv attachment header; a refused one has not.
	 *
	 * @param int        $selected Rows ticked for a selected-rows export (0 for the filtered list).
	 * @param array|null $headers  Test seam; defaults to the headers actually sent.
	 */
	public static function finish_export( int $selected = 0, $headers = null ): void {
		$headers = is_array( $headers ) ? $headers : headers_list();
		$file    = '';
		foreach ( $headers as $h ) {
			if ( 0 === stripos( (string) $h, 'Content-Disposition:' ) && preg_match( '/filename="([^"]+\.csv)"/i', (string) $h, $m ) ) {
				$file = $m[1];
			}
		}
		if ( '' === $file ) {
			return;
		}
		self::record(
			'export',
			$selected > 0 ? sprintf( 'Exported %d selected bookings to CSV', $selected ) : 'Exported the bookings list to CSV',
			array( 'file' => $file, 'selected' => $selected )
		);
	}

	// ---------------------------------------------------------------- refunds and rewards

	/** @var array|null The reward decision in progress on this request. */
	private static $reward = null;

	/**
	 * A refund the store has recorded against a booking's order. HVACB re-announces the same refund total whenever it
	 * reconciles, so an unchanged total is not logged twice. The person is whoever was signed in when the refund reached HVACB.
	 */
	public static function on_refund( $booking_id, $refunded_minor = 0, $full = false ): void {
		$booking_id = (int) $booking_id;
		$refunded   = (int) $refunded_minor;
		if ( $booking_id < 1 || $refunded < 1 ) {
			return;
		}
		try {
			global $wpdb;
			$t    = self::table();
			$prev = $wpdb->suppress_errors( true );
			$last = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM {$t} WHERE action = %s AND object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1", 'refund_recorded', 'booking', $booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->suppress_errors( $prev );
			if ( is_string( $last ) ) {
				$d = json_decode( $last, true );
				if ( is_array( $d ) && isset( $d['refunded_minor'] ) && (int) $d['refunded_minor'] === $refunded ) {
					return;
				}
			}
			$ref  = '#' . $booking_id;
			$text = (string) $refunded . ' minor units';
			$b    = ( new \HVACB\Booking\BookingRepository() )->find( $booking_id );
			if ( is_array( $b ) ) {
				$ref  = (string) ( $b['booking_id'] ?? $ref );
				$text = \HVACB\Support\Currency::format( $refunded, isset( $b['currency'] ) ? (string) $b['currency'] : null );
			}
			self::record(
				'refund_recorded',
				sprintf( 'Booking %s: refund total %s (%s)', $ref, $text, $full ? 'full' : 'partial' ),
				array( 'refunded_minor' => $refunded, 'full' => (bool) $full ),
				'booking',
				$booking_id
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}

	public static function begin_reward(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- read only; the handler verifies its own nonce, and nothing is written until it redirects with a result
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$dec = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		// phpcs:enable
		if ( ! $id || '' === $dec ) {
			return;
		}
		self::$reward = array( 'id' => $id, 'decision' => $dec );
		add_filter( 'wp_redirect', array( __CLASS__, 'finish_reward' ), 10, 2 );
	}

	/** The reward handler redirects with reward_result or hvacb_error; that is the outcome. */
	public static function finish_reward( $location, $status = 302 ) {
		if ( is_array( self::$reward ) ) {
			$r            = self::$reward;
			self::$reward = null;
			remove_filter( 'wp_redirect', array( __CLASS__, 'finish_reward' ), 10 );
			$args  = array();
			$query = wp_parse_url( (string) $location, PHP_URL_QUERY );
			if ( is_string( $query ) && '' !== $query ) {
				wp_parse_str( $query, $args );
			}
			$result  = isset( $args['hvacb_error'] ) ? 'failed' : ( ! empty( $args['reward_result'] ) ? sanitize_key( (string) $args['reward_result'] ) : 'done' );
			$details = array( 'result' => $result );
			if ( 'failed' === $result ) {
				$details['reason'] = self::cut( sanitize_text_field( rawurldecode( (string) $args['hvacb_error'] ) ), 200 );
			}
			self::record( 'reward_' . $r['decision'], sprintf( 'Reward request #%d: %s (%s)', $r['id'], str_replace( '_', ' ', $r['decision'] ), $result ), $details, 'reward', $r['id'] );
		}
		return $location;
	}

	// ---------------------------------------------------------------- users and roles

	private static function tracked( array $roles ): bool {
		foreach ( $roles as $r ) {
			$r = (string) $r;
			if ( 'administrator' === $r || 0 === strpos( $r, 'hvacb_' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function login( int $user_id ): string {
		$u = get_userdata( $user_id );
		return $u ? (string) $u->user_login : '';
	}

	public static function on_set_role( $user_id, $role, $old_roles ): void {
		if ( self::$creating ) {
			return; // part of creating the user: the user_created row says it all
		}
		$old = (array) $old_roles;
		if ( ! self::tracked( array_merge( array( (string) $role ), $old ) ) ) {
			return;
		}
		self::record(
			'user_role_changed',
			sprintf( 'User #%d role: %s to %s', (int) $user_id, array() === $old ? 'none' : implode( ', ', $old ), '' === (string) $role ? 'none' : (string) $role ),
			array( 'login' => self::login( (int) $user_id ), 'from' => $old, 'to' => (string) $role ),
			'user',
			(int) $user_id
		);
	}

	public static function on_add_role( $user_id, $role ): void {
		if ( self::$creating ) {
			return;
		}
		if ( self::tracked( array( (string) $role ) ) ) {
			self::record( 'user_role_added', sprintf( 'User #%d given the %s role', (int) $user_id, (string) $role ), array( 'login' => self::login( (int) $user_id ), 'role' => (string) $role ), 'user', (int) $user_id );
		}
	}

	public static function on_remove_role( $user_id, $role ): void {
		if ( self::tracked( array( (string) $role ) ) ) {
			self::record( 'user_role_removed', sprintf( 'User #%d lost the %s role', (int) $user_id, (string) $role ), array( 'login' => self::login( (int) $user_id ), 'role' => (string) $role ), 'user', (int) $user_id );
		}
	}

	public static function on_user_register( $user_id ): void {
		self::$creating = false;
		$u = get_userdata( (int) $user_id );
		if ( $u && self::tracked( (array) $u->roles ) ) {
			self::record( 'user_created', sprintf( 'User #%d created as %s', (int) $user_id, implode( ', ', (array) $u->roles ) ), array( 'login' => (string) $u->user_login, 'roles' => array_values( (array) $u->roles ) ), 'user', (int) $user_id );
		}
	}

	/** True from the moment WordPress starts inserting a NEW user until user_register fires: the role entries in between are part of creating the user. */
	public static function note_creating( $data, $update = false ) {
		if ( ! $update ) {
			self::$creating = true;
		}
		return $data;
	}

	/** A booking was created: one row, whoever or whatever created it. The hook can fire again for the same booking (mail retries), so it is logged once. */
	public static function on_booking_created( $booking ): void {
		try {
			$b  = is_array( $booking ) ? $booking : array();
			$id = (int) ( $b['id'] ?? 0 );
			if ( $id < 1 ) {
				return;
			}
			global $wpdb;
			$t    = self::table();
			$prev = $wpdb->suppress_errors( true );
			$seen = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE action = %s AND object_type = %s AND object_id = %d LIMIT 1", 'booking_created', 'booking', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->suppress_errors( $prev );
			if ( $seen ) {
				return;
			}
			$ref    = (string) ( $b['booking_id'] ?? ( '#' . $id ) );
			$source = sanitize_key( (string) ( $b['source'] ?? '' ) );
			self::record( 'booking_created', sprintf( 'Booking %s created%s', $ref, '' !== $source ? ' (' . str_replace( '_', ' ', $source ) . ')' : '' ), array( 'source' => $source ), 'booking', $id );
		} catch ( \Throwable $e ) {
			return;
		}
	}
	public static function on_delete_user( $user_id ): void {
		$u = get_userdata( (int) $user_id );
		if ( $u && self::tracked( (array) $u->roles ) ) {
			self::record( 'user_deleted', sprintf( 'User #%d (%s) deleted', (int) $user_id, implode( ', ', (array) $u->roles ) ), array( 'login' => (string) $u->user_login, 'roles' => array_values( (array) $u->roles ) ), 'user', (int) $user_id );
		}
	}
}
