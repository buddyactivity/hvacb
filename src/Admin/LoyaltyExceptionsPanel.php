<?php
namespace HVACB\Admin;

use HVACB\Database\Installer;
use HVACB\Loyalty\BookingPointIntegrity;
use HVACB\Loyalty\MyCredLedger;

defined( 'ABSPATH' ) || exit;

/**
 * Existing Loyalty admin screen: small, bounded owner-only exception inbox.
 * No new ledger, no credit/debit, no changes to an original booking or order.
 */
final class LoyaltyExceptionsPanel {
	const MAX_ROWS = 30;
	private static $read_error = false;

	private static function business_id(): int {
		return absint( get_option( 'hvacb_business_id', 1 ) );
	}

	private static function tables(): array {
		return array(
			'rewards' => Installer::table( 'growth_redemptions' ),
			'awards'  => Installer::table( 'growth_events' ),
			'referrals' => Installer::table( 'referral_attributions' ),
		);
	}

	/** One count for the menu/banner, plus category counts. */
	public static function counts(): array {
		self::$read_error = false;
		$result = array(
			'return_pending' => 0, 'return_verify' => 0,
			'credit_verify' => 0, 'held_refund_review' => 0,
			'referral_manual_review' => 0, 'referral_partial_refund_review' => 0,
			'referral_refund_review' => 0,
		);
		if ( ! current_user_can( 'hvacb_manage_rewards' ) ) { return $result;
		}
		global $wpdb;
		$tables = self::tables();
		$bid = self::business_id();
		if ( $bid < 1 ) { return $result;
		}
		$reward_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COUNT(*) AS total FROM {$tables['rewards']}
			WHERE business_id=%d AND status IN ('return_pending','return_verify')
			GROUP BY status",
			$bid
		), ARRAY_A );
		$reward_error = ! is_array( $reward_rows ) || '' !== (string) $wpdb->last_error;
		$award_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COUNT(*) AS total FROM {$tables['awards']}
			WHERE business_id=%d AND status IN ('credit_verify','held_refund_review')
			GROUP BY status",
			$bid
		), ARRAY_A );
		$awards_error = ! is_array( $award_rows ) || '' !== (string) $wpdb->last_error;
		$referral_rows = array();
		$referral_error = false;
		if ( (int) get_option( Installer::OPTION, 0 ) >= 15 ) {
			$referral_rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT status, COUNT(*) AS total FROM {$tables['referrals']}
				WHERE business_id=%d AND status IN ('manual_review','partial_refund_review','refund_review')
				GROUP BY status", $bid
			), ARRAY_A );
			$referral_error = ! is_array( $referral_rows ) || '' !== (string) $wpdb->last_error;
		}
		self::$read_error = $reward_error || $awards_error || $referral_error;
		if ( self::$read_error ) { return $result;
		}
		foreach ( (array) $referral_rows as $row ) {
			$key = 'referral_' . (string) $row['status'];
			if ( isset( $result[$key] ) ) { $result[$key] = max( 0, (int) $row['total'] );
			}
		}
		foreach ( array_merge( (array) $reward_rows, (array) $award_rows ) as $row ) {
			if ( isset( $result[ (string) $row['status'] ] ) ) {
				$result[ (string) $row['status'] ] = max( 0, (int) $row['total'] );
			}
		}
		return $result;
	}

	public static function healthy(): bool { return ! self::$read_error; }

	public static function total( array $counts ): int {
		return array_sum( $counts );
	}

	public static function summary( array $counts ): void {
		if ( ! self::healthy() ) {
			echo '<div class="notice notice-warning inline"><p>' .
				esc_html__( 'Could not read loyalty recovery records. Check the installed database before treating the queue as empty.', 'hvacb' ) .
				'</p></div>';
			return;
		}
		$n = self::total( $counts );
		if ( $n < 1 ) { return;
		}
		$url = add_query_arg( array(
			'page' => RewardsHubPage::PAGE, 'tab' => 'exceptions',
		), admin_url( 'admin.php' ) );
		echo '<div class="hvacb-card" role="status"><strong>' .
			esc_html( sprintf( _n( '%d loyalty exception needs attention', '%d loyalty exceptions need attention', $n, 'hvacb' ), $n ) ) .
			'</strong> <a href="' . esc_url( $url ) . '">' .
			esc_html__( 'Review exceptions', 'hvacb' ) . '</a><p class="description">' .
			esc_html__( 'Unconfirmed points returns, uncertain credits, referral identity reviews and refunds awaiting reconciliation. Viewing these records does not trigger customer messages.', 'hvacb' ) .
			'</p></div>';
	}

	private static function rows(): array {
		global $wpdb;
		$t = self::tables();
		$bid = self::business_id();
		if ( ! $bid ) { return array( array(), array(), array() );
		}
		$rewards = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,customer_id,wp_user_id,points_cost,status,updated_at
			FROM {$t['rewards']}
			WHERE business_id=%d AND status IN ('return_pending','return_verify')
			ORDER BY updated_at ASC,id ASC LIMIT %d",
			$bid, self::MAX_ROWS
		), ARRAY_A );
		$awards = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,customer_id,wp_user_id,source_id,event_type,points,status,updated_at,business_id,data
			FROM {$t['awards']}
			WHERE business_id=%d AND status IN ('credit_verify','held_refund_review')
			ORDER BY updated_at ASC,id ASC LIMIT %d",
			$bid, self::MAX_ROWS
		), ARRAY_A );
		$referrals = array();
		if ( (int) get_option( Installer::OPTION, 0 ) >= 15 ) {
			$referrals = $wpdb->get_results( $wpdb->prepare(
				"SELECT id,booking_id,referrer_user_id,status,source_code,created_at,updated_at
				FROM {$t['referrals']}
				WHERE business_id=%d AND status IN ('manual_review','partial_refund_review','refund_review')
				ORDER BY updated_at ASC,id ASC LIMIT %d",
				$bid, self::MAX_ROWS
			), ARRAY_A );
		}
		return array( (array) $rewards, (array) $awards, (array) $referrals );
	}

	/** Verify the original native myCred reference AND exact expected points. */
	private static function native_check( int $uid, string $ref, int $id, int $expected ): array {
		if ( $uid < 1 || $id < 1 || $expected < 1 ) { return array(
			'kind' => 'unverified', 'label' => __( 'Customer or amount needs investigation', 'hvacb' ),
		);
		}
		if ( ! MyCredLedger::available() || ! MyCredLedger::history_available() ) {
			return array( 'kind' => 'unavailable', 'label' =>
				__( 'Points ledger unavailable; do not attempt an adjustment', 'hvacb' ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'myCRED_log';
		$point_type = defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT creds FROM {$table}
			WHERE user_id=%d AND ref=%s AND ref_id=%d AND ctype=%s LIMIT 3",
			$uid, sanitize_key( $ref ), $id, $point_type
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array( 'kind' => 'unavailable', 'label' =>
				__( 'Points history could not be read', 'hvacb' ) );
		}
		if ( ! $rows ) { return array( 'kind' => 'missing', 'label' =>
			__( 'No matching native credit found', 'hvacb' ) );
		}
		if ( 1 !== count( $rows ) ) { return array( 'kind' => 'mismatch', 'label' =>
			__( 'Multiple native entries; manual investigation required', 'hvacb' ) );
		}
		$amount = (float) $rows[0]['creds'];
		if ( $amount <= 0 || abs( $amount - $expected ) > 0.0000001 ) {
			return array( 'kind' => 'mismatch', 'label' =>
				__( 'Native credited amount differs; manual investigation required', 'hvacb' ) );
		}
		return array( 'kind' => 'confirmed', 'label' =>
			__( 'Native credit and amount verified', 'hvacb' ) );
	}

	private static function return_action( array $row ): string {
		$id = (int) $row['id'];
		if ( $id < 1 ) { return '';
		}
		$label = 'return_verify' === (string) $row['status']
			? __( 'Recheck points', 'hvacb' )
			: __( 'Retry point return', 'hvacb' );
		// Uses the existing owner-capability, per-reward nonce, POST-only
		// handler; return_verify never initiates another native credit.
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) .
			'" style="display:inline-block">' .
			wp_nonce_field( 'hvacb_reward_' . $id, '_wpnonce', true, false ) .
			'<input type="hidden" name="action" value="hvacb_reward_decide">' .
			'<input type="hidden" name="id" value="' . $id . '">' .
			'<input type="hidden" name="decision" value="retry">' .
			'<input type="hidden" name="return_to" value="exceptions">' .
			'<button type="submit" class="button">' . esc_html( $label ) . '</button></form>';
	}

	private static function booking_action( int $booking_id ): string {
		if ( $booking_id < 1 || ! current_user_can( 'hvacb_manage_bookings' ) ) { return '';
		}
		$url = \HVACB\Admin\Bookings\Scope::detail_url( $booking_id );
		return '<a class="button" href="' . esc_url( $url ) . '">' .
			esc_html__( 'View booking', 'hvacb' ) . '</a>';
	}

	public static function render( array $counts ): void {
		if ( ! current_user_can( 'hvacb_manage_rewards' ) ) { return;
		}
		echo '<h2 class="hvacb-h2">' . esc_html__( 'Loyalty exceptions', 'hvacb' ) . '</h2>';
		echo '<p class="hvacb-sub">' .
			esc_html__( 'Only unresolved cases. Points remain in the points ledger; this screen cannot issue adjustments, change refunds or override booking balances.', 'hvacb' ) .
			'</p>';
		$result = isset( $_GET['reward_result'] )
			? sanitize_key( wp_unslash( $_GET['reward_result'] ) ) : '';
		if ( 'done' === $result ) { echo '<div class="notice notice-success inline"><p>' .
			esc_html__( 'The native points return was verified and the reward record updated.', 'hvacb' ) .
			'</p></div>';
		}
		if ( 'attention' === $result ) { echo '<div class="notice notice-warning inline"><p>' .
			esc_html__( 'The return remains unresolved. Check points history; no additional credit has been confirmed.', 'hvacb' ) .
			'</p></div>';
		}
		if ( ! self::healthy() ) {
			echo '<div class="notice notice-warning inline"><p>' .
				esc_html__( 'Loyalty exception data is currently unavailable. No recovery operation is possible from this screen.', 'hvacb' ) .
				'</p></div>';
			return;
		}
		$n = self::total( $counts );
		if ( ! $n ) {
			echo '<div class="hvacb-card"><p>' .
				esc_html__( 'No unresolved loyalty exceptions. All clear.', 'hvacb' ) .
				'</p></div>';
			return;
		}
		$referral_count = (int) $counts['referral_manual_review'] +
			(int) $counts['referral_partial_refund_review'] +
			(int) $counts['referral_refund_review'];
		echo '<p><strong>' . esc_html( number_format_i18n( $n ) ) . '</strong> ' .
			esc_html__( 'require review:', 'hvacb' ) . ' ' .
			esc_html( sprintf( __( '%d pending point returns, %d uncertain returns, %d credits to verify, %d partial-refund awards held, %d referral exceptions.', 'hvacb' ),
				$counts['return_pending'], $counts['return_verify'],
				$counts['credit_verify'], $counts['held_refund_review'], $referral_count ) ) . '</p>';

		list( $rewards, $awards, $referrals ) = self::rows();
		echo '<div class="hvacb-card"><h3>' . esc_html__( 'Reward point returns', 'hvacb' ) .
			'</h3><div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		foreach ( array( 'Request', 'Customer', 'Points', 'Situation', 'Points check', 'Action' ) as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rewards ) { echo '<tr><td colspan="6">' . esc_html__( 'No pending reward returns.', 'hvacb' ) . '</td></tr>';
		}
		foreach ( $rewards as $row ) {
			$verify = 'return_verify' === (string) $row['status'];
			$native = self::native_check( (int) $row['wp_user_id'],
				'hvacb_reward_undo', (int) $row['id'], (int) $row['points_cost'] );
			$safe = in_array( $native['kind'], array( 'confirmed', 'missing' ), true );
			$action = $safe ? self::return_action( $row )
				: esc_html__( 'Manual investigation required', 'hvacb' );
			echo '<tr><td>' . esc_html( '#' . (int) $row['id'] ) . '</td><td>' .
				esc_html( '#' . (int) $row['customer_id'] ) . '</td><td>' .
				esc_html( number_format_i18n( (int) $row['points_cost'] ) ) .
				'</td><td>' . esc_html( $verify
					? __( 'Previous credit outcome uncertain', 'hvacb' )
					: __( 'Return has not been finalized', 'hvacb' ) ) .
				'</td><td>' . esc_html( $native['label'] ) . '</td><td>' . $action . '</td></tr>';
		}
		echo '</tbody></table></div></div>';

		echo '<div class="hvacb-card"><h3>' . esc_html__( 'Pending award reconciliation', 'hvacb' ) .
			'</h3><div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		foreach ( array( 'Event', 'Booking / Source', 'Points', 'Situation', 'Source check', 'Next step' ) as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $awards ) { echo '<tr><td colspan="6">' . esc_html__( 'No awards awaiting reconciliation.', 'hvacb' ) . '</td></tr>';
		}
		foreach ( $awards as $row ) {
			$is_credit = 'credit_verify' === (string) $row['status'];
			$is_booking = in_array( (string) $row['event_type'],
				array( 'booking_completed', 'booking_milestone' ), true );
			$source = $is_booking ? (int) $row['source_id'] : 0;
			if ( $is_credit ) {
				$description = __( 'Points credit requires verification', 'hvacb' );
				$native = self::native_check( (int) $row['wp_user_id'],
					'hvacb_' . (string) $row['event_type'], (int) $row['id'],
					(int) $row['points'] );
				$source_state = $native['label'];
			} else {
				$description = __( 'Partial refund: original award held', 'hvacb' );
				$current = BookingPointIntegrity::pending_state( $row );
				$source_state = array(
					'refund_partial' => __( 'Native order partially refunded', 'hvacb' ),
					'refund' => __( 'Native order now fully refunded', 'hvacb' ),
					'cancelled' => __( 'Booking cancelled', 'hvacb' ),
					'eligible' => __( 'Order now eligible; still held for review', 'hvacb' ),
					'hold' => __( 'Original order needs verification', 'hvacb' ),
				)[ $current ] ?? __( 'Check original order', 'hvacb' );
			}
			$action = self::booking_action( $source );
			echo '<tr><td>' . esc_html( '#' . (int) $row['id'] . ' · ' .
				(string) $row['event_type'] ) .
				'</td><td>' . esc_html( $source ? '#' . $source : __( 'Account event', 'hvacb' ) ) .
				'</td><td>' . esc_html( number_format_i18n( (int) $row['points'] ) ) .
				'</td><td>' . esc_html( $description ) .
				'</td><td>' . esc_html( $source_state ) .
				'</td><td>' . ( $action ?: esc_html__( 'Read-only: investigate ledger and original order', 'hvacb' ) ) .
				'</td></tr>';
		}
		echo '</tbody></table></div></div>';
		echo '<div class="hvacb-card"><h3>' . esc_html__( 'Referral exceptions requiring review', 'hvacb' ) .
			'</h3><p class="description">' .
			esc_html__( 'Review the original booking, settlement/refund and points history before deciding what is owed. This table is read-only and never awards or debits points.', 'hvacb' ) .
			'</p><div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		foreach ( array( 'Referral', 'Booking', 'Referrer', 'Situation', 'Next step' ) as $label ) {
			echo '<th>' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $referrals ) { echo '<tr><td colspan="5">' .
			esc_html__( 'No referral exceptions awaiting review.', 'hvacb' ) . '</td></tr>';
		}
		foreach ( $referrals as $referral ) {
			$status = (string) $referral['status'];
			$situation = array(
				'manual_review' => __( 'Possible shared household or identity concern', 'hvacb' ),
				'partial_refund_review' => __( 'Partial refund: referral eligibility needs review', 'hvacb' ),
				'refund_review' => __( 'Full refund: confirm native points reversal or retry', 'hvacb' ),
			)[$status] ?? __( 'Referral needs investigation', 'hvacb' );
			$booking_id = (int) $referral['booking_id'];
			$booking_action = self::booking_action( $booking_id );
			echo '<tr><td>' . esc_html( '#' . (int) $referral['id'] ) .
				'</td><td>' . esc_html( '#' . $booking_id ) .
				'</td><td>' . esc_html( '#' . (int) $referral['referrer_user_id'] ) .
				'</td><td>' . esc_html( $situation ) .
				'</td><td>' . ( $booking_action ?: esc_html__( 'Investigate in Bookings and Orders', 'hvacb' ) ) .
				'</td></tr>';
		}
		echo '</tbody></table></div></div>';
		if ( count( $rewards ) >= self::MAX_ROWS || count( $awards ) >= self::MAX_ROWS ||
			count( $referrals ) >= self::MAX_ROWS ) {
			echo '<p class="description">' . esc_html__( 'Only the oldest 30 cases per section are shown; totals include all unresolved records.', 'hvacb' ) . '</p>';
		}
		echo '<p class="description">' .
			esc_html__( 'No email, push alert or loyalty transaction is generated by opening this screen. Only a deliberate confirmed reward-return action can attempt its existing recovery.', 'hvacb' ) .
			'</p>';
	}
}
