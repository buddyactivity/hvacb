<?php
namespace HVACB\Admin;

use HVACB\Core\AuditLog;

defined( 'ABSPATH' ) || exit;

/** HVACB > Activity log: a read-only list of sensitive actions, for the business owner. */
final class AuditLogPage {
	const PAGE     = 'hvacb-activity-log';
	const CAP      = 'hvacb_manage_team';
	const PER_PAGE = 50;

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 22 );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Activity log', 'hvacb' ), __( 'Activity log', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function label( string $action ): string {
		$known = array(
			'permissions_saved'  => __( 'Permissions saved', 'hvacb' ),
			'permissions_reset'  => __( 'Permissions reset', 'hvacb' ),
			'export'             => __( 'CSV export', 'hvacb' ),
			'user_created'       => __( 'User created', 'hvacb' ),
			'user_deleted'       => __( 'User deleted', 'hvacb' ),
			'user_role_changed'  => __( 'Role changed', 'hvacb' ),
			'user_role_added'    => __( 'Role added', 'hvacb' ),
			'user_role_removed'  => __( 'Role removed', 'hvacb' ),
			'refund_recorded'    => __( 'Refund recorded', 'hvacb' ),
		);
		if ( isset( $known[ $action ] ) ) {
			return $known[ $action ];
		}
		if ( 0 === strpos( $action, 'booking_' ) ) {
			return sprintf( /* translators: %s: booking action */ __( 'Booking: %s', 'hvacb' ), str_replace( '_', ' ', substr( $action, 8 ) ) );
		}
		if ( 0 === strpos( $action, 'reward_' ) ) {
			return sprintf( /* translators: %s: reward decision */ __( 'Reward: %s', 'hvacb' ), str_replace( '_', ' ', substr( $action, 7 ) ) );
		}
		return ucfirst( str_replace( '_', ' ', $action ) );
	}

	/** Role names as the business knows them; slugs only if the role no longer exists. */
	private static function role_names( array $slugs ): string {
		$names = wp_roles()->get_names();
		$out   = array();
		foreach ( $slugs as $s ) {
			$s = (string) $s;
			if ( '' === $s ) {
				continue;
			}
			$out[] = isset( $names[ $s ] ) ? $names[ $s ] : $s;
		}
		return $out ? implode( ', ', $out ) : __( 'no role', 'hvacb' );
	}

	private static function person( int $id ): string {
		$u = $id ? get_userdata( $id ) : false;
		return $u ? (string) $u->display_name : '#' . $id;
	}

	/** One plain sentence for a row, as safe HTML. Falls back to the stored summary. */
	private static function sentence( array $r ): string {
		$d  = json_decode( (string) ( $r['details'] ?? '' ), true );
		$d  = is_array( $d ) ? $d : array();
		$id = (int) $r['object_id'];
		$a  = (string) $r['action'];
		if ( 'user_created' === $a ) {
			return esc_html( sprintf( /* translators: 1: person, 2: role */ __( '%1$s was added as %2$s.', 'hvacb' ), self::person( $id ), self::role_names( (array) ( $d['roles'] ?? array() ) ) ) );
		}
		if ( 'user_role_changed' === $a ) {
			return esc_html( sprintf( /* translators: 1: person, 2: old role, 3: new role */ __( '%1$s: role changed from %2$s to %3$s.', 'hvacb' ), self::person( $id ), self::role_names( (array) ( $d['from'] ?? array() ) ), self::role_names( array( (string) ( $d['to'] ?? '' ) ) ) ) );
		}
		if ( 'user_role_added' === $a ) {
			return esc_html( sprintf( /* translators: 1: person, 2: role */ __( '%1$s was given the %2$s role.', 'hvacb' ), self::person( $id ), self::role_names( array( (string) ( $d['role'] ?? '' ) ) ) ) );
		}
		if ( 'user_role_removed' === $a ) {
			return esc_html( sprintf( /* translators: 1: person, 2: role */ __( '%1$s lost the %2$s role.', 'hvacb' ), self::person( $id ), self::role_names( array( (string) ( $d['role'] ?? '' ) ) ) ) );
		}
		if ( 'user_deleted' === $a ) {
			return esc_html( sprintf( /* translators: 1: user number, 2: role */ __( 'User #%1$d (%2$s) was deleted.', 'hvacb' ), $id, self::role_names( (array) ( $d['roles'] ?? array() ) ) ) );
		}
		if ( 'booking' === (string) $r['object_type'] && $id && 0 === strpos( $a, 'booking_' ) ) {
			$do      = substr( $a, 8 );
			$phrases = array(
				'created'          => __( 'was created', 'hvacb' ),
				'cancel'           => __( 'was cancelled', 'hvacb' ),
				'decline'          => __( 'was declined', 'hvacb' ),
				'no_show'          => __( 'was marked as no-show', 'hvacb' ),
				'complete'         => __( 'was marked complete', 'hvacb' ),
				'reschedule'       => __( 'was rescheduled', 'hvacb' ),
				'assign'           => __( 'had a technician assigned', 'hvacb' ),
				'payment_accept'   => __( 'had a payment accepted', 'hvacb' ),
				'payment_decline'  => __( 'had a payment declined', 'hvacb' ),
				'closeout_recheck' => __( 'had its close-out re-checked', 'hvacb' ),
				'create_order'     => __( 'had an order created', 'hvacb' ),
				'send_invoice'     => __( 'had an invoice sent', 'hvacb' ),
			);
			$text   = isset( $phrases[ $do ] ) ? $phrases[ $do ] : str_replace( '_', ' ', $do );
			$result = (string) ( $d['result'] ?? '' );
			$tail   = '';
			if ( 'held' === $result ) {
				$tail = ' ' . __( '(on hold, waiting)', 'hvacb' );
			} elseif ( 'failed' === $result ) {
				$tail = ' ' . sprintf( /* translators: %s: reason */ __( '(did not go through: %s)', 'hvacb' ), (string) ( $d['reason'] ?? '' ) );
			} elseif ( 'created' === $do && ! empty( $d['source'] ) ) {
				$tail = ' (' . str_replace( '_', ' ', (string) $d['source'] ) . ')';
			}
			$link = '<a href="' . esc_url( \HVACB\Admin\Bookings\Scope::detail_url( $id ) ) . '">' . esc_html( sprintf( /* translators: %d: booking number */ __( 'Booking #%d', 'hvacb' ), $id ) ) . '</a>';
			return $link . ' ' . esc_html( $text . $tail ) . '.';
		}
		return esc_html( (string) $r['summary'] );
	}
	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters
		$action = isset( $_GET['log_action'] ) ? sanitize_key( wp_unslash( $_GET['log_action'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$data  = AuditLog::query( $action, $paged, self::PER_PAGE );
		$pages = (int) max( 1, ceil( $data['total'] / self::PER_PAGE ) );

		echo '<div class="wrap hvacb-admin"><div class="hvacb-page-head"><h1>' . esc_html__( 'Activity log', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html( sprintf( /* translators: %d: days */ __( 'Who changed permissions, exported data, changed users or took important booking actions. Read-only; entries older than %d days are removed automatically.', 'hvacb' ), AuditLog::KEEP_DAYS ) ) . '</p>';
		echo '<div class="hvacb-card"><form method="get" style="margin-bottom:12px"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><select name="log_action"><option value="">' . esc_html__( 'All actions', 'hvacb' ) . '</option>';
		foreach ( AuditLog::actions_present() as $a ) {
			echo '<option value="' . esc_attr( $a ) . '"' . selected( $action, $a, false ) . '>' . esc_html( self::label( $a ) ) . '</option>';
		}
		echo '</select> <button class="button">' . esc_html__( 'Filter', 'hvacb' ) . '</button></form>';

		if ( ! $data['rows'] ) {
			echo '<p>' . esc_html__( 'Nothing recorded yet.', 'hvacb' ) . '</p></div></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'hvacb' ) . '</th><th>' . esc_html__( 'Who', 'hvacb' ) . '</th><th>' . esc_html__( 'What', 'hvacb' ) . '</th><th>' . esc_html__( 'Details', 'hvacb' ) . '</th></tr></thead><tbody>';
		// Entries written before 25 Nov 2026 recorded a new user three times (created, role added, role changed): show the creation once. Nothing is deleted.
		$created = array();
		foreach ( $data['rows'] as $r ) {
			if ( 'user_created' === $r['action'] ) {
				$created[ (int) $r['object_id'] ] = strtotime( $r['created_at'] . ' UTC' );
			}
		}
		foreach ( $data['rows'] as $r ) {
			if ( in_array( $r['action'], array( 'user_role_added', 'user_role_changed' ), true ) && isset( $created[ (int) $r['object_id'] ] ) && abs( strtotime( $r['created_at'] . ' UTC' ) - $created[ (int) $r['object_id'] ] ) <= 5 ) {
				continue;
			}
			$u    = (int) $r['user_id'] ? get_userdata( (int) $r['user_id'] ) : false;
			$who  = $u ? $u->display_name : ( (int) $r['user_id'] ? '#' . (int) $r['user_id'] : __( 'System', 'hvacb' ) );
			$when = get_date_from_gmt( (string) $r['created_at'], 'd M Y, H:i' );
			echo '<tr><td>' . esc_html( $when ) . '</td><td>' . esc_html( $who ) . ( '' !== (string) $r['user_role'] ? ' <span class="description">(' . esc_html( self::role_names( array( (string) $r['user_role'] ) ) ) . ')</span>' : '' ) . '</td>';
			echo '<td><strong>' . esc_html( self::label( (string) $r['action'] ) ) . '</strong><br>' . self::sentence( $r ) . '</td><td>';
			if ( ! empty( $r['details'] ) ) {
				$pretty = wp_json_encode( json_decode( (string) $r['details'], true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
				echo '<details><summary>' . esc_html__( 'Show', 'hvacb' ) . '</summary><pre style="white-space:pre-wrap;margin:6px 0 0">' . esc_html( (string) $pretty ) . '</pre></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			) ) ) . '</div></div>';
		}
		echo '</div></div>';
	}
}
