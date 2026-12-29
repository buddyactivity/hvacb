<?php
namespace HVACB\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Every points award HVACB produced, including customers who have no account
 * yet (shown as "Waiting for account"). myCred's own log only shows points that
 * were already credited, which is why this list exists. Built on WordPress's
 * WP_List_Table, so paging, screen options and accessibility come for free.
 */
final class PointsLedgerTable extends \WP_List_Table {
	const PER_PAGE = 25;

	public function __construct() {
		parent::__construct( array( 'singular' => 'points entry', 'plural' => 'points entries', 'ajax' => false ) );
	}

	public function get_columns() {
		return array(
			'created_at' => 'Date',
			'customer'   => 'Customer',
			'activity'   => 'Activity',
			'points'     => 'Points',
			'status'     => 'Status',
			'source'     => 'Source',
		);
	}

	public function prepare_items() {
		global $wpdb;
		$table   = \HVACB\Database\Installer::table( 'growth_events' );
		$contact = isset( $_GET['contact'] ) ? absint( $_GET['contact'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$where   = $contact ? $wpdb->prepare( 'WHERE customer_id = %d', $contact ) : '';
		$paged   = $this->get_pagenum();
		$total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->items = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::PER_PAGE,
			( $paged - 1 ) * self::PER_PAGE
		), ARRAY_A );
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => self::PER_PAGE ) );
	}

	public function no_items() {
		esc_html_e( 'No points awarded yet.', 'hvacb' );
	}

	private static function data( array $row ) {
		$d = json_decode( (string) $row['data'], true );
		return is_array( $d ) ? $d : array();
	}

	protected function column_created_at( $row ) {
		return esc_html( get_date_from_gmt( $row['created_at'], 'M j, Y g:i a' ) );
	}

	protected function column_customer( $row ) {
		global $wpdb;
		$contact_id = absint( $row['customer_id'] );
		$name = '';
		$email = '';
		if ( $contact_id ) {
			$c = $wpdb->get_row( $wpdb->prepare( "SELECT first_name, last_name, email FROM {$wpdb->prefix}bit_crm_contacts WHERE id = %d LIMIT 1", $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $c ) {
				$name  = trim( preg_replace( '/\x{200B}/u', '', $c['first_name'] . ' ' . $c['last_name'] ) );
				$email = (string) $c['email'];
			}
		}
		if ( '' === $name && $row['wp_user_id'] ) {
			$u = get_userdata( absint( $row['wp_user_id'] ) );
			if ( $u ) {
				$name  = $u->display_name ?: $u->user_login;
				$email = $u->user_email;
			}
		}
		if ( '' === $name ) {
			$name = '' !== $email ? $email : 'Unknown customer';
		}
		$html = '<strong>' . esc_html( $name ) . '</strong>';
		if ( $contact_id ) {
			$html = '<a href="' . esc_url( admin_url( 'admin.php?page=bit-crm-sales-marketing-automation#/contacts/' . $contact_id ) ) . '">' . $html . '</a>';
		}
		if ( '' !== $email && $email !== $name ) {
			$html .= '<br><small>' . esc_html( $email ) . '</small>';
		}
		return $html;
	}

	protected function column_activity( $row ) {
		$d = self::data( $row );
		if ( ! empty( $d['label'] ) ) {
			return esc_html( $d['label'] );
		}
		return esc_html( 'booking_completed' === $row['event_type'] ? 'Booking completed' : ucwords( str_replace( '_', ' ', $row['event_type'] ) ) );
	}

	protected function column_points( $row ) {
		return '<strong>+' . esc_html( number_format_i18n( absint( $row['points'] ) ) ) . '</strong>';
	}

	protected function column_status( $row ) {
		$labels = array( 'processed' => 'Credited', 'pending_user' => 'Waiting for account', 'pending_reward' => 'Reward due', 'skipped' => 'Skipped (no email)' );
		return esc_html( $labels[ $row['status'] ] ?? ucfirst( str_replace( '_', ' ', $row['status'] ) ) );
	}

	protected function column_source( $row ) {
		return $row['source_id'] ? esc_html( '#' . absint( $row['source_id'] ) ) : '';
	}

	protected function column_default( $row, $column_name ) {
		return '';
	}
}
