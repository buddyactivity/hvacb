<?php
namespace HVACB\Admin;

use HVACB\Plans\EntitlementStore;
use HVACB\Plans\PlanService;
use HVACB\Plans\PlanStore;
use HVACB\Plans\VisitOffers;
use HVACB\Plans\VisitService;
use HVACB\Plans\VisitStore;

defined( 'ABSPATH' ) || exit;

/**
 * The two working lists under Plans: Customer plans (who holds what, with the owner's exceptions) and
 * Visits due (scheduled visits that still need a booking). Same patterns as the Plans list: a toolbar,
 * one table per group, row actions, nothing hidden that a person needs. Saving goes through
 * PlansPage::entitlement_action, so the field names here must not change.
 */
final class PlansLists {

	private static function url( array $args ): string {
		return add_query_arg( array( 'page' => PlansPage::PAGE ) + $args, admin_url( 'admin.php' ) );
	}

	/** Opens a form that posts to admin-post with the shared nonce. One hidden input, no duplicate element ids. */
	private static function form( string $action, array $hidden = array() ): string {
		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( PlansPage::NONCE ) ) . '">';
		foreach ( $hidden as $k => $v ) {
			$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		return $out;
	}

	/** Whole days from $from to $to (both Y-m-d). Negative when $to is earlier. */
	private static function days_between( string $from, string $to ): int {
		$a = strtotime( $from . ' 12:00:00 UTC' );
		$b = strtotime( $to . ' 12:00:00 UTC' );
		return ( $a && $b ) ? (int) round( ( $b - $a ) / DAY_IN_SECONDS ) : 0;
	}

	private static function relative( int $d ): string {
		if ( 0 === $d ) {
			return __( 'Today', 'hvacb' );
		}
		if ( $d > 0 ) {
			/* translators: %d: number of days */
			return sprintf( _n( 'In %d day', 'In %d days', $d, 'hvacb' ), $d );
		}
		/* translators: %d: number of days */
		return sprintf( _n( '%d day ago', '%d days ago', -$d, 'hvacb' ), -$d );
	}

	// ---------------------------------------------------------------- customer plans

	public static function customers(): void {
		$q      = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$status = sanitize_key( $_GET['status'] ?? '' );
		$rows   = EntitlementStore::search( $q );
		$bals   = EntitlementStore::balances( array_column( $rows, 'id' ) );
		$can    = PlanService::can_manage();
		$plans  = PlanStore::all( true );
		$today  = PlanService::today();
		$names  = array(
			'active'        => array( __( 'Active', 'hvacb' ), 'success' ),
			'pending_start' => array( __( 'Starts at first booking', 'hvacb' ), 'info' ),
			'exhausted'     => array( __( 'Used up', 'hvacb' ), 'muted' ),
			'expired'       => array( __( 'Expired', 'hvacb' ), 'warning' ),
			'cancelled'     => array( __( 'Withdrawn', 'hvacb' ), 'danger' ),
		);

		$items  = array();
		$counts = array();
		foreach ( $rows as $e ) {
			$v    = PlanService::view( $e, $bals[ $e['id'] ] ?? 0 );
			$live = (string) $v['live'];
			$counts[ $live ] = ( $counts[ $live ] ?? 0 ) + 1;
			if ( '' === $status || $status === $live ) {
				$items[] = array( 'e' => $e, 'v' => $v, 'live' => $live );
			}
		}

		// Give a plan by hand.
		if ( $can && $plans ) {
			echo '<details class="hvacb-card hvacb-give"><summary>' . esc_html__( 'Give a plan by hand', 'hvacb' ) . '</summary>';
			echo self::form( 'hvacb_entitlement_action', array( 'op' => 'grant' ) );
			echo '<div class="hvacb-give-grid">';
			echo '<label>' . esc_html__( 'Plan', 'hvacb' ) . '<select name="plan_id">';
			foreach ( $plans as $pl ) {
				echo '<option value="' . (int) $pl['id'] . '">' . esc_html( $pl['name'] ) . '</option>';
			}
			echo '</select></label>';
			echo '<label>' . esc_html__( 'Customer name', 'hvacb' ) . '<input name="name" required></label>';
			echo '<label>' . esc_html__( 'Email', 'hvacb' ) . '<input type="email" name="email" required></label>';
			echo '<label>' . esc_html__( 'Phone', 'hvacb' ) . '<input name="phone"></label>';
			echo '<label class="hvacb-give-wide">' . esc_html__( 'Reason (kept in the history)', 'hvacb' ) . '<input name="reason" required></label>';
			echo '<div class="hvacb-give-go"><button class="button button-primary">' . esc_html__( 'Give plan', 'hvacb' ) . '</button></div>';
			echo '</div></form></details>';
		}

		// Toolbar.
		echo '<div class="hvacb-toolbar"><form method="get"><input type="hidden" name="page" value="' . esc_attr( PlansPage::PAGE ) . '"><input type="hidden" name="tab" value="customers">';
		echo '<label class="screen-reader-text" for="hvacb-cp-search">' . esc_html__( 'Search customer plans', 'hvacb' ) . '</label><input id="hvacb-cp-search" type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Name, email, phone or code', 'hvacb' ) . '">';
		echo '<label class="screen-reader-text" for="hvacb-cp-status">' . esc_html__( 'Filter by status', 'hvacb' ) . '</label><select id="hvacb-cp-status" name="status"><option value="">' . esc_html__( 'All statuses', 'hvacb' ) . '</option>';
		foreach ( $names as $k => $n ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $status, $k, false ) . '>' . esc_html( $n[0] . ( isset( $counts[ $k ] ) ? ' (' . (int) $counts[ $k ] . ')' : '' ) ) . '</option>';
		}
		echo '</select><button class="button">' . esc_html__( 'Filter', 'hvacb' ) . '</button>';
		if ( '' !== $q || '' !== $status ) {
			echo '<a href="' . esc_url( self::url( array( 'tab' => 'customers' ) ) ) . '">' . esc_html__( 'Clear', 'hvacb' ) . '</a>';
		}
		echo '</form><div class="hvacb-count">' . esc_html( sprintf( /* translators: %d: number of customer plans */ _n( '%d customer plan', '%d customer plans', count( $items ), 'hvacb' ), count( $items ) ) ) . '</div></div>';

		if ( ! $items ) {
			$msg = ( '' !== $q || '' !== $status ) ? __( 'No customer plan matches that.', 'hvacb' ) : __( 'No customer has a plan yet. Plans appear here when a customer buys one, or when you give one by hand.', 'hvacb' );
			echo '<div class="hvacb-card hvacb-empty-card"><p>' . esc_html( $msg ) . '</p></div>';
			return;
		}

		echo '<div class="hvacb-table-wrap"><table class="wp-list-table widefat"><thead><tr><th scope="col">' . esc_html__( 'Customer', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Plan', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Balance', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Ends', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Status', 'hvacb' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'hvacb' ) . '</span></th></tr></thead><tbody>';
		foreach ( $items as $it ) {
			$e       = $it['e'];
			$v       = $it['v'];
			$live    = $it['live'];
			$id      = (int) $e['id'];
			$granted = max( 0, (int) $e['granted_units'] );
			$left    = max( 0, (int) $v['balance'] );
			$pct     = $granted > 0 ? (int) min( 100, round( 100 * $left / $granted ) ) : 0;
			$contact = trim( $e['customer_email'] . ( $e['customer_phone'] ? ' · ' . $e['customer_phone'] : '' ) );
			$ends    = (string) $e['expires_on'];
			$endsub  = '';
			if ( '' !== $ends && in_array( $live, array( 'active', 'pending_start' ), true ) ) {
				$dl = self::days_between( $today, $ends );
				if ( $dl >= 0 && $dl <= 30 ) {
					/* translators: %d: days left */
					$endsub = sprintf( _n( 'Ends in %d day', 'Ends in %d days', $dl, 'hvacb' ), $dl );
				}
			}
			echo '<tr><td><strong>' . esc_html( $e['customer_name'] ) . '</strong><span class="hvacb-subline">' . esc_html( $contact ) . '</span></td>';
			echo '<td>' . esc_html( (string) ( $e['rules']['name'] ?? '' ) ) . '<span class="hvacb-subline">' . esc_html( $e['code'] ) . '</span></td>';
			echo '<td><strong>' . $left . '</strong> / ' . $granted . '<span class="hvacb-meter" aria-hidden="true"><i style="width:' . $pct . '%"></i></span></td>';
			echo '<td>' . ( '' !== $ends ? esc_html( $ends ) : '<span class="hvacb-subline">' . esc_html__( 'No end date', 'hvacb' ) . '</span>' ) . ( '' !== $endsub ? '<span class="hvacb-subline is-warn">' . esc_html( $endsub ) . '</span>' : '' ) . '</td>';
			$n = $names[ $live ] ?? array( ucwords( str_replace( '_', ' ', $live ) ), 'muted' );
			echo '<td><span class="hvacb-badge hvacb-badge--' . esc_attr( $n[1] ) . '">' . esc_html( $n[0] ) . '</span></td>';
			echo '<td class="hvacb-cell-end"><button type="button" class="button" data-detail="hvacb-d-' . $id . '" aria-expanded="true" aria-controls="hvacb-d-' . $id . '">' . esc_html__( 'Manage', 'hvacb' ) . '</button></td></tr>';

			// The detail row stays visible without the script; the script folds it and the button opens it.
			echo '<tr id="hvacb-d-' . $id . '" class="hvacb-detail-row"><td colspan="6"><div class="hvacb-panel">';
			echo '<div><h3>' . esc_html__( 'History', 'hvacb' ) . '</h3>';
			self::history( $id );
			echo '</div>';
			if ( $can && 'cancelled' !== $live ) {
				echo '<div><h3>' . esc_html__( 'Exceptions', 'hvacb' ) . '</h3><p class="hvacb-help">' . esc_html__( 'Every change needs a reason and is kept in the history.', 'hvacb' ) . '</p>';
				self::exceptions( $id, $q );
				echo '</div>';
			}
			echo '</div></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function history( int $id ): void {
		$rows = array_slice( EntitlementStore::ledger( $id ), 0, 12 );
		if ( ! $rows ) {
			echo '<p class="hvacb-help">' . esc_html__( 'Nothing recorded yet.', 'hvacb' ) . '</p>';
			return;
		}
		echo '<ul class="hvacb-timeline">';
		foreach ( $rows as $r ) {
			echo '<li><time>' . esc_html( get_date_from_gmt( $r['created_at'], 'j M Y, g:i a' ) ) . '</time>' . esc_html( ( (int) $r['delta'] > 0 ? '+' : '' ) . (int) $r['delta'] . ' · ' . $r['reason'] . ( $r['note'] ? ' · ' . $r['note'] : '' ) ) . '</li>';
		}
		echo '</ul>';
	}

	/** The four exceptions, each its own small form with a required reason. */
	private static function exceptions( int $id, string $q ): void {
		$ops = array(
			'adjust'   => array( __( 'Add or remove', 'hvacb' ), __( 'Change the balance. Use a minus to remove.', 'hvacb' ), '<input type="number" name="delta" placeholder="+1 or -1" aria-label="' . esc_attr__( 'Amount to add or remove', 'hvacb' ) . '" required>', __( 'Apply', 'hvacb' ), false ),
			'extend'   => array( __( 'Extend to', 'hvacb' ), __( 'Move the end date later.', 'hvacb' ), '<input type="date" name="date" aria-label="' . esc_attr__( 'New end date', 'hvacb' ) . '" required>', __( 'Extend', 'hvacb' ), false ),
			'override' => array( __( 'Allow one more use today', 'hvacb' ), __( 'Lets one more booking use this plan today.', 'hvacb' ), '', __( 'Allow', 'hvacb' ), false ),
			'withdraw' => array( __( 'Withdraw', 'hvacb' ), __( 'Ends the plan for this customer. The history stays.', 'hvacb' ), '', __( 'Withdraw plan', 'hvacb' ), true ),
		);
		echo '<div class="hvacb-actions-grid">';
		foreach ( $ops as $op => $o ) {
			echo '<div class="hvacb-action' . ( $o[4] ? ' is-danger' : '' ) . '">' . self::form( 'hvacb_entitlement_action', array( 'op' => $op, 'entitlement_id' => $id, 'q' => $q ) );
			echo '<strong>' . esc_html( $o[0] ) . '</strong><span class="hvacb-help">' . esc_html( $o[1] ) . '</span>' . $o[2]; // phpcs:ignore WordPress.Security.EscapeOutput -- built above with escaped attributes
			echo '<input name="reason" placeholder="' . esc_attr__( 'Reason (required)', 'hvacb' ) . '" aria-label="' . esc_attr__( 'Reason', 'hvacb' ) . '" required>';
			echo '<button class="button"' . ( $o[4] ? ' data-confirm="' . esc_attr__( 'Withdraw this plan from the customer?', 'hvacb' ) . '"' : '' ) . '>' . esc_html( $o[3] ) . '</button></form></div>';
		}
		echo '</div>';
	}

	// ---------------------------------------------------------------- visits due

	public static function visits(): void {
		$days  = absint( $_GET['days'] ?? 14 );
		$days  = in_array( $days, array( 14, 30, 60 ), true ) ? $days : 14;
		$today = PlanService::today();
		$limit = ( new \DateTimeImmutable( $today ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
		$slots = \HVACB\Plans\VisitStore::open( 300, $limit );

		$groups = array(
			'missed'   => array( __( 'Overdue', 'hvacb' ), __( 'The booking window has passed and nothing is booked.', 'hvacb' ), array() ),
			'due'      => array( __( 'Due now', 'hvacb' ), __( 'Customers have been or are being reminded.', 'hvacb' ), array() ),
			'upcoming' => array( __( 'Coming up', 'hvacb' ), __( 'Not yet due.', 'hvacb' ), array() ),
		);
		$waiting = $slots ? VisitOffers::waiting( array_column( $slots, 'id' ) ) : array();
		foreach ( $slots as $s ) {
			$e = EntitlementStore::find( (int) $s['entitlement_id'] );
			if ( ! $e || 'cancelled' === $e['status'] || ! isset( $groups[ $s['status'] ] ) ) {
				continue;
			}
			$groups[ $s['status'] ][2][] = array( 's' => $s, 'e' => $e );
		}

		echo '<div class="hvacb-toolbar"><form method="get"><input type="hidden" name="page" value="' . esc_attr( PlansPage::PAGE ) . '"><input type="hidden" name="tab" value="visits">';
		echo '<label for="hvacb-vd-days">' . esc_html__( 'Show visits due within', 'hvacb' ) . '</label><select id="hvacb-vd-days" name="days">';
		foreach ( array( 14, 30, 60 ) as $d ) {
			echo '<option value="' . $d . '"' . selected( $days, $d, false ) . '>' . esc_html( sprintf( /* translators: %d: number of days */ __( '%d days', 'hvacb' ), $d ) ) . '</option>';
		}
		echo '</select><button class="button">' . esc_html__( 'Show', 'hvacb' ) . '</button></form>';
		$parts = array();
		foreach ( $groups as $g ) {
			$parts[] = count( $g[2] ) . ' ' . strtolower( $g[0] );
		}
		echo '<div class="hvacb-count">' . esc_html( implode( ' · ', $parts ) ) . '</div></div>';

		$total = count( $groups['missed'][2] ) + count( $groups['due'][2] ) + count( $groups['upcoming'][2] );
		if ( ! $total ) {
			echo '<div class="hvacb-card hvacb-empty-card"><h2>' . esc_html__( 'Nothing is waiting', 'hvacb' ) . '</h2><p>' . esc_html( sprintf( /* translators: %d: number of days */ __( 'No scheduled visit needs a booking in the next %d days.', 'hvacb' ), $days ) ) . '</p></div>';
			return;
		}

		foreach ( $groups as $key => $g ) {
			if ( ! $g[2] ) {
				continue;
			}
			echo '<h2 class="hvacb-group-title">' . esc_html( $g[0] ) . ' <span class="hvacb-group-count' . ( 'missed' === $key ? ' is-alert' : '' ) . '">' . count( $g[2] ) . '</span><span class="hvacb-group-help">' . esc_html( $g[1] ) . '</span></h2>';
			echo '<div class="hvacb-table-wrap"><table class="wp-list-table widefat"><thead><tr><th scope="col">' . esc_html__( 'Customer', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Plan', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Visit', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Due', 'hvacb' ) . '</th><th scope="col">' . esc_html__( 'Contact', 'hvacb' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'hvacb' ) . '</span></th></tr></thead><tbody>';
			foreach ( $g[2] as $r ) {
				$s     = $r['s'];
				$e     = $r['e'];
				$phone = trim( (string) $e['customer_phone'] );
				$mail  = trim( (string) $e['customer_email'] );
				echo '<tr><td><strong>' . esc_html( $e['customer_name'] ) . '</strong></td>';
				echo '<td>' . esc_html( (string) ( $e['rules']['name'] ?? '' ) ) . '<span class="hvacb-subline">' . esc_html( $e['code'] ) . '</span></td>';
				echo '<td>' . (int) $s['seq'] . ' / ' . (int) $e['granted_units'] . ( in_array( (int) $s['id'], $waiting, true ) ? '<span class="hvacb-subline"><span class="hvacb-badge hvacb-badge--info">' . esc_html__( 'Times suggested', 'hvacb' ) . '</span></span>' : '' ) . '</td>';
				echo '<td><strong>' . esc_html( VisitService::date( $s['due_on'] ) ) . '</strong><span class="hvacb-subline' . ( 'missed' === $key ? ' is-warn' : '' ) . '">' . esc_html( self::relative( self::days_between( $today, $s['due_on'] ) ) ) . '</span></td>';
				echo '<td>';
				if ( '' !== $phone ) {
					echo '<a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>';
				}
				if ( '' !== $mail ) {
					echo '<span class="hvacb-subline"><a href="' . esc_url( 'mailto:' . $mail ) . '">' . esc_html( $mail ) . '</a></span>';
				}
				echo '</td><td class="hvacb-cell-end"><a class="button" href="' . esc_url( self::url( array( 'tab' => 'customers', 's' => $e['code'] ) ) ) . '">' . esc_html__( 'Open plan', 'hvacb' ) . '</a></td></tr>';
			}
			echo '</tbody></table></div>';
		}
	}
}
