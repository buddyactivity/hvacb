<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingFilters;
use HVACB\Booking\BookingLifecycle;
use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingStatus;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Actions behind the All Bookings list: confirm from the list, bulk actions, and CSV export.
 * Every request is capability-checked, nonce-checked and limited to the bookings the user may see.
 * Exporting customer names, phones and emails needs its own capability (hvacb_export_data).
 */
final class BookingsTools {
	const CONFIRM = 'hvacb_bl_confirm';
	const BULK    = 'hvacb_bl_bulk';
	const EXPORT  = 'hvacb_bl_export';
	const MAX_EXPORT_ROWS = 5000;
	const QUICK = 'hvacb_quick_confirm';

	public static function register() {
		add_action( 'admin_post_' . self::CONFIRM, array( __CLASS__, 'handle_confirm' ) );
		add_action( 'admin_post_' . self::BULK, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::EXPORT, array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_' . self::QUICK, array( __CLASS__, 'handle_quick' ) );
		add_action( 'admin_post_nopriv_' . self::QUICK, array( __CLASS__, 'handle_quick_login' ) );
		add_action( 'admin_post_' . BookingActions::HOOK, array( __CLASS__, 'return_to_list' ), 1 ); // before the handler runs
	}

	/**
	 * A row action started on the list comes back to the list, not the booking screen. The action itself is
	 * still done, and checked, by BookingActions; this only changes where its redirect lands.
	 */
	public static function return_to_list() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- changes the redirect target only; the action verifies its own nonce
		if ( ! isset( $_REQUEST['back'] ) || 'list' !== sanitize_key( wp_unslash( $_REQUEST['back'] ) ) ) { return;
		}
		add_filter( 'wp_redirect', static function ( $location ) {
			$q = array();
			wp_parse_str( (string) wp_parse_url( (string) $location, PHP_URL_QUERY ), $q );
			$args = array();
			foreach ( array( 'hvacb_done', 'hvacb_error' ) as $k ) {
				if ( isset( $q[ $k ] ) ) { $args[ $k ] = $q[ $k ];
				}
			}
			return $args ? add_query_arg( $args, self::list_back_url() ) : $location;
		} );
	}

	public static function confirm_url( int $id ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => self::CONFIRM, 'booking' => $id ), admin_url( 'admin-post.php' ) ), self::CONFIRM . '_' . $id );
	}

	/** Whether the current user may export booking data to CSV. */
	public static function can_export(): bool {
		return current_user_can( 'hvacb_export_data' );
	}

	/** Link for the Export button: the current filters (not the page), nonce-protected. */
	public static function export_url(): string {
		$f = BookingsRequest::filters();
		unset( $f['per_page'] ); // an export is every matching booking, whatever the page size
		$args = array_merge( array( 'action' => self::EXPORT ), BookingFilters::to_query( $f ) );
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::EXPORT );
	}

	private static function guard() {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hvacb' ), 403 );
		}
	}

	private static function guard_export() {
		if ( ! self::can_export() ) {
			wp_die( esc_html__( 'You are not allowed to export booking data.', 'hvacb' ), 403 );
		}
	}

	/** The list the person came from (filters and all), or the plain list. */
	private static function list_back_url(): string {
		$ref = wp_get_referer();
		$url = $ref && false !== strpos( $ref, 'page=hvacb' ) && false === strpos( $ref, 'booking=' ) ? $ref : Scope::list_url();
		return remove_query_arg( array( 'hvacb_bl_done', 'hvacb_bl_error', 'hvacb_bl_n', 'hvacb_bl_failed', 'hvacb_done', 'hvacb_error' ), $url );
	}

	private static function back( array $args ) {
		wp_safe_redirect( add_query_arg( $args, self::list_back_url() ) );
		exit;
	}

	/** Whether this booking can be confirmed from the list (same rule as the row action). */
	private static function confirmable( array $b ): bool {
		return 'requested' === $b['confirmation_status'] && 'success' === $b['status'];
	}

	/** @return true|string true when confirmed, otherwise a plain reason */
	private static function confirm_one( int $id ) {
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) { return __( 'Booking not found.', 'hvacb' );
		}
		if ( ! self::confirmable( $booking ) ) { return __( 'This booking is not waiting for approval.', 'hvacb' );
		}
		$result = BookingLifecycle::run( $id, 'confirm' );
		return is_wp_error( $result ) ? $result->get_error_message() : true;
	}

	public static function handle_confirm() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- verified just below
		$id = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0;
		if ( ! $id || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::CONFIRM . '_' . $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hvacb' ), 403 );
		}
		// phpcs:enable
		$done = self::confirm_one( $id );
		if ( true === $done ) { self::back( array( 'hvacb_bl_done' => 'confirm', 'hvacb_bl_n' => 1 ) );
		}
		self::back( array( 'hvacb_bl_error' => rawurlencode( $done ) ) );
	}

	/** Signed one-tap link (used by the Confirm button on a phone alert). Bound to one person, one booking, 12 hours. */
	public static function quick_token( int $uid, int $id, int $exp ): string {
		return hash_hmac( 'sha256', $uid . '|' . $id . '|confirm|' . $exp, wp_salt( 'auth' ) );
	}

	public static function quick_url( int $uid, int $id ): string {
		$exp = time() + 12 * HOUR_IN_SECONDS;
		return add_query_arg( array( 'action' => self::QUICK, 'booking' => $id, 'u' => $uid, 'e' => $exp, 't' => self::quick_token( $uid, $id, $exp ) ), admin_url( 'admin-post.php' ) );
	}

	/** Not signed in: sign in first, then come straight back to this same link. */
	public static function handle_quick_login() {
		$keep = array();
		foreach ( array( 'action', 'booking', 'u', 'e', 't' ) as $k ) {
			if ( isset( $_GET[ $k ] ) ) { $keep[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) ); } // phpcs:ignore WordPress.Security.NonceVerification
		}
		wp_safe_redirect( wp_login_url( add_query_arg( $keep, admin_url( 'admin-post.php' ) ) ) );
		exit;
	}

	public static function handle_quick() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification -- the signed token below is the proof
		$id = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0;
		$u  = isset( $_GET['u'] ) ? absint( $_GET['u'] ) : 0;
		$e  = isset( $_GET['e'] ) ? absint( $_GET['e'] ) : 0;
		$t  = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		// phpcs:enable
		if ( ! $id || $u !== get_current_user_id() || $e < time() || ! hash_equals( self::quick_token( $u, $id, $e ), $t ) ) {
			wp_die( esc_html__( 'This confirm link has expired or is not for your account. Open the booking from the app instead.', 'hvacb' ), 403 );
		}
		$done = self::confirm_one( $id );
		wp_safe_redirect( add_query_arg( true === $done ? array( 'hvacb_done' => 'confirm' ) : array( 'hvacb_error' => rawurlencode( (string) $done ) ), Scope::detail_url( $id ) ) );
		exit;
	}

	public static function handle_bulk() {
		self::guard();
		check_admin_referer( self::BULK );
		// phpcs:disable WordPress.Security.NonceVerification -- verified by check_admin_referer above
		$ids = isset( $_POST['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
		$do  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		// phpcs:enable
		if ( ! $ids ) { self::back( array( 'hvacb_bl_error' => rawurlencode( __( 'Select at least one booking first.', 'hvacb' ) ) ) );
		}
		$ids = array_slice( $ids, 0, 100 );

		if ( 'export' === $do ) {
			self::guard_export();
			$repo = new BookingRepository();
			$rows = array();
			foreach ( $ids as $id ) {
				$b = $repo->find( $id );
				if ( $b && Scope::can_see( $b ) && empty( $b['is_test'] ) ) { $rows[] = $b;
				}
			}
			self::stream_csv( $rows, 'bookings-selected' );
		}
		if ( 'confirm' === $do ) {
			$ok = 0;
			$no = 0;
			foreach ( $ids as $id ) {
				true === self::confirm_one( $id ) ? $ok++ : $no++;
			}
			$args = array( 'hvacb_bl_done' => 'confirm', 'hvacb_bl_n' => $ok );
			if ( $no ) { $args['hvacb_bl_failed'] = $no;
			}
			self::back( $args );
		}
		self::back( array( 'hvacb_bl_error' => rawurlencode( __( 'Choose an action first.', 'hvacb' ) ) ) );
	}

	/** Every booking the current filters match (up to the cap), under the same scope as the list. */
	public static function handle_export() {
		self::guard();
		self::guard_export();
		check_admin_referer( self::EXPORT );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer above
		$f     = BookingFilters::sanitize( wp_unslash( $_GET ), current_time( 'Y-m-d' ), (int) get_option( 'start_of_week', 1 ) );
		$scope = BookingsRequest::scope();
		$query = BookingsRequest::query();
		$rows  = array();
		for ( $page = 1; count( $rows ) < self::MAX_EXPORT_ROWS; $page++ ) {
			$res  = $query->rows( $f, $scope, $page, 100 );
			$rows = array_merge( $rows, $res['rows'] );
			if ( $page >= $res['pages'] || ! $res['rows'] ) { break;
			}
		}
		$rows = array_values( array_filter( array_slice( $rows, 0, self::MAX_EXPORT_ROWS ), static function ( $b ) { return empty( $b['is_test'] );
		} ) );
		self::stream_csv( $rows, 'bookings-' . $f['view'] );
	}

	private static function stream_csv( array $bookings, string $name ) {
		$items = ( new BookingRepository() )->items_for( array_column( $bookings, 'id' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name . '-' . gmdate( 'Y-m-d' ) ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // so Excel reads UTF-8
		fputcsv( $out, array( 'Booking ID', 'Created', 'Customer', 'Phone', 'Email', 'Services', 'Date', 'Start', 'End', 'Status', 'Payment', 'Total', 'Paid', 'Balance due' ) );
		foreach ( $bookings as $b ) {
			$names = array();
			foreach ( $items[ (int) $b['id'] ] ?? array() as $l ) { $names[] = $l['product_name'] . ( (int) $l['quantity'] > 1 ? ' x' . (int) $l['quantity'] : '' );
			}
			list( $status ) = BookingStatus::lifecycle( $b );
			list( $pay )    = BookingStatus::payment( $b );
			$cur            = (string) $b['currency'];
			$row            = array(
				$b['booking_id'], get_date_from_gmt( $b['created_at'], 'Y-m-d H:i' ), $b['customer_name'], $b['customer_phone'], $b['customer_email'],
				implode( '; ', $names ), (string) $b['appointment_date'], substr( (string) $b['appointment_start_time'], 0, 5 ), substr( (string) $b['appointment_end_time'], 0, 5 ),
				$status, $pay, Currency::format( (int) $b['total_minor'], $cur ), Currency::format( (int) $b['paid_minor'], $cur ), Currency::format( BookingStatus::balance_due( $b ), $cur ),
			);
			fputcsv( $out, array_map( array( __CLASS__, 'safe_cell' ), $row ) );
		}
		fclose( $out );
		exit;
	}

	/** Stops a spreadsheet from running a customer-typed value as a formula. */
	private static function safe_cell( $v ): string {
		$v = (string) $v;
		return '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ? "'" . $v : $v;
	}
}
