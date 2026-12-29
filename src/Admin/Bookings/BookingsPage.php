<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingFilters;
use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingViews;
use HVACB\Core\TerminologyRegistry;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** All Bookings: the list with saved views, and the detail screen for one booking. */
final class BookingsPage {

	/** Loads the list stylesheet and script on the list screen only (the booking screen has its own look). */
	public static function assets( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen switch
		if ( 'toplevel_page_hvacb' !== $hook || ! empty( $_GET['booking'] ) ) { return;
		}
		$css = HVACB_PATH . 'assets/css/bookings-list.css';
		$js  = HVACB_PATH . 'assets/js/bookings-list.js';
		wp_enqueue_style( 'hvacb-bookings-list', \HVACB\Support\Assets::url( 'assets/css/bookings-list.css' ), array( 'hvacb-admin' ), file_exists( $css ) ? (string) filemtime( $css ) : HVACB_VERSION );
		wp_enqueue_script( 'hvacb-bookings-list', \HVACB\Support\Assets::url( 'assets/js/bookings-list.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : HVACB_VERSION, true );
	}

	public static function render() {
		if ( ! current_user_can( 'hvacb_manage_bookings' ) ) { return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen switch
		$id = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0;
		echo '<div class="wrap hvacb-admin">';
		$id ? BookingPage::render( $id ) : self::render_list();
		echo '</div>';
	}

	/** Date types and presets, in the words shown to people. */
	private static function date_types(): array {
		return array( 'appt' => __( 'Appointment date', 'hvacb' ), 'created' => __( 'Created', 'hvacb' ), 'done' => __( 'Completed', 'hvacb' ) );
	}

	private static function presets(): array {
		return array(
			'today' => __( 'Today', 'hvacb' ), 'tomorrow' => __( 'Tomorrow', 'hvacb' ), 'yesterday' => __( 'Yesterday', 'hvacb' ),
			'this_week' => __( 'This week', 'hvacb' ), 'last_week' => __( 'Last week', 'hvacb' ), 'next7' => __( 'Next 7 days', 'hvacb' ),
			'last7' => __( 'Last 7 days', 'hvacb' ), 'last30' => __( 'Last 30 days', 'hvacb' ), 'this_month' => __( 'This month', 'hvacb' ),
			'next_month' => __( 'Next month', 'hvacb' ), 'last_month' => __( 'Last month', 'hvacb' ), 'this_year' => __( 'This year', 'hvacb' ),
			'last_year' => __( 'Last year', 'hvacb' ), 'month' => __( 'A month…', 'hvacb' ), 'custom' => __( 'Custom range…', 'hvacb' ),
		);
	}

	/** More-filters choices in the words shown to people: key => label => [value => label]. */
	private static function choices(): array {
		$walk = TerminologyRegistry::verb( 'walk_in' );
		return array(
			'st'   => array( __( 'Status', 'hvacb' ), array( 'needs_approval' => __( 'Needs approval', 'hvacb' ), 'confirmed' => __( 'Confirmed', 'hvacb' ), 'in_progress' => __( 'In progress', 'hvacb' ), 'completed' => __( 'Completed', 'hvacb' ), 'cancelled' => __( 'Cancelled', 'hvacb' ), 'declined' => __( 'Declined', 'hvacb' ), 'no_show' => __( 'No-show', 'hvacb' ) ) ),
			'as'   => array( __( 'Assignment', 'hvacb' ), array( 'assigned' => __( 'Assigned', 'hvacb' ), 'unassigned' => __( 'Unassigned', 'hvacb' ), 'suggested' => __( 'Suggested only', 'hvacb' ) ) ),
			'src'  => array( __( 'Source', 'hvacb' ), array( 'online' => __( 'Online', 'hvacb' ), 'walk_in' => $walk, 'phone' => __( 'Phone', 'hvacb' ), 'team' => __( 'Entered by team', 'hvacb' ) ) ),
			'mode' => array( __( 'Timing', 'hvacb' ), array( 'scheduled' => __( 'Scheduled', 'hvacb' ), 'immediate' => __( 'Immediate', 'hvacb' ) ) ),
			'pr'   => array( __( 'Pricing', 'hvacb' ), array( 'fixed' => __( 'Fixed price', 'hvacb' ), 'enquiry' => __( 'Estimate', 'hvacb' ) ) ),
			'q'    => array( __( 'Quotation', 'hvacb' ), array( 'draft' => __( 'Draft', 'hvacb' ), 'sent' => __( 'Sent', 'hvacb' ), 'approved' => __( 'Approved', 'hvacb' ), 'expired' => __( 'Expired', 'hvacb' ), 'ordered' => __( 'Ordered', 'hvacb' ) ) ),
			'ev'   => array( __( 'Reported payment', 'hvacb' ), array( 'reported' => __( 'Waiting for review', 'hvacb' ), 'accepted' => __( 'Accepted', 'hvacb' ), 'declined' => __( 'Declined', 'hvacb' ) ) ),
		);
	}

	private static function pays(): array {
		return array( 'unpaid' => __( 'Unpaid', 'hvacb' ), 'partial' => __( 'Part paid', 'hvacb' ), 'paid' => __( 'Paid', 'hvacb' ), 'part_refunded' => __( 'Part refunded', 'hvacb' ), 'refunded' => __( 'Refunded', 'hvacb' ) );
	}

	private static function render_list() {
		$f       = BookingsRequest::filters();
		$scope   = BookingsRequest::scope();
		$query   = BookingsRequest::query();
		$table   = new BookingsTable();
		$table->prepare_items();
		$counts  = $query->counts( $f, $scope ); // the tab numbers follow the filters and cover only what this person may see
		$labels  = BookingViews::labels();
		$view    = $f['view'];
		$team    = Scope::staff_id() > 0;
		$in_more = false;
		foreach ( BookingViews::groups() as $keys ) { if ( in_array( $view, $keys, true ) ) { $in_more = true;
		}
		}
		$staff = $team ? array() : ( new BookingRepository() )->staff_filter_options();

		echo '<div class="hvacb-page-head"><h1>' . esc_html( $team ? __( 'My bookings', 'hvacb' ) : __( 'All Bookings', 'hvacb' ) ) . '</h1>';
		if ( BookingsTools::can_export() ) {
			$over = $table->total() > BookingsTools::MAX_EXPORT_ROWS;
			echo '<a class="hvacb-bl-btn" href="' . esc_url( BookingsTools::export_url() ) . '"' . ( $over ? ' title="' . esc_attr( sprintf( __( 'The export holds the first %s bookings. Narrow the filters to export fewer.', 'hvacb' ), number_format_i18n( BookingsTools::MAX_EXPORT_ROWS ) ) ) . '"' : '' ) . '>' . esc_html__( 'Export CSV', 'hvacb' ) . ( $over ? ' *' : '' ) . '</a>';
		}
		echo '</div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'All bookings, estimates and quote drafts. Open a request to manage the work, agree pricing and track payment.', 'hvacb' ) . '</p>';
		self::notices();

		echo '<div class="hvacb-bl hvacb-bl-card">';
		self::strip( $counts, $view );

		// Views: the main ones across the top, the rest under More views. Every link keeps the filters.
		echo '<nav class="hvacb-bl-tabs" aria-label="' . esc_attr__( 'Booking views', 'hvacb' ) . '">';
		foreach ( BookingViews::primary() as $key ) {
			self::tab( $key, $labels[ $key ], (int) $counts[ $key ], $view === $key );
		}
		echo '<details class="hvacb-bl-more' . ( $in_more ? ' is-active' : '' ) . '"><summary>' . esc_html( $in_more ? $labels[ $view ] : __( 'More views', 'hvacb' ) ) . '</summary><div class="hvacb-bl-menu">';
		foreach ( BookingViews::groups() as $group => $keys ) {
			echo '<div class="hvacb-bl-menu-group"><span class="hvacb-bl-menu-title">' . esc_html( $group ) . '</span>';
			foreach ( $keys as $key ) {
				printf( '<a class="%s" href="%s">%s <span class="count">%s</span></a>', $view === $key ? 'is-active' : '', esc_url( BookingsRequest::url_for_view( $key ) ), esc_html( $labels[ $key ] ), esc_html( number_format_i18n( (int) $counts[ $key ] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</div>';
		}
		echo '</div></details></nav>';

		self::toolbar( $f, $staff );
		self::chips( $f, $staff, $view );

		// Table inside the bulk form.
		echo '<form id="hvacb-bulk-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingsTools::BULK ) . '">';
		wp_nonce_field( BookingsTools::BULK );
		echo '<div class="hvacb-bl-bulk" hidden><span class="hvacb-bl-bulk-count"></span>'
			. '<button type="submit" name="bulk" value="confirm" class="hvacb-bl-btn hvacb-bl-btn--primary" data-confirm="' . esc_attr__( 'Confirm the selected bookings? Only those waiting for approval will be confirmed.', 'hvacb' ) . '">' . esc_html__( 'Confirm selected', 'hvacb' ) . '</button>'
			. ( BookingsTools::can_export() ? '<button type="submit" name="bulk" value="export" class="hvacb-bl-btn">' . esc_html__( 'Export selected', 'hvacb' ) . '</button>' : '' ) . '</div>';
		$table->display();
		echo '</form>';
		self::totals( $query->summary( $f, $scope ) );
		echo '</div>';
	}

	private static function tab( string $key, string $label, int $count, bool $active ) {
		$alert = in_array( $key, array( 'needs_approval', 'payment_review', 'collect_payment' ), true ) && $count > 0;
		printf(
			'<a class="hvacb-bl-tab%s%s" href="%s">%s <span class="count">%s</span></a>',
			$active ? ' is-active' : '', $alert ? ' is-alert' : '', // phpcs:ignore WordPress.Security.EscapeOutput
			esc_url( BookingsRequest::url_for_view( $key ) ), esc_html( $label ), esc_html( number_format_i18n( $count ) )
		);
	}

	/** What needs a person today, one tap away. Shown on the full list only, and only when something is waiting. */
	private static function strip( array $counts, string $view ) {
		if ( 'all' !== $view ) { return;
		}
		$labels = BookingViews::labels();
		$items  = array();
		foreach ( array( 'needs_approval', 'payment_review', 'collect_payment', 'to_assign' ) as $key ) {
			if ( ! empty( $counts[ $key ] ) ) { $items[ $key ] = (int) $counts[ $key ];
			}
		}
		if ( ! $items ) { return;
		}
		echo '<div class="hvacb-bl-strip" role="region" aria-label="' . esc_attr__( 'Needs attention', 'hvacb' ) . '"><strong>' . esc_html__( 'Needs attention', 'hvacb' ) . '</strong>';
		foreach ( $items as $key => $n ) {
			echo '<a href="' . esc_url( BookingsRequest::url_for_view( $key ) ) . '"><span class="hvacb-bl-strip-n">' . esc_html( number_format_i18n( $n ) ) . '</span> ' . esc_html( $labels[ $key ] ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Search, team, payment, date and More filters (GET). The rows-per-page select in the footer joins this form.
	 *
	 * On a computer the filters sit in one row. On a phone they move into a bottom sheet behind one Filters button
	 * (same fields, same form), so the screen keeps only the search and the button.
	 */
	private static function toolbar( array $f, array $staff ) {
		$more    = BookingFilters::more_count( $f );
		$choices = self::choices();
		$active  = $more + ( $f['staff_id'] && ! Scope::staff_id() ? 1 : 0 ) + ( '' !== $f['payment_state'] ? 1 : 0 ) + ( '' !== $f['date_preset'] ? 1 : 0 );
		$reset   = Scope::list_url( 'all' === $f['view'] ? array() : array( 'view' => $f['view'] ) );
		echo '<form id="hvacb-filters-form" class="hvacb-bl-toolbar" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="hvacb"><input type="hidden" name="view" value="' . esc_attr( $f['view'] ) . '">';
		echo '<input type="hidden" name="orderby" value="' . esc_attr( $f['orderby'] ) . '"><input type="hidden" name="order" value="' . esc_attr( $f['order'] ) . '">';
		echo '<input type="search" class="hvacb-bl-search" name="s" value="' . esc_attr( $f['search'] ) . '" placeholder="' . esc_attr__( 'Search booking ID, name, phone, email or address', 'hvacb' ) . '" data-short="' . esc_attr__( 'Search ID, name, phone', 'hvacb' ) . '" aria-label="' . esc_attr__( 'Search bookings', 'hvacb' ) . '">';
		echo '<button type="button" class="hvacb-bl-fbtn" aria-controls="hvacb-bl-sheet" aria-expanded="false"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>' . esc_html__( 'Filters', 'hvacb' ) . ( $active ? '<span class="count">' . (int) $active . '</span>' : '' ) . '</button>';
		echo '<div class="hvacb-bl-scrim" hidden></div>';
		echo '<div id="hvacb-bl-sheet" class="hvacb-bl-sheet" role="dialog" aria-label="' . esc_attr__( 'Filters', 'hvacb' ) . '">';
		echo '<div class="hvacb-bl-sheet-head"><strong>' . esc_html__( 'Filters', 'hvacb' ) . '</strong><button type="button" class="hvacb-bl-sheet-x" aria-label="' . esc_attr__( 'Close filters', 'hvacb' ) . '">&times;</button></div>';
		echo '<div class="hvacb-bl-sheet-body">';
		if ( $staff || ! Scope::staff_id() ) {
			echo '<label class="hvacb-bl-fld"><span class="hvacb-bl-fld-l">' . esc_html( TerminologyRegistry::singular( 'staff' ) ) . '</span><select name="staff" data-autosubmit="1" aria-label="' . esc_attr( TerminologyRegistry::singular( 'staff' ) ) . '"><option value="0">' . esc_html( sprintf( __( 'All %s', 'hvacb' ), strtolower( TerminologyRegistry::plural( 'staff' ) ) ) ) . '</option>';
			foreach ( $staff as $s ) { printf( '<option value="%d"%s>%s</option>', (int) $s['id'], selected( $f['staff_id'], (int) $s['id'], false ), esc_html( $s['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</select></label>';
		}
		echo '<label class="hvacb-bl-fld"><span class="hvacb-bl-fld-l">' . esc_html__( 'Payment', 'hvacb' ) . '</span><select name="pay" data-autosubmit="1" aria-label="' . esc_attr__( 'Payment', 'hvacb' ) . '"><option value="">' . esc_html__( 'Any payment', 'hvacb' ) . '</option>';
		foreach ( self::pays() as $k => $label ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $f['payment_state'], $k, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label>';

		// Date: what the range applies to, a preset, and (for a month or custom range) its dates.
		echo '<details class="hvacb-bl-panel hvacb-bl-date"><summary>' . esc_html( self::date_summary( $f ) ) . '</summary><div class="hvacb-bl-panel-body"><span class="hvacb-bl-sec">' . esc_html__( 'Date', 'hvacb' ) . '</span>';
		echo '<label><span>' . esc_html__( 'Date applies to', 'hvacb' ) . '</span><select name="dt">';
		foreach ( self::date_types() as $k => $label ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $f['date_type'], $k, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label><label><span>' . esc_html__( 'Range', 'hvacb' ) . '</span><select name="dp"><option value="">' . esc_html__( 'Any date', 'hvacb' ) . '</option>';
		foreach ( self::presets() as $k => $label ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $f['date_preset'], $k, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label>';
		echo '<label><span>' . esc_html__( 'Month', 'hvacb' ) . '</span><input type="month" name="dm" value="' . esc_attr( $f['date_month'] ) . '"></label>';
		echo '<label><span>' . esc_html__( 'From', 'hvacb' ) . '</span><input type="date" name="df" value="' . esc_attr( 'custom' === $f['date_preset'] ? $f['date_from'] : '' ) . '"></label>';
		echo '<label><span>' . esc_html__( 'To', 'hvacb' ) . '</span><input type="date" name="dto" value="' . esc_attr( 'custom' === $f['date_preset'] ? $f['date_to'] : '' ) . '"></label>';
		echo '<p class="description">' . esc_html__( 'Presets that look ahead are offered for appointment dates only.', 'hvacb' ) . '</p>';
		echo '<button type="submit" class="hvacb-bl-btn hvacb-bl-btn--primary hvacb-bl-btn--sm hvacb-bl-apply">' . esc_html__( 'Apply', 'hvacb' ) . '</button></div></details>';

		echo '<details class="hvacb-bl-panel hvacb-bl-morefilters"><summary>' . esc_html__( 'More filters', 'hvacb' ) . ( $more ? ' <span class="count">' . (int) $more . '</span>' : '' ) . '</summary><div class="hvacb-bl-panel-body"><span class="hvacb-bl-sec">' . esc_html__( 'More filters', 'hvacb' ) . '</span>';
		foreach ( $choices as $key => $def ) {
			if ( Scope::staff_id() && in_array( $key, array( 'as' ), true ) && ! Scope::shares_queue() ) { continue;
			}
			echo '<label><span>' . esc_html( $def[0] ) . '</span><select name="' . esc_attr( $key ) . '"><option value="">' . esc_html__( 'Any', 'hvacb' ) . '</option>';
			foreach ( $def[1] as $v => $label ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $f[ $key ], $v, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</select></label>';
		}
		echo '<label><span>' . esc_html( TerminologyRegistry::singular( 'service' ) ) . '</span><select name="svc"><option value="0">' . esc_html__( 'Any', 'hvacb' ) . '</option>';
		foreach ( BookingsRequest::query()->service_options() as $s ) { printf( '<option value="%d"%s>%s</option>', (int) $s['id'], selected( $f['svc'], (int) $s['id'], false ), esc_html( $s['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label>';
		echo '<label class="hvacb-bl-check"><input type="checkbox" name="od" value="1"' . checked( $f['overdue'], true, false ) . '> ' . esc_html__( 'Overdue (appointment time has passed)', 'hvacb' ) . '</label>';
		echo '<label class="hvacb-bl-check"><input type="checkbox" name="bal" value="1"' . checked( $f['balance'], true, false ) . '> ' . esc_html__( 'Has a balance due', 'hvacb' ) . '</label>';
		echo '<button type="submit" class="hvacb-bl-btn hvacb-bl-btn--primary hvacb-bl-btn--sm hvacb-bl-apply">' . esc_html__( 'Apply', 'hvacb' ) . '</button></div></details>';
		echo '</div>';
		echo '<div class="hvacb-bl-sheet-foot"><a class="hvacb-bl-btn hvacb-bl-reset" href="' . esc_url( $reset ) . '">' . esc_html__( 'Reset', 'hvacb' ) . '</a><button type="submit" class="hvacb-bl-btn hvacb-bl-btn--primary">' . esc_html__( 'Apply filters', 'hvacb' ) . '</button></div>';
		echo '</div></form>';
	}

	private static function date_summary( array $f ): string {
		if ( '' === $f['date_preset'] ) { return __( 'Any date', 'hvacb' );
		}
		return self::date_types()[ $f['date_type'] ] . ': ' . self::date_label( $f );
	}

	private static function date_label( array $f ): string {
		if ( 'custom' === $f['date_preset'] || 'month' === $f['date_preset'] ) {
			return $f['date_from'] === $f['date_to'] ? date_i18n( 'j M Y', strtotime( $f['date_from'] ) ) : date_i18n( 'j M Y', strtotime( $f['date_from'] ) ) . ' – ' . date_i18n( 'j M Y', strtotime( $f['date_to'] ) );
		}
		return self::presets()[ $f['date_preset'] ] ?? $f['date_preset'];
	}

	/** One removable chip per filter that is on, plus Clear all. */
	private static function chips( array $f, array $staff, string $view ) {
		$chips   = array();
		$choices = self::choices();
		if ( '' !== $f['search'] ) { $chips[] = array( sprintf( __( 'Search: %s', 'hvacb' ), $f['search'] ), array( 's' => '' ) );
		}
		if ( $f['staff_id'] && ! Scope::staff_id() ) {
			$name = '';
			foreach ( $staff as $s ) { if ( (int) $s['id'] === (int) $f['staff_id'] ) { $name = $s['name'];
			}
			}
			$chips[] = array( sprintf( '%s: %s', TerminologyRegistry::singular( 'staff' ), $name ? $name : '#' . $f['staff_id'] ), array( 'staff' => '' ) );
		}
		if ( '' !== $f['payment_state'] ) { $chips[] = array( sprintf( __( 'Payment: %s', 'hvacb' ), self::pays()[ $f['payment_state'] ] ?? $f['payment_state'] ), array( 'pay' => '' ) );
		}
		if ( '' !== $f['date_preset'] ) { $chips[] = array( self::date_summary( $f ), array( 'dp' => '', 'dt' => '', 'dm' => '', 'df' => '', 'dto' => '' ) );
		}
		foreach ( $choices as $key => $def ) {
			if ( '' !== $f[ $key ] ) { $chips[] = array( $def[0] . ': ' . ( $def[1][ $f[ $key ] ] ?? $f[ $key ] ), array( $key => '' ) );
			}
		}
		if ( $f['svc'] ) {
			$name = '';
			foreach ( BookingsRequest::query()->service_options() as $s ) { if ( (int) $s['id'] === (int) $f['svc'] ) { $name = $s['name'];
			}
			}
			$chips[] = array( TerminologyRegistry::singular( 'service' ) . ': ' . ( $name ? $name : '#' . $f['svc'] ), array( 'svc' => '' ) );
		}
		if ( $f['overdue'] ) { $chips[] = array( __( 'Overdue', 'hvacb' ), array( 'od' => '' ) );
		}
		if ( $f['balance'] ) { $chips[] = array( __( 'Balance due', 'hvacb' ), array( 'bal' => '' ) );
		}
		if ( ! $chips ) { return;
		}
		echo '<div class="hvacb-bl-chips">';
		foreach ( $chips as $c ) { echo '<a class="hvacb-bl-chip" href="' . esc_url( BookingsRequest::url( $c[1] ) ) . '" title="' . esc_attr__( 'Remove this filter', 'hvacb' ) . '">' . esc_html( $c[0] ) . ' <span aria-hidden="true">×</span></a>';
		}
		echo '<a class="hvacb-bl-clear" href="' . esc_url( Scope::list_url( 'all' === $view ? array() : array( 'view' => $view ) ) ) . '">' . esc_html__( 'Clear all', 'hvacb' ) . '</a></div>';
	}

	/** Money across every booking the filters match, not just this page. Neutral wording. */
	private static function totals( array $s ) {
		if ( ! $s['bookings'] ) { return;
		}
		$cur = $s['currency'];
		echo '<p class="hvacb-bl-totals">' . esc_html( sprintf( _n( '%s booking', '%s bookings', $s['bookings'], 'hvacb' ), number_format_i18n( $s['bookings'] ) ) )
			. ' · <span>' . esc_html__( 'Value', 'hvacb' ) . ' <strong>' . esc_html( Currency::format( $s['total_minor'], $cur ) ) . '</strong></span>'
			. ' · <span>' . esc_html__( 'Received', 'hvacb' ) . ' <strong>' . esc_html( Currency::format( $s['paid_minor'], $cur ) ) . '</strong></span>'
			. ' · <span>' . esc_html__( 'Due', 'hvacb' ) . ' <strong>' . esc_html( Currency::format( $s['due_minor'], $cur ) ) . '</strong></span>'
			. ( $s['excluded'] ? ' <span class="hvacb-bl-totals-note">' . esc_html( sprintf( _n( '%d cancelled, declined or estimate-only booking is not counted.', '%d cancelled, declined or estimate-only bookings are not counted.', $s['excluded'], 'hvacb' ), $s['excluded'] ) ) . '</span>' : '' )
			. '</p>';
	}

	private static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notices
		$error = isset( $_GET['hvacb_bl_error'] )
			? sanitize_text_field( wp_unslash( $_GET['hvacb_bl_error'] ) )
			: ( isset( $_GET['hvacb_error'] ) ? sanitize_text_field( wp_unslash( $_GET['hvacb_error'] ) ) : '' );
		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( rawurldecode( $error ) ) . '</p></div>';
		}
		if ( isset( $_GET['hvacb_bl_done'] ) ) {
			$n      = isset( $_GET['hvacb_bl_n'] ) ? absint( $_GET['hvacb_bl_n'] ) : 0;
			$failed = isset( $_GET['hvacb_bl_failed'] ) ? absint( $_GET['hvacb_bl_failed'] ) : 0;
			$msg    = sprintf( _n( '%d booking confirmed.', '%d bookings confirmed.', $n, 'hvacb' ), $n );
			if ( $failed ) { $msg .= ' ' . sprintf( _n( '%d could not be confirmed (not waiting for approval, or not available to you).', '%d could not be confirmed (not waiting for approval, or not available to you).', $failed, 'hvacb' ), $failed );
			}
			echo '<div class="notice notice-' . ( $n ? 'success' : 'warning' ) . ' inline is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		} elseif ( isset( $_GET['hvacb_done'] ) ) {
			$do = sanitize_key( wp_unslash( $_GET['hvacb_done'] ) );
			if ( isset( BookingActions::DONE[ $do ] ) ) {
				echo '<div class="notice notice-success inline is-dismissible"><p>' . esc_html( BookingActions::DONE[ $do ] ) . '</p></div>';
			}
		}
		// phpcs:enable
	}
}
