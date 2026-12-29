<?php
/**
 * Rewards & Loyalty > Points ledger: one screen for what a customer earned and where it went.
 * Read-only apart from the existing Approve / Reject buttons, which post to the existing hvacb_reward_decide handler.
 *
 * @package HVACB
 */

namespace HVACB\Admin;

use HVACB\Loyalty\StatementService;

defined( 'ABSPATH' ) || exit;

final class CustomerLedgerPage {

	/** Rewards that need the owner: waiting for approval, or a points return that did not finish. */
	private static function decisions(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( "SELECT id, customer_id, reward_label, points_cost, status, created_at FROM {$wpdb->prefix}hvacb_growth_redemptions WHERE status IN ('pending','return_pending','return_verify') ORDER BY id ASC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows as $r ) {
			$c = StatementService::contact( (int) $r['customer_id'] ); // Staff only see their own customers.
			if ( $c ) {
				$r['contact'] = $c;
				$out[]        = $r;
			}
		}
		return $out;
	}

	private static function form( int $id, string $decision, string $label, string $class ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hvacb-lg-form">' .
			wp_nonce_field( 'hvacb_reward_' . $id, '_wpnonce', true, false ) .
			'<input type="hidden" name="action" value="hvacb_reward_decide"><input type="hidden" name="id" value="' . $id . '">' .
			'<input type="hidden" name="decision" value="' . esc_attr( $decision ) . '"><input type="hidden" name="return_to" value="history">' .
			'<button type="submit" class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => RewardsHubPage::PAGE, 'tab' => 'history' ), $args ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		wp_enqueue_style( 'hvacb-ledger', HVACB_URL . 'assets/css/hvacb-ledger.css', array(), HVACB_VERSION );
		echo '<div class="hvacb-lg">';
		echo '<h2 class="hvacb-h2">' . esc_html__( 'Points ledger', 'hvacb' ) . '</h2>';
		echo '<p class="hvacb-sub">' . esc_html__( 'Pick a customer to see every point they earned and where it was spent, including vouchers.', 'hvacb' ) . '</p>';

		$result = isset( $_GET['reward_result'] ) ? sanitize_key( wp_unslash( $_GET['reward_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'attention' === $result ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This request needs attention. If points were not confirmed returned, it stays pending for recovery.', 'hvacb' ) . '</p></div>';
		} elseif ( 'done' === $result ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Reward change confirmed.', 'hvacb' ) . '</p></div>';
		}

		self::render_decisions();

		$q   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$cid = isset( $_GET['customer'] ) ? absint( $_GET['customer'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<form method="get" class="hvacb-lg-search"><input type="hidden" name="page" value="' . esc_attr( RewardsHubPage::PAGE ) . '"><input type="hidden" name="tab" value="history">';
		echo '<label class="screen-reader-text" for="hvacb-lg-s">' . esc_html__( 'Find a customer', 'hvacb' ) . '</label>';
		echo '<input type="search" id="hvacb-lg-s" name="s" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Find a customer by name, email or phone', 'hvacb' ) . '"> ';
		echo '<button class="button button-primary" type="submit">' . esc_html__( 'Find', 'hvacb' ) . '</button></form>';

		if ( $cid ) {
			self::render_customer( $cid );
		} elseif ( ! empty( $_GET['gifts'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			GiveRewardPage::render_all();
		} else {
			$list = '' !== $q ? StatementService::search( $q ) : StatementService::recent_customers();
			echo '<h3 class="hvacb-lg-h3">' . esc_html( '' !== $q ? __( 'Matching customers', 'hvacb' ) : __( 'Customers with recent points activity', 'hvacb' ) ) . '</h3>';
			if ( ! $list ) {
				echo '<p>' . esc_html__( 'No customers found.', 'hvacb' ) . '</p>';
			} else {
				echo '<ul class="hvacb-lg-people">';
				foreach ( $list as $c ) {
					echo '<li><a href="' . esc_url( self::url( array( 'customer' => $c['id'] ) ) ) . '"><strong>' . esc_html( $c['name'] ) . '</strong><span>' . esc_html( trim( $c['email'] . ' ' . $c['phone'] ) ) . '</span></a></li>';
				}
				echo '</ul>';
			}
			GiveRewardPage::render_recent();
		}
		echo '</div>';
	}

	private static function render_decisions(): void {
		$items = self::decisions();
		if ( ! $items ) {
			return;
		}
		echo '<section class="hvacb-lg-decide"><h3>' . esc_html__( 'Needs your decision', 'hvacb' ) . ' (' . count( $items ) . ')</h3><ul>';
		foreach ( $items as $r ) {
			$retry = 'pending' !== $r['status'];
			echo '<li><div><strong>' . esc_html( $r['contact']['name'] ) . '</strong> · ' . esc_html( $r['reward_label'] ) .
				' · ' . esc_html( number_format_i18n( (int) $r['points_cost'] ) ) . ' ' . esc_html__( 'points', 'hvacb' ) .
				'<br><small>' . esc_html( $retry ? __( 'Points return did not finish', 'hvacb' ) : __( 'Waiting for approval', 'hvacb' ) ) .
				' · <a href="' . esc_url( self::url( array( 'customer' => $r['contact']['id'] ) ) ) . '">' . esc_html__( 'Open ledger', 'hvacb' ) . '</a></small></div><div class="hvacb-lg-btns">';
			echo $retry ? self::form( (int) $r['id'], 'retry', __( 'Retry', 'hvacb' ), '' ) : // phpcs:ignore WordPress.Security.EscapeOutput
				self::form( (int) $r['id'], 'approve', __( 'Approve', 'hvacb' ), 'button-primary' ) .
				self::form( (int) $r['id'], 'reject', __( 'Reject and return points', 'hvacb' ), '' );
			echo '</div></li>';
		}
		echo '</ul></section>';
	}

	private static function render_customer( int $cid ): void {
		$stmt = StatementService::can_view( $cid ) ? StatementService::build( $cid ) : null;
		if ( ! $stmt ) {
			echo '<p>' . esc_html__( 'That customer was not found, or is not one you can see.', 'hvacb' ) . '</p>';
			return;
		}
		$f = array(
			'view' => isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'all', // phpcs:ignore WordPress.Security.NonceVerification
			'type' => isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'from' => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'to'   => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
			'q'    => isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification
		);
		if ( ! in_array( $f['view'], array( 'all', 'earned', 'redeemed' ), true ) ) {
			$f['view'] = 'all';
		}
		$rows  = StatementService::filter( $stmt['rows'], $f );
		$total = count( $rows );
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$rows  = array_slice( $rows, ( $paged - 1 ) * StatementService::PER_PAGE, StatementService::PER_PAGE );
		$s     = StatementService::summary_text( $stmt );
		$base  = array( 'customer' => $cid );

		echo '<div class="hvacb-lg-head"><div><h3 class="hvacb-lg-h3">' . esc_html( $stmt['contact']['name'] ) . '</h3><span class="hvacb-lg-meta">' .
			esc_html( trim( $stmt['contact']['email'] . ' · ' . $stmt['contact']['phone'], ' ·' ) ) . '</span></div>' .
			'<a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Change customer', 'hvacb' ) . '</a></div>';

		GiveRewardPage::render_card( $cid );

		echo '<div class="hvacb-lg-cards">';
		$cards = array(
			array( __( 'Points balance', 'hvacb' ), $s['has_account'] ? $s['balance'] : '—' ),
			array( __( 'Earned', 'hvacb' ), $s['earned'] ),
			array( __( 'Spent', 'hvacb' ), $s['spent'] ),
			array( __( 'Waiting', 'hvacb' ), $s['waiting'] ),
			array( __( 'Vouchers ready', 'hvacb' ), $s['vouchers'] ),
		);
		foreach ( $cards as $c ) {
			echo '<div class="hvacb-lg-card"><span>' . esc_html( $c[0] ) . '</span><strong>' . esc_html( $c[1] ) . '</strong></div>';
		}
		echo '</div>';
		if ( ! $s['has_account'] ) {
			echo '<p class="hvacb-lg-note">' . esc_html( '' === $stmt['contact']['email'] ? __( 'This contact has no email, so points cannot be added to a balance yet.', 'hvacb' ) : __( 'This customer has no website account yet. Their points are waiting and will be added once they have one.', 'hvacb' ) ) . '</p>';
		} elseif ( ! $s['reconciled'] ) {
			echo '<p class="hvacb-lg-note">' . esc_html__( 'The listed points do not add up to the stored balance, so a running balance is not shown.', 'hvacb' ) . '</p>';
		}

		echo '<nav class="hvacb-lg-tabs">';
		foreach ( array( 'all' => __( 'All activity', 'hvacb' ), 'earned' => __( 'Earned', 'hvacb' ), 'redeemed' => __( 'Redeemed', 'hvacb' ) ) as $k => $l ) {
			echo '<a class="' . ( $k === $f['view'] ? 'is-active' : '' ) . '" href="' . esc_url( self::url( array_merge( $base, $f, array( 'view' => $k, 'paged' => 1 ) ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';

		echo '<form method="get" class="hvacb-lg-filters"><input type="hidden" name="page" value="' . esc_attr( RewardsHubPage::PAGE ) . '"><input type="hidden" name="tab" value="history"><input type="hidden" name="customer" value="' . (int) $cid . '"><input type="hidden" name="view" value="' . esc_attr( $f['view'] ) . '">';
		echo '<select name="type" aria-label="' . esc_attr__( 'Type', 'hvacb' ) . '"><option value="">' . esc_html__( 'All types', 'hvacb' ) . '</option>';
		foreach ( StatementService::types() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['type'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><input type="date" name="from" value="' . esc_attr( $f['from'] ) . '" aria-label="' . esc_attr__( 'From', 'hvacb' ) . '"><input type="date" name="to" value="' . esc_attr( $f['to'] ) . '" aria-label="' . esc_attr__( 'To', 'hvacb' ) . '">';
		echo '<input type="search" name="q" value="' . esc_attr( $f['q'] ) . '" placeholder="' . esc_attr__( 'Booking number', 'hvacb' ) . '"><button class="button" type="submit">' . esc_html__( 'Filter', 'hvacb' ) . '</button>';
		echo '<a class="button-link" href="' . esc_url( self::url( $base ) ) . '">' . esc_html__( 'Clear', 'hvacb' ) . '</a></form>';

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing to show for this view.', 'hvacb' ) . '</p>';
		} else {
			echo '<div class="hvacb-lg-list">';
			foreach ( $rows as $r ) {
				$p = StatementService::present( $r );
				echo '<div class="hvacb-lg-row hvacb-lg-' . esc_attr( $p['tone'] ) . '"><div class="hvacb-lg-when">' . esc_html( $p['date'] ) . '<small>' . esc_html( $p['time'] ) . '</small></div>';
				echo '<div class="hvacb-lg-what"><strong>' . esc_html( $p['label'] ) . '</strong>';
				if ( '' !== $p['note'] ) {
					echo '<small>' . esc_html( $p['note'] ) . '</small>';
				}
				if ( '' !== $p['booking'] ) {
					echo '<small>' . ( $p['url'] ? '<a href="' . esc_url( $p['url'] ) . '">' . esc_html( $p['booking'] ) . '</a>' : esc_html( $p['booking'] ) ) . '</small>';
				}
				echo '</div><div class="hvacb-lg-amt">' . esc_html( $p['benefit'] );
				if ( '' !== $p['balance'] ) {
					echo '<small>' . esc_html__( 'Balance', 'hvacb' ) . ' ' . esc_html( $p['balance'] ) . '</small>';
				}
				echo '</div></div>';
			}
			echo '</div>';
		}

		$pages = (int) ceil( $total / StatementService::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p class="hvacb-lg-pager">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				echo '<a class="button' . ( $i === $paged ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( array_merge( $base, $f, array( 'paged' => $i ) ) ) ) . '">' . (int) $i . '</a> ';
			}
			echo '</p>';
		}
	}
}