<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingListData;
use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingRowActions;
use HVACB\Booking\BookingStatus;
use HVACB\Booking\NextStep;
use HVACB\Commerce\CompletionPayment;
use HVACB\Core\TerminologyRegistry;
use HVACB\Support\Currency;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/** The All Bookings list. Markup only: filters and queries live in BookingsRequest and BookingListQuery. */
final class BookingsTable extends \WP_List_Table {

	/** @var array booking id => line rows for the page being shown */
	private $items_by_booking = array();
	/** @var array booking id => quote row (status, token_expires_at) */
	private $quotes = array();
	/** @var array booking id => latest primary order link */
	private $links = array();
	/** @var array booking id => native order status, fetched in one query */
	private $native_status = array();
	/** @var array staff id => name */
	private $staff_names = array();
	/** @var int matching bookings across all pages */
	private $total = 0;
	/** @var int page actually shown (a page past the end shows the last one) */
	private $page = 1;
	/** @var array row-action context shared by every row */
	private $ctx = array();
	/** @var string local today / local time, for the Overdue, Today and Tomorrow pills */
	private $today = '';
	private $now   = '';

	public function __construct() {
		parent::__construct( array( 'singular' => 'booking', 'plural' => 'bookings', 'ajax' => false ) );
	}

	public function get_columns() {
		$cols = array(
			'cb'       => '<input type="checkbox" />',
			'booking'  => __( 'Booking', 'hvacb' ),
			'customer' => TerminologyRegistry::singular( 'customer' ),
			'services' => TerminologyRegistry::plural( 'service' ),
			'when'     => __( 'Appointment', 'hvacb' ),
			'team'     => __( 'Team', 'hvacb' ),
			'status'   => __( 'Status & next step', 'hvacb' ),
			'payment'  => __( 'Payment', 'hvacb' ),
			'total'    => __( 'Total', 'hvacb' ),
		);
		// A team member only sees their own bookings, so the column is no use to them. In the shared queue it
		// is what tells them which bookings are still free to take.
		if ( Scope::staff_id() && ! Scope::shares_queue() ) { unset( $cols['team'] );
		}
		return $cols;
	}

	protected function get_sortable_columns() {
		return array(
			'booking'  => array( 'created', true ),
			'customer' => array( 'customer', false ),
			'when'     => array( 'when', false ),
			'payment'  => array( 'balance', true ),
			'total'    => array( 'total', true ),
		);
	}

	protected function get_table_classes() {
		return array( 'widefat', 'fixed', 'table-view-list', 'hvacb-bookings-table' );
	}

	public function total(): int {
		return $this->total;
	}

	public function prepare_items() {
		$f     = BookingsRequest::filters();
		$scope = BookingsRequest::scope();
		$repo  = new BookingRepository();
		$res   = BookingsRequest::query()->rows( $f, $scope, $this->get_pagenum(), (int) $f['per_page'] );
		$ids   = array_column( $res['rows'], 'id' );

		$this->items            = $res['rows'];
		$this->total            = (int) $res['total'];
		$this->page             = (int) $res['page'];
		$this->items_by_booking = $repo->items_for( $ids );
		$this->quotes           = BookingListData::quotes_for( $ids );
		$this->links            = BookingListData::order_links_for( $ids );
		$this->today            = current_time( 'Y-m-d' );
		$this->now              = current_time( 'H:i:s' );
		foreach ( $repo->staff_filter_options() as $s ) { $this->staff_names[ (int) $s['id'] ] = (string) $s['name'];
		}
		$this->ctx = array(
			'manager'  => 0 === Scope::staff_id(),
			'shared'   => Scope::shares_queue(),
			'payments' => current_user_can( 'hvacb_manage_payments' ) && 0 === Scope::staff_id(),
			'today'    => $this->today,
		);

		$this->native_status = array();
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( $ids ) {
			global $wpdb;
			$in   = implode( ',', $ids );
			$rows = $wpdb->get_results(
				"SELECT l.booking_id, o.status FROM {$wpdb->prefix}hvacb_order_links l
				 INNER JOIN {$wpdb->prefix}fct_orders o ON o.id=l.order_id
				 WHERE l.role='primary' AND l.booking_id IN ($in)", ARRAY_A
			);
			foreach ( (array) $rows as $row ) { $this->native_status[ (int) $row['booking_id'] ] = (string) $row['status'];
			}
		}
		add_action( 'admin_footer', array( __CLASS__, 'print_assign_form' ) );
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'booking' );
		$this->set_pagination_args( array( 'total_items' => $this->total, 'per_page' => (int) $f['per_page'] ) );
	}

	public function no_items() {
		echo '<div class="hvacb-empty"><strong>' . esc_html__( 'No bookings match.', 'hvacb' ) . '</strong><br>'
			. esc_html__( 'Try another view, or clear your search and filters.', 'hvacb' ) . '</div>';
	}

	/** Table only: the page supplies the tabs, search and filters; the footer below carries the pagination. */
	public function display() {
		echo '<div class="hvacb-bl-scroll"><table class="wp-list-table ' . esc_attr( implode( ' ', $this->get_table_classes() ) ) . '">';
		echo '<thead><tr>';
		$this->print_column_headers();
		echo '</tr></thead><tbody id="the-list">';
		$this->display_rows_or_placeholder();
		echo '</tbody></table></div>';
		$this->footer();
	}

	/** Full-width footer: range, page buttons and rows per page. */
	private function footer() {
		$per   = (int) BookingsRequest::filters()['per_page'];
		$pages = max( 1, (int) ceil( $this->total / $per ) );
		$page  = $this->page;
		$from  = $this->total ? ( $page - 1 ) * $per + 1 : 0;
		$to    = min( $this->total, $page * $per );

		echo '<div class="hvacb-bl-foot">';
		echo '<span class="hvacb-bl-range">' . ( $this->total
			? esc_html( sprintf( _n( 'Showing %1$s–%2$s of %3$s booking', 'Showing %1$s–%2$s of %3$s bookings', $this->total, 'hvacb' ), number_format_i18n( $from ), number_format_i18n( $to ), number_format_i18n( $this->total ) ) )
			: esc_html__( 'No bookings', 'hvacb' ) ) . '</span>';

		echo '<nav class="hvacb-bl-pages" aria-label="' . esc_attr__( 'Pagination', 'hvacb' ) . '">';
		echo $this->page_link( 1, '«', __( 'First page', 'hvacb' ), $page <= 1 ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in page_link
		echo $this->page_link( $page - 1, '‹', __( 'Previous page', 'hvacb' ), $page <= 1 ); // phpcs:ignore WordPress.Security.EscapeOutput
		$last = 0;
		for ( $p = 1; $p <= $pages; $p++ ) {
			if ( $pages > 7 && 1 !== $p && $pages !== $p && abs( $p - $page ) > 1 ) { continue;
			}
			if ( $last && $p - $last > 1 ) { echo '<span class="hvacb-bl-gap" aria-hidden="true">…</span>';
			}
			echo $this->page_link( $p, (string) $p, sprintf( __( 'Page %d', 'hvacb' ), $p ), false, $p === $page ); // phpcs:ignore WordPress.Security.EscapeOutput
			$last = $p;
		}
		echo $this->page_link( $page + 1, '›', __( 'Next page', 'hvacb' ), $page >= $pages ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $this->page_link( $pages, '»', __( 'Last page', 'hvacb' ), $page >= $pages ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</nav>';

		echo '<label class="hvacb-bl-per"><span>' . esc_html__( 'Rows per page', 'hvacb' ) . '</span>'
			. '<select name="per_page" form="hvacb-filters-form" data-autosubmit="1">';
		foreach ( \HVACB\Booking\BookingFilters::PER_PAGE_CHOICES as $n ) { printf( '<option value="%1$d"%2$s>%1$d</option>', $n, selected( $per, $n, false ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</select></label>';
		echo '</div>';
	}

	private function page_link( int $page, string $text, string $label, bool $disabled, bool $current = false ): string {
		$class = 'hvacb-bl-page' . ( $current ? ' is-current' : '' ) . ( $disabled ? ' is-disabled' : '' );
		if ( $disabled ) { return '<span class="' . esc_attr( $class ) . '" aria-hidden="true">' . esc_html( $text ) . '</span>';
		}
		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( BookingsRequest::url( array( 'paged' => $page > 1 ? $page : null ) ) ) . '" aria-label="' . esc_attr( $label ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $text ) . '</a>';
	}

	/** The whole row opens the booking (the script ignores clicks on links, buttons and boxes). */
	public function single_row( $item ) {
		echo '<tr data-href="' . esc_url( Scope::detail_url( (int) $item['id'] ) ) . '">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	protected function column_cb( $b ) {
		return '<input type="checkbox" name="ids[]" value="' . (int) $b['id'] . '" aria-label="' . esc_attr( sprintf( __( 'Select %s', 'hvacb' ), $b['booking_id'] ) ) . '" />';
	}

	// ---------------------------------------------------------------- Booking

	protected function column_booking( $b ) {
		$url  = Scope::detail_url( (int) $b['id'] );
		$src  = '';
		if ( 'walk_in' === (string) $b['source'] ) {
			$src = 'scheduled' === (string) ( $b['booking_mode'] ?? '' ) ? __( 'Entered by team', 'hvacb' ) : TerminologyRegistry::verb( 'walk_in' );
		} elseif ( 'phone' === (string) $b['source'] ) {
			$src = __( 'By phone', 'hvacb' );
		}
		return '<a class="hvacb-cell-main hvacb-bl-id" href="' . esc_url( $url ) . '">' . esc_html( $b['booking_id'] ) . '</a>'
			. '<span class="hvacb-cell-sub hvacb-bl-created">' . esc_html( get_date_from_gmt( $b['created_at'], 'j M Y, g:i A' ) ) . '</span>'
			. ( '' !== $src ? '<span class="hvacb-cell-sub">' . esc_html( $src ) . '</span>' : '' );
	}

	// ---------------------------------------------------------------- Customer

	protected function column_customer( $b ) {
		$name  = trim( (string) $b['customer_name'] );
		$email = (string) $b['customer_email'];
		$html  = '<span class="hvacb-bl-name" title="' . esc_attr( $name . ( '' !== $email ? ' · ' . $email : '' ) ) . '">' . esc_html( $name ) . '</span>';
		$phone = trim( (string) $b['customer_phone'] );
		$mine  = $this->can_see_address( $b );
		$full  = $this->address_parts( $b, true );
		if ( '' !== $phone ) {
			$digits = preg_replace( '/\D+/', '', $phone );
			$html  .= '<span class="hvacb-bl-phone">';
			if ( strlen( $digits ) >= 6 ) {
				// The number itself is the call button (a wide, easy target on a phone); message and directions sit beside it.
				$html .= '<a class="hvacb-bl-call" href="' . esc_url( 'tel:' . ( 0 === strpos( $phone, '+' ) ? '+' : '' ) . $digits ) . '" title="' . esc_attr__( 'Call', 'hvacb' ) . '" aria-label="' . esc_attr( sprintf( __( 'Call %s', 'hvacb' ), $phone ) ) . '"><span class="hvacb-bl-call-ico">' . self::icon( 'phone' ) . '</span><span class="hvacb-bl-phone-no">' . esc_html( $phone ) . '</span></a>';
				$extra = '';
				if ( 0 === strpos( $phone, '+' ) && strlen( $digits ) >= 9 ) {
					$extra .= '<a href="' . esc_url( 'https://wa.me/' . $digits ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__( 'WhatsApp', 'hvacb' ) . '" aria-label="' . esc_attr__( 'WhatsApp', 'hvacb' ) . '">' . self::icon( 'chat' ) . '</a>';
				}
				if ( $mine && $full ) {
					// Directions use the full address, never the shortened one.
					$extra .= '<a href="' . esc_url( 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( implode( ', ', $full ) ) ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__( 'Directions', 'hvacb' ) . '" aria-label="' . esc_attr__( 'Directions', 'hvacb' ) . '">' . self::icon( 'pin' ) . '</a>';
				}
				$html .= '' !== $extra ? '<span class="hvacb-bl-contact">' . $extra . '</span>' : '';
			} else {
				$html .= '<span class="hvacb-bl-phone-no">' . esc_html( $phone ) . '</span>';
			}
			$html .= '</span>';
		}
		$alt = trim( (string) ( $b['customer_alt_phone'] ?? '' ) );
		if ( '' !== $alt ) {
			$html .= '<span class="hvacb-cell-sub">' . esc_html( sprintf( __( 'Alt: %s', 'hvacb' ), $alt ) ) . '</span>';
		}
		return $html . $this->address_block( $b, $mine );
	}

	/** Owners and managers see every address; a team member only on a booking that is theirs. */
	private function can_see_address( array $b ): bool {
		$staff = Scope::staff_id();
		return ! $staff || ( (int) $b['staff_id'] === (int) $staff && 'suggested' !== (string) ( $b['staff_source'] ?? '' ) );
	}

	/** @return string[] the address pieces: all of them, or only the area (city, postal code) */
	private function address_parts( array $b, bool $full ): array {
		if ( 'customer' !== (string) ( $b['service_location'] ?? '' ) || '' === trim( (string) ( $b['service_address'] ?? '' ) ) ) { return array();
		}
		$a = json_decode( (string) $b['service_address'], true );
		if ( ! is_array( $a ) ) { return array();
		}
		$out = array();
		foreach ( $full ? array( 'address_line1', 'address_line2', 'city', 'postal_code' ) : array( 'city', 'postal_code' ) as $k ) {
			$v = trim( (string) ( $a[ $k ] ?? '' ) );
			if ( '' !== $v ) { $out[] = $v;
			}
		}
		return $out;
	}

	/**
	 * Address line 1 and line 2 each on one line; the full address (city, postal code) on hover. Anyone who
	 * may not see the full address sees the area only, and no directions.
	 */
	private function address_block( array $b, bool $full ): string {
		$parts = $this->address_parts( $b, $full );
		if ( ! $parts ) { return '';
		}
		if ( ! $full ) {
			$line = implode( ' ', $parts );
			return '<span class="hvacb-bl-addrbox"><span class="hvacb-bl-addr" title="' . esc_attr( $line ) . '">' . esc_html( $line ) . '</span></span>'
				. '<span class="hvacb-bl-addr-note">' . esc_html__( 'Full address shows once the booking is yours', 'hvacb' ) . '</span>';
		}
		$a    = json_decode( (string) $b['service_address'], true );
		$l1   = trim( (string) ( $a['address_line1'] ?? '' ) );
		$l2   = trim( (string) ( $a['address_line2'] ?? '' ) );
		$html = '';
		$tip  = esc_attr( implode( ', ', $parts ) );
		if ( '' !== $l1 ) { $html .= '<span class="hvacb-bl-addr" title="' . $tip . '">' . esc_html( $l1 ) . '</span>';
		}
		if ( '' !== $l2 ) { $html .= '<span class="hvacb-bl-addr" title="' . $tip . '">' . esc_html( $l2 ) . '</span>';
		}
		if ( '' === $l1 && '' === $l2 ) { $html .= '<span class="hvacb-bl-addr" title="' . $tip . '">' . esc_html( implode( ' ', array_slice( $parts, 0, 2 ) ) ) . '</span>';
		}
		return '<span class="hvacb-bl-addrbox">' . $html . '</span>';
	}

	// ---------------------------------------------------------------- Services

	protected function column_services( $b ) {
		$lines = $this->items_by_booking[ (int) $b['id'] ] ?? array();
		if ( ! $lines ) { return '—';
		}
		$all = array();
		foreach ( $lines as $l ) { $all[] = $l['product_name'] . ( (int) $l['quantity'] > 1 ? ' × ' . (int) $l['quantity'] : '' );
		}
		$first = $all[0];
		$html  = '<span class="hvacb-bl-svc" title="' . esc_attr( implode( "\n", $all ) ) . '">' . esc_html( $first ) . '</span>';
		if ( count( $all ) > 1 ) {
			$html .= '<details class="hvacb-bl-pop-wrap hvacb-bl-items"><summary class="hvacb-bl-morelink"><span class="hvacb-bl-more-d">' . esc_html( sprintf( __( '+%d more', 'hvacb' ), count( $all ) - 1 ) ) . '</span><span class="hvacb-bl-more-m hvacb-bl-more-show">' . esc_html( sprintf( __( 'Show all %d items', 'hvacb' ), count( $all ) ) ) . '</span><span class="hvacb-bl-more-m hvacb-bl-more-hide">' . esc_html__( 'Hide items', 'hvacb' ) . '</span></summary>'
				. '<div class="hvacb-bl-pop" role="dialog"><strong>' . esc_html( sprintf( __( '%1$s on %2$s', 'hvacb' ), TerminologyRegistry::plural( 'service' ), $b['booking_id'] ) ) . '</strong><ul>';
			foreach ( $all as $line ) { $html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul></div></details>';
		}
		return $html;
	}

	// ---------------------------------------------------------------- Appointment

	protected function column_when( $b ) {
		if ( empty( $b['appointment_date'] ) ) {
			return '<span class="hvacb-cell-main">' . esc_html( 'immediate' === (string) ( $b['booking_mode'] ?? '' ) ? __( 'Immediate', 'hvacb' ) : __( 'Not scheduled', 'hvacb' ) ) . '</span>';
		}
		$date = (string) $b['appointment_date'];
		$day  = date_i18n( 'j M Y, D', strtotime( $date ) );
		$from = $this->time12( (string) $b['appointment_start_time'] );
		$to   = $this->time12( (string) $b['appointment_end_time'] );
		$html = '<span class="hvacb-cell-main hvacb-bl-day">' . esc_html( $day ) . '</span>'
			. '<span class="hvacb-cell-sub hvacb-bl-time">' . esc_html( '' !== $from ? $from . ( '' !== $to ? ' – ' . $to : '' ) : '' ) . '</span>';
		$pill = $this->day_pill( $b );
		return $html . ( $pill ? '<span class="hvacb-bl-pill hvacb-bl-pill--' . esc_attr( $pill[1] ) . '">' . esc_html( $pill[0] ) . '</span>' : '' );
	}

	private function time12( string $t ): string {
		return '' === trim( $t ) ? '' : gmdate( 'h:i A', (int) strtotime( '1970-01-01 ' . $t ) );
	}

	/** @return array{0:string,1:string}|null label and tone */
	private function day_pill( array $b ): ?array {
		if ( 'success' !== (string) $b['status'] || 'declined' === (string) $b['confirmation_status'] || in_array( (string) ( $b['fulfilment_status'] ?? '' ), array( 'completed', 'no_show' ), true ) ) { return null;
		}
		$date = (string) $b['appointment_date'];
		$end  = (string) ( $b['appointment_end_time'] ?: $b['appointment_start_time'] );
		if ( $date < $this->today || ( $date === $this->today && '' !== $end && $end < $this->now ) ) {
			return array( __( 'Overdue', 'hvacb' ), 'late' );
		}
		if ( $date === $this->today ) { return array( __( 'Today', 'hvacb' ), 'today' );
		}
		if ( $date === gmdate( 'Y-m-d', strtotime( $this->today . ' +1 day' ) ) ) { return array( __( 'Tomorrow', 'hvacb' ), 'soon' );
		}
		return null;
	}

	// ---------------------------------------------------------------- Team

	protected function column_team( $b ) {
		$name = $b['staff_id'] ? ( $this->staff_names[ (int) $b['staff_id'] ] ?? '' ) : '';
		// A held (suggested) person is a slot hold, not an assignment: the booking is still unassigned until the owner confirms.
		if ( '' !== $name && 'suggested' === (string) ( $b['staff_source'] ?? '' ) ) {
			return '<span class="hvacb-cell-sub hvacb-bl-nowrap">' . esc_html__( 'Unassigned', 'hvacb' ) . '</span>'
				. '<span class="hvacb-cell-sub hvacb-bl-nowrap hvacb-bl-small" title="' . esc_attr( $name ) . '">' . esc_html( sprintf( __( 'Suggested: %s', 'hvacb' ), $name ) ) . '</span>';
		}
		return '' !== $name ? '<span class="hvacb-cell-main">' . esc_html( $name ) . '</span>' : '<span class="hvacb-cell-sub">' . esc_html__( 'Unassigned', 'hvacb' ) . '</span>';
	}

	// ---------------------------------------------------------------- Status and row actions

	protected function column_status( $b ) {
		$id    = (int) $b['id'];
		$quote = $this->quotes[ $id ] ?? null;
		$link  = $this->links[ $id ] ?? null;
		list( $label, $tone ) = BookingStatus::lifecycle( $b );
		if ( ! empty( $b['is_enquiry'] ) ) {
			$state = (string) ( $quote['status'] ?? '' );
			if ( 'sent' === $state && ! empty( $quote['token_expires_at'] ) && (string) $quote['token_expires_at'] <= current_time( 'mysql', true ) ) { $state = 'expired';
			}
			if ( $state ) {
				$label = 'Quote: ' . ucwords( str_replace( '_', ' ', $state ) );
				$tone  = 'approved' === $state ? 'success' : ( in_array( $state, array( 'attention', 'changes_requested', 'expired' ), true ) ? 'warning' : 'info' );
			} else {
				$label = __( 'Estimate needs pricing', 'hvacb' );
				$tone  = 'warning';
			}
		}
		$html = '<span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';

		$wait = $this->wait_text( $b );
		if ( '' !== $wait[0] ) { $html .= '<span class="hvacb-wait' . esc_attr( $wait[1] ) . '">' . esc_html( $wait[0] ) . '</span>';
		}
		if ( 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) && ! empty( $link['order_id'] ) && (int) $b['total_minor'] > 0 && (int) $b['total_minor'] <= (int) $b['paid_minor'] && 'processing' === (string) ( $this->native_status[ $id ] ?? '' ) ) {
			$html .= '<span class="hvacb-cell-sub">' . esc_html__( 'Paid · fulfilment to close', 'hvacb' ) . '</span>';
		}

		$acts = BookingRowActions::for_booking( $b, $quote, $link, $this->ctx );
		if ( ! $acts['primary'] && '' === $acts['sub'] && 'closed' !== NextStep::key( $b, $quote, $link ) ) {
			$hint = self::hint_label( NextStep::key( $b, $quote, $link ), $b );
			if ( '' !== $hint ) { $html .= '<span class="hvacb-cell-sub">' . esc_html( $hint ) . '</span>';
			}
		} elseif ( 'await_quote' === $acts['sub'] ) {
			$html .= '<span class="hvacb-cell-sub">' . esc_html__( 'Awaiting quotation response', 'hvacb' ) . '</span>';
		}
		return $html . $this->actions_html( $b, $acts );
	}

	/** @return array{0:string,1:string} text and extra class */
	private function wait_text( array $b ): array {
		if ( 'requested' !== (string) $b['confirmation_status'] || 'success' !== (string) $b['status'] ) { return array( '', '' );
		}
		$created = strtotime( (string) $b['created_at'] . ' UTC' );
		$secs    = $created ? max( 0, time() - $created ) : 0;
		if ( $secs >= 2 * DAY_IN_SECONDS ) {
			$d = (int) floor( $secs / DAY_IN_SECONDS );
			return array( sprintf( _n( 'Waiting %d day', 'Waiting %d days', $d, 'hvacb' ), $d ), $d >= 3 ? ' is-late' : '' );
		}
		if ( $secs >= HOUR_IN_SECONDS ) {
			$h = (int) floor( $secs / HOUR_IN_SECONDS );
			return array( sprintf( _n( 'Waiting %d hour', 'Waiting %d hours', $h, 'hvacb' ), $h ), '' );
		}
		return array( __( 'Just received', 'hvacb' ), ' is-new' );
	}

	private function action_label( string $key ): string {
		$staff = TerminologyRegistry::singular( 'staff' );
		$map   = array(
			'confirm' => __( 'Confirm', 'hvacb' ), 'assign' => sprintf( __( 'Assign %s', 'hvacb' ), strtolower( $staff ) ), 'begin' => __( 'Start', 'hvacb' ),
			'complete' => __( 'Complete', 'hvacb' ), 'take' => __( 'Take', 'hvacb' ), 'collect' => __( 'Collect', 'hvacb' ), 'review' => __( 'Review payment', 'hvacb' ),
			'prepare_quote' => __( 'Prepare quote', 'hvacb' ), 'create_order' => __( 'Create order', 'hvacb' ), 'recheck' => __( 'Recheck', 'hvacb' ),
			'change_staff' => sprintf( __( 'Change %s', 'hvacb' ), strtolower( $staff ) ), 'record_payment' => __( 'Record payment', 'hvacb' ),
			'reschedule' => __( 'Reschedule', 'hvacb' ), 'cancel' => __( 'Cancel booking', 'hvacb' ), 'decline' => __( 'Decline request', 'hvacb' ),
			'no_show' => __( 'Mark as no-show', 'hvacb' ),
		);
		return $map[ $key ] ?? ucfirst( str_replace( '_', ' ', $key ) );
	}

	private function confirm_text( string $key ): string {
		$map = array(
			'cancel'  => __( 'Cancel this booking? The customer will be told.', 'hvacb' ),
			'decline' => __( 'Decline this request? The customer will be told.', 'hvacb' ),
			'no_show' => __( 'Mark this booking as a no-show?', 'hvacb' ),
		);
		return $map[ $key ] ?? '';
	}

	/** Where a list action goes. Anything that needs more than one click opens the booking at the right section. */
	private function action_href( array $b, array $a ): string {
		$id = (int) $b['id'];
		if ( 'link' === $a['type'] || 'review' === $a['type'] ) {
			return Scope::detail_url( $id ) . ( 'review' === $a['type'] ? '#hvacb-payment-review' : (string) $a['anchor'] );
		}
		// Completing asks "was the payment collected?" when the owner chose that, so it needs the booking screen.
		if ( 'complete' === $a['do'] && 'ask' === CompletionPayment::mode() ) {
			return Scope::detail_url( $id ) . '#hvacb-work';
		}
		return add_query_arg( 'back', 'list', BookingActions::link( $id, (string) $a['do'] ) );
	}

	private function actions_html( array $b, array $acts ): string {
		$id   = (int) $b['id'];
		$html = '<span class="hvacb-bl-acts">';
		$p    = $acts['primary'];
		if ( $p ) {
			if ( 'assign' === $p['type'] ) {
				$html .= $this->assign_popover( $b, 'assign', true );
			} else {
				$html .= '<a class="hvacb-bl-btn hvacb-bl-btn--primary hvacb-bl-btn--sm" href="' . esc_url( $this->action_href( $b, $p ) ) . '">' . esc_html( $this->action_label( $p['key'] ) . ( 'collect' === $p['key'] && ! empty( $p['amount'] ) ? ' ' . Currency::format( (int) $p['amount'], (string) $b['currency'] ) : '' ) ) . '</a>';
			}
		}
		if ( ! $acts['menu'] ) {
			return $html . '</span>'; // nothing else to do here: the whole row already opens the booking
		}
		$html .= '<details class="hvacb-bl-pop-wrap hvacb-bl-menu-wrap"><summary class="hvacb-bl-dots" aria-label="' . esc_attr( sprintf( __( 'More actions for %s', 'hvacb' ), $b['booking_id'] ) ) . '">' . self::icon( 'dots' ) . '</summary><div class="hvacb-bl-pop hvacb-bl-pop--menu" role="menu">';
		foreach ( $acts['menu'] as $a ) {
			if ( 'assign' === $a['type'] ) {
				$html .= $this->assign_popover( $b, $a['key'], false );
				continue;
			}
			$confirm = $a['danger'] ? $this->confirm_text( $a['key'] ) : '';
			$href    = $this->action_href( $b, $a );
			$html   .= '<a role="menuitem" class="' . ( $a['danger'] ? 'is-danger' : '' ) . '" href="' . esc_url( $href ) . '"' . ( '' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $this->action_label( $a['key'] ) ) . '</a>';
		}
		return $html . '</div></details></span>';
	}

	/**
	 * Pick someone and save, using the same assign handler as the booking screen (managers and owners only).
	 * The list sits inside the bulk form and forms cannot be nested, so the field and button point at one
	 * stand-alone form (printed in the page footer); each button carries its own booking's nonce link.
	 */
	private function assign_popover( array $b, string $key, bool $primary ): string {
		$id   = (int) $b['id'];
		$open = '<summary class="' . ( $primary ? 'hvacb-bl-btn hvacb-bl-btn--primary hvacb-bl-btn--sm' : 'hvacb-bl-menu-link' ) . '">' . esc_html( $this->action_label( $key ) ) . '</summary>';
		$html = '<details class="hvacb-bl-pop-wrap hvacb-bl-assign">' . $open . '<div class="hvacb-bl-pop">'
			. '<strong>' . esc_html( $this->action_label( 'assign' ) ) . '</strong><select name="staff_id" form="hvacb-assign-form" required><option value="">' . esc_html__( 'Choose…', 'hvacb' ) . '</option>';
		foreach ( $this->staff_names as $sid => $name ) {
			$html .= '<option value="' . (int) $sid . '"' . selected( (int) $b['staff_id'], $sid, false ) . '>' . esc_html( $name ) . '</option>';
		}
		return $html . '</select><button type="submit" form="hvacb-assign-form" formaction="' . esc_url( add_query_arg( 'back', 'list', BookingActions::link( $id, 'assign' ) ) ) . '" class="hvacb-bl-btn hvacb-bl-btn--primary hvacb-bl-btn--sm">' . esc_html__( 'Save', 'hvacb' ) . '</button></div></details>';
	}

	/** The one stand-alone form the Assign buttons submit. Printed outside the bulk form. */
	public static function print_assign_form() {
		echo '<form id="hvacb-assign-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"></form>';
	}

	/** Short wording of a NextStep key; empty when there is nothing for the team to do. */
	private static function hint_label( string $key, array $b ): string {
		$map = array(
			'recheck'           => __( 'Recheck the order connection', 'hvacb' ),
			'verify_payment'    => __( 'Verify the reported payment', 'hvacb' ),
			'prepare_quote'     => __( 'Prepare the customer quotation', 'hvacb' ),
			'convert_quote'     => __( 'Convert the approved quotation', 'hvacb' ),
			'await_quote'       => __( 'Awaiting quotation response', 'hvacb' ),
			'review_request'    => __( 'Review the booking request', 'hvacb' ),
			'in_progress'       => __( 'Service in progress', 'hvacb' ),
			'remaining_payment' => __( 'Review the remaining payment', 'hvacb' ),
			'manage_work'       => __( 'Manage confirmed work', 'hvacb' ),
		);
		if ( 'manage_work' === $key && 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) ) { return '';
		}
		return $map[ $key ] ?? '';
	}

	// ---------------------------------------------------------------- Payment and total

	protected function column_payment( $b ) {
		list( $label, $tone ) = BookingStatus::payment( $b );
		$html = '<span class="hvacb-badge hvacb-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
		$cur  = (string) $b['currency'];
		$paid = (int) $b['paid_minor'];
		$due  = BookingStatus::balance_due( $b );
		$lines = '';
		if ( $paid > 0 ) {
			$lines .= '<span class="hvacb-cell-sub">' . esc_html( sprintf( __( '%s received', 'hvacb' ), Currency::format( $paid, $cur ) ) ) . '</span>';
		}
		if ( $due > 0 && ( $paid > 0 || in_array( (string) ( $b['fulfilment_status'] ?? '' ), array( 'completed', 'in_progress' ), true ) ) ) {
			$lines .= '<span class="hvacb-cell-sub hvacb-bl-due">' . esc_html( sprintf( __( '%s due', 'hvacb' ), Currency::format( $due, $cur ) ) ) . '</span>';
		}
		$html .= '' !== $lines ? '<span class="hvacb-bl-paylines">' . $lines . '</span>' : '';
		if ( $paid > 0 && (int) $b['total_minor'] > 0 ) {
			$pct   = max( 2, min( 100, (int) round( 100 * $paid / (int) $b['total_minor'] ) ) );
			$html .= '<span class="hvacb-bl-bar" aria-hidden="true"><span style="width:' . (int) $pct . '%"></span></span>';
		}
		return $html;
	}

	protected function column_total( $b ) {
		return '<span class="hvacb-money">' . esc_html( Currency::format( (int) $b['total_minor'], (string) $b['currency'] ) ) . '</span>'
			. ( ! empty( $b['is_enquiry'] ) ? '<span class="hvacb-cell-sub">' . esc_html__( 'Estimate', 'hvacb' ) . '</span>' : '' );
	}

	protected function column_default( $item, $column_name ) {
		return '';
	}

	private static function icon( string $name ): string {
		$paths = array(
			'phone' => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
			'chat'  => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>',
			'pin'   => '<polygon points="3 11 22 2 13 21 11 13 3 11"/>',
			'dots'  => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
		);
		return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( $paths[ $name ] ?? '' ) . '</svg>';
	}
}
