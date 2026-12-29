<?php
namespace HVACB\Admin;

use HVACB\Admin\Bookings\BookingActions;
use HVACB\Notifications\InboxLanes;
use HVACB\Notifications\InboxQuery;
use HVACB\Reputation\Cases;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Inbox: one work queue for the owner and the team.
 *
 * What is on the screen is work, grouped into lanes by what it needs. The first
 * page is rendered on the server so it is useful with no JavaScript at all;
 * assets/js/inbox.js then takes over lane switching, filtering, marking read and
 * snoozing, through the REST routes in Rest\InboxRoutes.
 *
 * Personal alert settings and the push card are not work, so they live behind
 * one disclosure at the end rather than above the queue.
 */
final class NotificationInboxPage {
	const PAGE = 'hvacb-inbox';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 19 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_hvacb_inbox_case_update', array( __CLASS__, 'case_update' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			Menu::SLUG,
			__( 'Inbox', 'hvacb' ),
			__( 'Inbox', 'hvacb' ),
			'hvacb_manage_bookings',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function assets( $hook ): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::PAGE !== $page || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			return;
		}
		$css = 'assets/css/inbox.css';
		$js  = 'assets/js/inbox.js';
		wp_enqueue_style(
			'hvacb-inbox',
			HVACB_URL . $css,
			array(),
			is_readable( HVACB_PATH . $css ) ? (string) filemtime( HVACB_PATH . $css ) : HVACB_VERSION
		);
		wp_enqueue_script(
			'hvacb-inbox',
			HVACB_URL . $js,
			array(),
			is_readable( HVACB_PATH . $js ) ? (string) filemtime( HVACB_PATH . $js ) : HVACB_VERSION,
			true
		);
		wp_add_inline_script( 'hvacb-inbox', 'window.hvacbInbox=' . wp_json_encode( array(
			'api'   => rest_url( HVACB_REST_NAMESPACE . '/inbox' ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
		) ) . ';', 'before' );
	}

	/** The no-JavaScript fallback for the issue stepper. */
	public static function case_update(): void {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_POST['case_id'] ) ? absint( wp_unslash( $_POST['case_id'] ) ) : 0;
		check_admin_referer( 'hvacb_inbox_case_' . $id );
		$next = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$ok   = Cases::update_status( $id, $next );
		wp_safe_redirect( add_query_arg(
			array( 'page' => self::PAGE, 'lane' => InboxLanes::LANE_ISSUES, 'case_updated' => $ok ? 1 : 0 ),
			admin_url( 'admin.php' )
		) );
		exit;
	}

	private static function current_lane(): string {
		$lane = isset( $_GET['lane'] ) ? sanitize_key( wp_unslash( $_GET['lane'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $lane, InboxLanes::lanes(), true ) ? $lane : InboxLanes::LANE_NEEDS;
	}

	private static function current_filter(): string {
		$filter = isset( $_GET['who'] ) ? sanitize_key( wp_unslash( $_GET['who'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $filter, array( 'all', 'mine', 'unassigned' ), true ) ? $filter : 'all';
	}

	private static function lane_url( string $lane, string $filter ): string {
		return add_query_arg(
			array( 'page' => self::PAGE, 'lane' => $lane, 'who' => $filter ),
			admin_url( 'admin.php' )
		);
	}

	/** The one primary button for a row: a real action where we have one, otherwise the booking. */
	private static function action_url( array $row ): string {
		if ( 'case' === $row['kind'] ) {
			return add_query_arg(
				array( 'page' => self::PAGE, 'lane' => InboxLanes::LANE_ISSUES, 'case' => (int) $row['case_id'] ),
				admin_url( 'admin.php' )
			);
		}
		if ( 'review_request' === $row['step'] ) {
			return BookingActions::link( (int) $row['booking_id'], 'confirm' );
		}
		return $row['detail_url'] . $row['target'];
	}

	private static function lanes_nav( array $counts, string $lane, string $filter ): void {
		echo '<nav class="hvacb-inbox-lanes" aria-label="' . esc_attr__( 'Inbox lanes', 'hvacb' ) . '">';
		foreach ( InboxLanes::lanes() as $key ) {
			$on    = $key === $lane;
			$count = (int) ( $counts[ $key ] ?? 0 );
			printf(
				'<a class="hvacb-lane%1$s" href="%2$s" data-lane="%3$s"%4$s>%5$s <span class="hvacb-lane-count">%6$d</span></a>',
				$on ? ' is-on' : '',
				esc_url( self::lane_url( $key, $filter ) ),
				esc_attr( $key ),
				$on ? ' aria-current="page"' : '',
				esc_html( InboxLanes::lane_label( $key ) ),
				$count
			);
		}
		echo '</nav>';
	}

	private static function filters_nav( string $lane, string $filter ): void {
		$choices = array(
			'all'        => __( 'Everyone', 'hvacb' ),
			'mine'       => __( 'Mine', 'hvacb' ),
			'unassigned' => __( 'Unassigned', 'hvacb' ),
		);
		echo '<div class="hvacb-inbox-filters" role="group" aria-label="' . esc_attr__( 'Whose work to show', 'hvacb' ) . '">';
		foreach ( $choices as $key => $label ) {
			printf(
				'<a class="hvacb-chip%1$s" href="%2$s" data-filter="%3$s">%4$s</a>',
				$key === $filter ? ' is-on' : '',
				esc_url( self::lane_url( $lane, $key ) ),
				esc_attr( $key ),
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	private static function row( array $row ): void {
		$tone = sanitize_html_class( (string) $row['tone'] );
		echo '<article class="hvacb-inbox-row" data-thread="' . (int) $row['thread_id'] . '" data-booking="' . (int) $row['booking_id'] . '">';

		echo '<header class="hvacb-row-head">';
		echo '<div class="hvacb-row-who">';
		echo '<h3>' . esc_html( '' !== $row['customer'] ? $row['customer'] : __( 'Customer', 'hvacb' ) ) . '</h3>';
		echo '<span class="hvacb-pill hvacb-pill-' . esc_attr( $tone ) . '">' . esc_html( $row['status_label'] ) . '</span>';
		if ( ! empty( $row['unread'] ) ) {
			echo '<span class="hvacb-unread" role="img" aria-label="' . esc_attr__( 'Not opened yet', 'hvacb' ) . '"></span>';
		}
		if ( ! empty( $row['snoozed'] ) ) {
			echo '<span class="hvacb-snoozed">' . esc_html( sprintf( /* translators: %s: date and time */ __( 'Put aside until %s', 'hvacb' ), $row['snoozed_until'] ) ) . '</span>';
		}
		echo '</div>';
		if ( '' !== (string) $row['amount'] ) {
			echo '<p class="hvacb-row-amount">' . esc_html( $row['amount'] ) . '</p>';
		}
		echo '</header>';

		echo '<p class="hvacb-row-summary">' . esc_html( $row['summary'] ) . '</p>';

		echo '<p class="hvacb-row-meta">';
		echo '<a href="' . esc_url( $row['detail_url'] ) . '">' . esc_html( $row['reference'] ) . '</a>';
		if ( '' !== (string) $row['when'] ) {
			echo ' <span aria-hidden="true">&middot;</span> ' . esc_html( $row['when'] );
		}
		if ( '' !== (string) $row['staff_name'] ) {
			echo ' <span aria-hidden="true">&middot;</span> ' . esc_html( $row['staff_name'] );
		} elseif ( 'booking' === $row['kind'] ) {
			echo ' <span aria-hidden="true">&middot;</span> ' . esc_html__( 'Unassigned', 'hvacb' );
		}
		echo '</p>';

		echo '<footer class="hvacb-row-foot">';
		echo '<a class="button button-primary" href="' . esc_url( self::action_url( $row ) ) . '">' . esc_html( $row['action_label'] ) . '</a>';
		if ( (int) $row['thread_id'] > 0 ) {
			echo '<button type="button" class="button hvacb-js" data-act="snooze" data-thread="' . (int) $row['thread_id'] . '" hidden>' . esc_html__( 'Put aside', 'hvacb' ) . '</button>';
			if ( ! empty( $row['unread'] ) ) {
				echo '<button type="button" class="button hvacb-js" data-act="read" data-thread="' . (int) $row['thread_id'] . '" hidden>' . esc_html__( 'Mark read', 'hvacb' ) . '</button>';
			}
		}
		printf(
			'<span class="hvacb-row-age%1$s">%2$s</span>',
			! empty( $row['age_is_late'] ) ? ' is-late' : '',
			esc_html( $row['age_label'] )
		);
		echo '</footer>';
		echo '</article>';
	}

	private static function empty_state( string $lane ): void {
		$copy = array(
			InboxLanes::LANE_NEEDS   => array( __( 'Nothing is waiting on you', 'hvacb' ), __( 'New requests, payments to check and jobs to assign appear here.', 'hvacb' ) ),
			InboxLanes::LANE_UPDATES => array( __( 'No recent updates', 'hvacb' ), __( 'Confirmations, payments and cancellations appear here.', 'hvacb' ) ),
			InboxLanes::LANE_EARLIER => array( __( 'Nothing earlier', 'hvacb' ), __( 'Closed jobs stay here for reference.', 'hvacb' ) ),
			InboxLanes::LANE_ISSUES  => array( __( 'No open customer issues', 'hvacb' ), __( 'When someone reports a problem after a visit, it appears here with its job.', 'hvacb' ) ),
		);
		$text = $copy[ $lane ] ?? $copy[ InboxLanes::LANE_NEEDS ];
		echo '<div class="hvacb-inbox-empty"><p class="hvacb-empty-title">' . esc_html( $text[0] ) . '</p><p>' . esc_html( $text[1] ) . '</p></div>';
	}

	/** One case, opened from the Customer issues lane. */
	private static function case_detail( int $id ): void {
		$case = Cases::find( $id );
		if ( ! $case || ! Cases::can_manage( $case ) ) {
			echo '<div class="hvacb-inbox-empty"><p>' . esc_html__( 'This issue is not available to your account.', 'hvacb' ) . '</p></div>';
			return;
		}
		echo '<article class="hvacb-inbox-case">';
		echo '<h2>' . esc_html( sprintf( /* translators: %d: case number */ __( 'Customer issue #%d', 'hvacb' ), $id ) ) . '</h2>';
		echo '<p><a href="' . esc_url( \HVACB\Admin\Bookings\Scope::detail_url( (int) $case['booking_id'] ) ) . '">' . esc_html__( 'Open the booking', 'hvacb' ) . '</a></p>';
		echo '<p><strong>' . esc_html__( 'Status', 'hvacb' ) . ':</strong> ' . esc_html( ucfirst( str_replace( '_', ' ', (string) $case['status'] ) ) ) . '</p>';

		$labels = Cases::issue_labels( $case );
		if ( $labels ) {
			echo '<h3>' . esc_html__( 'What the customer chose', 'hvacb' ) . '</h3><ul>';
			foreach ( $labels as $label ) {
				echo '<li>' . esc_html( $label ) . '</li>';
			}
			echo '</ul>';
		}
		if ( '' !== trim( (string) $case['note'] ) ) {
			echo '<blockquote>' . nl2br( esc_html( (string) $case['note'] ) ) . '</blockquote>';
		}
		echo '<p>' . ( ! empty( $case['contact_requested'] )
			? esc_html__( 'The customer asked to be contacted.', 'hvacb' )
			: esc_html__( 'No callback was requested.', 'hvacb' ) ) . '</p>';

		$history = Cases::history( $id );
		if ( $history ) {
			echo '<h3>' . esc_html__( 'History', 'hvacb' ) . '</h3><ol class="hvacb-inbox-timeline">';
			foreach ( $history as $entry ) {
				echo '<li><span>' . esc_html( ucfirst( str_replace( '_', ' ', (string) $entry['event_type'] ) ) ) . '</span><time>' .
					esc_html( get_date_from_gmt( (string) $entry['created_at'], 'j M Y, g:i a' ) ) . '</time></li>';
			}
			echo '</ol>';
		}

		$steps = array(
			'open'        => array( 'in_progress', 'resolved' ),
			'in_progress' => array( 'open', 'resolved' ),
			'resolved'    => array( 'reopened' ),
			'reopened'    => array( 'in_progress', 'resolved' ),
		);
		$next = $steps[ (string) $case['status'] ] ?? array();
		if ( $next ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hvacb-case-form">';
			echo '<input type="hidden" name="action" value="hvacb_inbox_case_update">';
			echo '<input type="hidden" name="case_id" value="' . (int) $id . '">';
			wp_nonce_field( 'hvacb_inbox_case_' . $id );
			echo '<label for="hvacb-case-status">' . esc_html__( 'Move this to', 'hvacb' ) . '</label> ';
			echo '<select name="status" id="hvacb-case-status">';
			foreach ( $next as $option ) {
				echo '<option value="' . esc_attr( $option ) . '">' . esc_html( ucfirst( str_replace( '_', ' ', $option ) ) ) . '</option>';
			}
			echo '</select> <button type="submit" class="button button-primary">' . esc_html__( 'Update', 'hvacb' ) . '</button>';
			echo '</form>';
		}
		echo '</article>';
	}

	private static function personal_settings(): void {
		echo '<details class="hvacb-inbox-settings"><summary>' . esc_html__( 'Alerts on this device', 'hvacb' ) . '</summary>';
		echo '<div class="hvacb-inbox-settings-body">';

		$push = \HVACB\Notifications\PushConfiguration::status();
		if ( empty( $push['ready'] ) ) {
			echo '<p class="hvacb-inbox-note">' . esc_html__( 'Phone alerts are switched off for this business. Ask the owner to turn them on under Messages & alerts, Channels. Your inbox still works.', 'hvacb' ) . '</p>';
		} else {
			// The guided sheet lives in the page footer (TeamAlerts); these buttons open it.
			echo '<p data-team-alerts-status aria-live="polite">' . esc_html__( 'Checking this phone…', 'hvacb' ) . '</p>';
			echo '<p><button type="button" class="button button-primary" data-team-alerts-open>' . esc_html__( 'Set up alerts on this phone', 'hvacb' ) . '</button> ';
			echo '<button type="button" class="button" data-team-alerts-off hidden>' . esc_html__( 'Turn off on this phone', 'hvacb' ) . '</button></p>';
		}

		echo '<h3>' . esc_html__( 'What may interrupt me', 'hvacb' ) . '</h3>';
		echo '<div data-hvacb-notification-preferences></div>';
		echo '</div></details>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$lane   = self::current_lane();
		$filter = self::current_filter();
		$case   = isset( $_GET['case'] ) ? absint( wp_unslash( $_GET['case'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap hvacb-admin hvacb-inbox">';
		echo '<div class="hvacb-page-head"><h1>' . esc_html__( 'Inbox', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'Everything waiting on you or your team, grouped by job rather than one line per event.', 'hvacb' ) . '</p>';

		if ( isset( $_GET['case_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$ok = (bool) absint( wp_unslash( $_GET['case_updated'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-' . ( $ok ? 'success' : 'error' ) . ' inline"><p>' .
				esc_html( $ok ? __( 'Issue updated.', 'hvacb' ) : __( 'That status change was not allowed.', 'hvacb' ) ) .
				'</p></div>';
		}

		if ( $case > 0 ) {
			echo '<p><a href="' . esc_url( self::lane_url( InboxLanes::LANE_ISSUES, $filter ) ) . '">&larr; ' . esc_html__( 'Back to the inbox', 'hvacb' ) . '</a></p>';
			self::case_detail( $case );
			echo '</div>';
			return;
		}

		$page = InboxQuery::page( get_current_user_id(), $lane, $filter );

		echo '<div class="hvacb-inbox-bar">';
		self::lanes_nav( $page['counts'], $lane, $filter );
		echo '<div class="hvacb-inbox-bar-right">';
		self::filters_nav( $lane, $filter );
		echo '<button type="button" class="button hvacb-js" data-act="read-all" hidden>' . esc_html__( 'Mark all read', 'hvacb' ) . '</button>';
		echo '</div></div>';

		echo '<div class="hvacb-inbox-list" data-inbox-list aria-live="polite">';
		if ( $page['rows'] ) {
			foreach ( $page['rows'] as $row ) {
				self::row( $row );
			}
		} else {
			self::empty_state( $lane );
		}
		echo '</div>';

		if ( ! empty( $page['has_more'] ) ) {
			echo '<p class="hvacb-inbox-more">' . esc_html__( 'Showing the most recent 25. Narrow the list with the filters above.', 'hvacb' ) . '</p>';
		}

		self::personal_settings();
		echo '</div>';
	}
}
