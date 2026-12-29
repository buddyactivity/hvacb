<?php
namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Database side of the All Bookings list: rows, tab counts, totals line and filter options, all built from
 * the one validated filter array (BookingFilters) so the list, the tabs, the totals and the CSV export
 * always agree. Every value reaches SQL through a placeholder; columns and fragments are fixed here.
 *
 * $scope is the caller's permission and is applied last, so no filter or URL can widen it:
 *   array( 'staff_id' => int, 'shared' => bool )  staff_id 0 = owner or manager (sees everything);
 *   shared = a team member on the shared queue also sees bookings nobody has yet.
 */
final class BookingListQuery {

	private $table;
	private $items;
	private $quotes;
	private $links;
	private $today;
	private $utc_now;
	private $local_time;
	private $tz;

	/**
	 * @param string|null        $today      local Y-m-d (default: the site's today)
	 * @param \DateTimeZone|null $tz         business time zone (default: the site's)
	 * @param string|null        $utc_now    UTC 'Y-m-d H:i:s' (default: now)
	 * @param string|null        $local_time local 'H:i:s' (default: now)
	 */
	public function __construct( ?string $today = null, ?\DateTimeZone $tz = null, ?string $utc_now = null, ?string $local_time = null ) {
		global $wpdb;
		$this->table      = $wpdb->prefix . 'hvacb_bookings';
		$this->items      = $wpdb->prefix . 'hvacb_booking_items';
		$this->quotes     = $wpdb->prefix . 'hvacb_quotes';
		$this->links      = $wpdb->prefix . 'hvacb_order_links';
		$this->today      = $today ?? current_time( 'Y-m-d' );
		$this->tz         = $tz ?? wp_timezone();
		$this->utc_now    = $utc_now ?? current_time( 'mysql', true );
		$this->local_time = $local_time ?? current_time( 'H:i:s' );
	}

	/**
	 * @param array $f     validated filters (BookingFilters::sanitize)
	 * @param array $scope see class comment
	 * @param bool  $with_view false leaves the view out, for tab counts
	 * @return array{0:string,1:array} SQL condition (alias b) and its placeholder values
	 */
	public function conditions( array $f, array $scope, bool $with_view = true ): array {
		global $wpdb;
		list( $view_sql, $params ) = BookingViews::where( $with_view ? BookingViews::normalize( $f['view'] ?? 'all' ) : 'all', $this->today );
		$where = array( 'b.is_test = 0', $view_sql );

		$scoped = absint( $scope['staff_id'] ?? 0 );
		if ( $scoped ) {
			$where[]  = ! empty( $scope['shared'] )
				? "(b.staff_id = %d OR b.staff_id IS NULL OR b.staff_id = 0 OR b.staff_source = 'suggested')"
				: 'b.staff_id = %d';
			$params[] = $scoped;
		} elseif ( ! empty( $f['staff_id'] ) ) {
			$where[]  = 'b.staff_id = %d';
			$params[] = (int) $f['staff_id'];
		}

		switch ( $f['as'] ?? '' ) {
			case 'assigned':   $where[] = "(b.staff_id > 0 AND (b.staff_source IS NULL OR b.staff_source <> 'suggested'))"; break;
			case 'unassigned': $where[] = "(b.staff_id IS NULL OR b.staff_id = 0 OR b.staff_source = 'suggested')"; break;
			case 'suggested':  $where[] = "(b.staff_id > 0 AND b.staff_source = 'suggested')"; break;
		}

		if ( ! empty( $f['payment_state'] ) ) { $where[] = 'b.payment_state = %s'; $params[] = $f['payment_state'];
		}

		$status = array(
			'needs_approval' => "b.status = 'success' AND b.confirmation_status = 'requested'",
			'confirmed'      => "b.status = 'success' AND b.confirmation_status = 'confirmed' AND b.fulfilment_status = 'not_started'",
			'in_progress'    => "b.status = 'success' AND b.fulfilment_status = 'in_progress'",
			'completed'      => "b.status = 'success' AND b.fulfilment_status = 'completed'",
			'cancelled'      => "b.status = 'cancelled'",
			'declined'       => "b.confirmation_status = 'declined'",
			'no_show'        => "b.fulfilment_status = 'no_show'",
		);
		if ( ! empty( $f['st'] ) && isset( $status[ $f['st'] ] ) ) { $where[] = '(' . $status[ $f['st'] ] . ')';
		}

		switch ( $f['src'] ?? '' ) {
			case 'online':
			case 'phone':   $where[] = 'b.source = %s'; $params[] = $f['src']; break;
			case 'walk_in': $where[] = "(b.source = 'walk_in' AND (b.booking_mode IS NULL OR b.booking_mode <> 'scheduled'))"; break;
			case 'team':    $where[] = "(b.source = 'walk_in' AND b.booking_mode = 'scheduled')"; break;
		}
		if ( ! empty( $f['mode'] ) ) { $where[] = 'b.booking_mode = %s'; $params[] = $f['mode'];
		}
		if ( 'fixed' === ( $f['pr'] ?? '' ) ) { $where[] = 'b.is_enquiry = 0';
		}
		if ( 'enquiry' === ( $f['pr'] ?? '' ) ) { $where[] = 'b.is_enquiry = 1';
		}

		switch ( $f['q'] ?? '' ) {
			case 'draft':
			case 'approved':
			case 'ordered':
				$where[] = "EXISTS (SELECT 1 FROM {$this->quotes} q WHERE q.booking_id = b.id AND q.status = %s)"; $params[] = $f['q']; break;
			case 'sent':
				$where[] = "EXISTS (SELECT 1 FROM {$this->quotes} q WHERE q.booking_id = b.id AND q.status = 'sent' AND (q.token_expires_at IS NULL OR q.token_expires_at > %s))"; $params[] = $this->utc_now; break;
			case 'expired':
				$where[] = "EXISTS (SELECT 1 FROM {$this->quotes} q WHERE q.booking_id = b.id AND q.status = 'sent' AND q.token_expires_at IS NOT NULL AND q.token_expires_at <= %s)"; $params[] = $this->utc_now; break;
		}

		if ( ! empty( $f['ev'] ) ) { $where[] = 'b.payment_evidence_status = %s'; $params[] = $f['ev'];
		}
		if ( ! empty( $f['svc'] ) ) { $where[] = "EXISTS (SELECT 1 FROM {$this->items} i WHERE i.booking_id = b.id AND i.product_id = %d)"; $params[] = (int) $f['svc'];
		}
		if ( ! empty( $f['overdue'] ) ) {
			// The appointment's end time has passed and the work is not finished: a day that has gone by, or today past the end time.
			$where[] = "(b.status = 'success' AND b.is_enquiry = 0 AND b.fulfilment_status IN ('not_started','in_progress') AND b.confirmation_status <> 'declined' AND b.appointment_date IS NOT NULL AND (b.appointment_date < %s OR (b.appointment_date = %s AND b.appointment_end_time < %s)))";
			array_push( $params, $this->today, $this->today, $this->local_time );
		}
		if ( ! empty( $f['balance'] ) ) { $where[] = "(b.status = 'success' AND b.is_enquiry = 0 AND b.total_minor > b.paid_minor)";
		}

		if ( ! empty( $f['date_preset'] ) && ! empty( $f['date_from'] ) && ! empty( $f['date_to'] ) ) {
			if ( 'appt' === $f['date_type'] ) {
				$where[] = 'b.appointment_date BETWEEN %s AND %s';
				array_push( $params, $f['date_from'], $f['date_to'] );
			} else {
				$col     = 'created' === $f['date_type'] ? 'b.created_at' : 'b.completed_at';
				$where[] = "$col BETWEEN %s AND %s";
				list( $from, $to ) = BookingFilters::utc_bounds( $f['date_from'], $f['date_to'], $this->tz );
				array_push( $params, $from, $to );
			}
		}

		$search = trim( (string) ( $f['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$or     = array( 'b.booking_id LIKE %s', 'b.customer_name LIKE %s', 'b.customer_email LIKE %s', 'b.customer_phone LIKE %s', 'b.customer_alt_phone LIKE %s' );
			$bind   = array( $like, $like, $like, $like, $like );
			$or[]   = "EXISTS (SELECT 1 FROM {$this->items} si WHERE si.booking_id = b.id AND si.product_name LIKE %s)";
			$bind[] = $like;
			$digits = BookingFilters::digits( $search );
			if ( strlen( $digits ) >= 4 ) {
				$strip  = "REPLACE(REPLACE(REPLACE(REPLACE(%s, ' ', ''), '-', ''), '+', ''), '(', '')";
				$or[]   = sprintf( $strip, 'b.customer_phone' ) . ' LIKE %s';
				$or[]   = sprintf( $strip, 'b.customer_alt_phone' ) . ' LIKE %s';
				$bind[] = '%' . $wpdb->esc_like( $digits ) . '%';
				$bind[] = '%' . $wpdb->esc_like( $digits ) . '%';
			}
			if ( ctype_digit( $search ) ) {
				$or[]   = "EXISTS (SELECT 1 FROM {$this->links} sl WHERE sl.booking_id = b.id AND sl.order_id = %d)";
				$bind[] = (int) $search;
			}
			// The street address is searchable by owners and managers only: a team member must not be able to
			// probe the address of a booking they may not see in full.
			if ( ! $scoped ) {
				$or[]   = 'b.service_address LIKE %s';
				$bind[] = $like;
			}
			$where[] = '(' . implode( ' OR ', $or ) . ')';
			$params  = array_merge( $params, $bind );
		}
		return array( implode( ' AND ', $where ), $params );
	}

	/** One page of rows and the number of bookings matching across all pages. */
	public function rows( array $f, array $scope, int $page, int $per_page ): array {
		global $wpdb;
		list( $where, $params ) = $this->conditions( $f, $scope );
		$total  = (int) $wpdb->get_var( $this->prepare( "SELECT COUNT(*) FROM {$this->table} b WHERE $where", $params ) );
		$limit  = max( 1, min( 100, $per_page ) );
		$pages  = max( 1, (int) ceil( $total / $limit ) );
		$page   = min( max( 1, $page ), $pages ); // a page past the end shows the last page
		$offset = ( $page - 1 ) * $limit;
		$order  = BookingViews::order( (string) ( $f['orderby'] ?? 'created' ), (string) ( $f['order'] ?? 'desc' ) );
		$rows   = $wpdb->get_results( $this->prepare( "SELECT b.* FROM {$this->table} b WHERE $where ORDER BY $order LIMIT %d OFFSET %d", array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A );
		return array( 'rows' => $rows ?: array(), 'total' => $total, 'page' => $page, 'pages' => $pages );
	}

	/**
	 * The number on every view tab in one query, under the same filters and scope as the list. The view
	 * itself is left out of the base so each tab counts what it would show.
	 *
	 * @return array<string,int>
	 */
	public function counts( array $f, array $scope ): array {
		global $wpdb;
		list( $where, $params ) = $this->conditions( $f, $scope, false );
		$cols = array();
		$bind = array();
		foreach ( array_keys( BookingViews::labels() ) as $view ) {
			list( $sql, $vp ) = BookingViews::where( $view, $this->today );
			$cols[] = "COALESCE(SUM(CASE WHEN ($sql) THEN 1 ELSE 0 END), 0) AS v_$view";
			$bind   = array_merge( $bind, $vp );
		}
		$row = $wpdb->get_row( $this->prepare( 'SELECT ' . implode( ', ', $cols ) . " FROM {$this->table} b WHERE $where", array_merge( $bind, $params ) ), ARRAY_A ) ?: array();
		$out = array();
		foreach ( array_keys( BookingViews::labels() ) as $view ) {
			$out[ $view ] = (int) ( $row[ 'v_' . $view ] ?? 0 );
		}
		return $out;
	}

	/**
	 * Money line under the list, over every booking the filters match (not just the visible page). Cancelled,
	 * declined and estimate-only bookings are not part of the money; the count says how many were left out.
	 * Minor units; the caller formats them.
	 *
	 * @return array{bookings:int,counted:int,excluded:int,total_minor:int,paid_minor:int,due_minor:int,currency:string,other_currency:int}
	 */
	public function summary( array $f, array $scope ): array {
		global $wpdb;
		list( $where, $params ) = $this->conditions( $f, $scope );
		$live = "b.status = 'success' AND b.is_enquiry = 0 AND b.confirmation_status <> 'declined'";
		// One row per currency: amounts in different currencies are never added together. The money line shows
		// the currency with the most counted bookings; the others are named in the note.
		$rows = $wpdb->get_results( $this->prepare(
			"SELECT b.currency AS currency, COUNT(*) AS bookings,
				COALESCE(SUM(CASE WHEN $live THEN 1 ELSE 0 END), 0) AS counted,
				COALESCE(SUM(CASE WHEN $live THEN b.total_minor ELSE 0 END), 0) AS total_minor,
				COALESCE(SUM(CASE WHEN $live THEN b.paid_minor ELSE 0 END), 0) AS paid_minor,
				COALESCE(SUM(CASE WHEN $live THEN GREATEST(b.total_minor - b.paid_minor, 0) ELSE 0 END), 0) AS due_minor
			 FROM {$this->table} b WHERE $where GROUP BY b.currency", $params ), ARRAY_A ) ?: array();
		$bookings = 0;
		$counted  = 0;
		$main     = array( 'currency' => '', 'counted' => -1, 'total_minor' => 0, 'paid_minor' => 0, 'due_minor' => 0 );
		foreach ( $rows as $r ) {
			$bookings += (int) $r['bookings'];
			$counted  += (int) $r['counted'];
			if ( (int) $r['counted'] > $main['counted'] || ( (int) $r['counted'] === $main['counted'] && (int) $r['total_minor'] > $main['total_minor'] ) ) { $main = $r;
				$main['counted'] = (int) $r['counted'];
			}
		}
		return array(
			'bookings'    => $bookings,
			'counted'     => $counted,
			'excluded'    => $bookings - $counted,
			'total_minor' => (int) $main['total_minor'],
			'paid_minor'  => (int) $main['paid_minor'],
			'due_minor'   => (int) $main['due_minor'],
			'currency'    => (string) $main['currency'],
			'other_currency' => max( 0, $counted - max( 0, (int) $main['counted'] ) ),
		);
	}

	/** Services that appear on any booking, for the Service filter. @return array<int,array{id:int,name:string}> */
	public function service_options(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT product_id AS id, MAX(product_name) AS name FROM {$this->items} GROUP BY product_id ORDER BY name", ARRAY_A ) ?: array();
		return array_map( static function ( $r ) { return array( 'id' => (int) $r['id'], 'name' => (string) $r['name'] );
		}, $rows );
	}

	private function prepare( string $sql, array $params ): string {
		global $wpdb;
		return $params ? $wpdb->prepare( $sql, $params ) : $sql;
	}
}
