<?php
namespace HVACB\Admin;

use HVACB\Database\Installer;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/** Reward requests waiting for approval, plus recent history. Built on WP_List_Table. */
final class RedemptionsTable extends \WP_List_Table {
	const PER_PAGE = 25;

	public function __construct() {
		parent::__construct( array( 'singular' => 'reward request', 'plural' => 'reward requests', 'ajax' => false ) );
	}

	public function get_columns() {
		return array( 'created_at' => 'Date', 'customer' => 'Customer', 'reward' => 'Reward', 'points' => 'Points', 'status' => 'Status' );
	}

	public function prepare_items() {
		global $wpdb;
		$table  = Installer::table( 'growth_redemptions' );
		$paged  = $this->get_pagenum();
		$business_id = absint( get_option( 'hvacb_business_id', 1 ) );
		$total  = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE business_id=%d", $business_id
		) );
		$this->items = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE business_id=%d ORDER BY (status IN ('return_pending','return_verify')) DESC, (status='pending') DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$business_id, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE
		), ARRAY_A );
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => self::PER_PAGE ) );
	}

	public function no_items() {
		esc_html_e( 'No reward requests yet.', 'hvacb' );
	}

	protected function column_created_at( $row ) {
		return esc_html( get_date_from_gmt( $row['created_at'], 'M j, Y g:i a' ) );
	}

	protected function column_customer( $row ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( "SELECT first_name, last_name, email FROM {$wpdb->prefix}bit_crm_contacts WHERE id = %d", absint( $row['customer_id'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$name = $c ? trim( preg_replace( '/\x{200B}/u', '', $c['first_name'] . ' ' . $c['last_name'] ) ) : '';
		$html = '<strong>' . esc_html( '' !== $name ? $name : ( $c['email'] ?? 'Unknown customer' ) ) . '</strong>';
		if ( in_array( (string) $row['status'], array( 'return_pending', 'return_verify' ), true ) ) {

			$label = 'return_verify' === $row['status']
				? 'Recheck points (no additional credit)'
				: 'Retry point return';
			$html .= $this->row_actions( array(
				'return' => $this->decision_form( (int) $row['id'], 'retry', $label ),
			) );
		}
		if ( 'pending' === $row['status'] ) {
			$html .= $this->row_actions( array(
				'approve' => $this->decision_form( (int) $row['id'], 'approve', 'Approve' ),
				'reject' => $this->decision_form( (int) $row['id'], 'reject', 'Reject and return points' ),
			) );
		}
		return $html;
	}

	/** Mutating money-adjacent reward operations must never use GET links. */
	private function decision_form( int $id, string $decision, string $label ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) .
			'" style="display:inline-block;margin:0">' .
			wp_nonce_field( 'hvacb_reward_' . $id, '_wpnonce', true, false ) .
			'<input type="hidden" name="action" value="hvacb_reward_decide">' .
			'<input type="hidden" name="id" value="' . $id . '">' .
			'<input type="hidden" name="decision" value="' . esc_attr( $decision ) . '">' .
			'<button type="submit" class="button-link">' . esc_html( $label ) . '</button></form>';
	}

	protected function column_reward( $row ) {
		return esc_html( $row['reward_label'] );
	}

	protected function column_points( $row ) {
		return esc_html( number_format_i18n( absint( $row['points_cost'] ) ) );
	}

	protected function column_status( $row ) {
		$labels = array( 'pending' => 'Waiting for approval', 'issued' => 'Ready to use', 'applied' => 'On a booking', 'used' => 'Used', 'rejected' => 'Rejected (points returned)', 'return_pending' => 'Points return pending', 'return_verify' => 'Check points credit', 'void' => 'Failed' );
		if ( 'void' === (string) $row['status'] && false !== strpos( (string) ( $row['data'] ?? '' ), '"withdrawn"' ) ) {
			return esc_html__( 'Withdrawn by the business', 'hvacb' );
		}
		return esc_html( $labels[ $row['status'] ] ?? $row['status'] );
	}

	protected function column_default( $row, $column_name ) {
		return '';
	}
}
