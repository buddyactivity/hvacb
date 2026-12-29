<?php
/**
 * One customer's loyalty statement: points posted in myCred, awards still waiting for a website account, and vouchers.
 * Read-only. Nothing here adds, removes or corrects points, vouchers or bookings.
 *
 * Rows come from three places and are merged into one timeline (newest first):
 *  - myCred's own log (posted points, the only source of truth for the balance);
 *  - HVACB award records that are still waiting (no website account yet, or held for a check);
 *  - HVACB voucher records (received, put on a booking, used, expired, not approved).
 * The points balance is shown against a row only when the customer's posted rows add up to the stored myCred balance.
 *
 * @package HVACB
 */

namespace HVACB\Loyalty;

use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class StatementService {

	const PER_PAGE = 25;

	/* ---------------------------------------------------------------- who */

	/** Staff with the loyalty permission see only their own customers; Owner, Manager and Administrator see all. */
	public static function limited_to_own(): bool {
		return ! current_user_can( 'manage_options' ) && ! current_user_can( 'hvacb_manage_settings' );
	}

	private static function scope_sql( string $alias = '' ): string {
		global $wpdb;
		if ( ! self::limited_to_own() ) {
			return '';
		}
		$uid = (int) get_current_user_id();
		$p   = '' === $alias ? '' : $alias . '.';
		return $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			" AND ({$p}owner_id = %d OR {$p}id IN (SELECT contact_id FROM {$wpdb->prefix}bit_crm_deals WHERE owner_id = %d AND is_trash = 0))",
			$uid,
			$uid
		);
	}

	/** May the signed-in person look at this contact's loyalty history? */
	public static function can_view( int $contact_id ): bool {
		if ( $contact_id < 1 || ! current_user_can( 'hvacb_manage_rewards' ) ) {
			return false;
		}
		return null !== self::contact( $contact_id );
	}

	/** @return array{id:int,name:string,email:string,phone:string}|null Null when missing or not visible to this person. */
	public static function contact( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT id, first_name, last_name, email, phone, mobile FROM {$wpdb->prefix}bit_crm_contacts WHERE id = %d AND is_trash = 0" . self::scope_sql(),
			$id
		), ARRAY_A );
		return $row ? self::shape_contact( $row ) : null;
	}

	private static function shape_contact( array $r ): array {
		$name = trim( (string) preg_replace( '/\x{200B}/u', '', trim( (string) $r['first_name'] . ' ' . (string) $r['last_name'] ) ) );
		$mail = sanitize_email( (string) $r['email'] );
		return array(
			'id'    => (int) $r['id'],
			'name'  => '' !== $name ? $name : ( '' !== $mail ? $mail : __( 'Unknown customer', 'hvacb' ) ),
			'email' => $mail,
			'phone' => (string) ( '' !== (string) $r['mobile'] ? $r['mobile'] : $r['phone'] ),
		);
	}

	/** @return array[] contacts matching a name, email or phone */
	public static function search( string $q ): array {
		global $wpdb;
		$q = trim( $q );
		if ( '' === $q ) {
			return array();
		}
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT id, first_name, last_name, email, phone, mobile FROM {$wpdb->prefix}bit_crm_contacts
			 WHERE is_trash = 0 AND (first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR phone LIKE %s OR mobile LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s)"
			. self::scope_sql() . ' ORDER BY id DESC LIMIT 15',
			$like,
			$like,
			$like,
			$like,
			$like,
			$like
		), ARRAY_A );
		return array_map( array( __CLASS__, 'shape_contact' ), (array) $rows );
	}

	/** Customers with the most recent loyalty activity, for the page's starting view. */
	public static function recent_customers( int $limit = 12 ): array {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT customer_id FROM {$wpdb->prefix}hvacb_growth_events WHERE customer_id > 0 GROUP BY customer_id ORDER BY MAX(id) DESC LIMIT 60" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out = array();
		foreach ( (array) $ids as $id ) {
			$c = self::contact( (int) $id );
			if ( $c ) {
				$out[] = $c;
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------- the data */

	private static function money( int $minor ): string {
		return Currency::show( $minor );
	}

	private static function points( int $n ): string {
		return number_format_i18n( abs( $n ) ) . ( 1 === abs( $n ) ? ' point' : ' points' );
	}

	private static function utc( string $mysql ): int {
		return '' === $mysql || '0000-00-00 00:00:00' === $mysql ? 0 : (int) strtotime( $mysql . ' UTC' );
	}

	/**
	 * Everything about one customer. Call can_view() first; this does not check who is asking.
	 *
	 * @return array{contact:array,user_id:int,balance:?int,reconciled:bool,summary:array,rows:array[]}|null
	 */
	public static function build( int $contact_id ): ?array {
		global $wpdb;
		$c = self::contact( $contact_id );
		if ( ! $c ) {
			return null;
		}
		$user_id = '' !== $c['email'] ? (int) email_exists( $c['email'] ) : 0;
		$pre     = $wpdb->prefix;
		$seq     = 0;
		$rows    = array();

		/* Vouchers first: the myCred "reward" rows need their labels. */
		$vouchers = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT * FROM {$pre}hvacb_growth_redemptions WHERE customer_id = %d ORDER BY id ASC",
			$contact_id
		), ARRAY_A );
		$reward_label = array();
		foreach ( $vouchers as $v ) {
			$reward_label[ (int) $v['id'] ] = (string) $v['reward_label'];
		}

		/* Posted points from myCred. */
		$log = array();
		if ( $user_id > 0 ) {
			$type = defined( 'MYCRED_DEFAULT_TYPE_KEY' ) ? MYCRED_DEFAULT_TYPE_KEY : 'mycred_default';
			$log  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				"SELECT id, ref, ref_id, creds, time, entry FROM {$pre}myCRED_log WHERE user_id = %d AND ctype = %s ORDER BY id ASC LIMIT 5000",
				$user_id,
				$type
			), ARRAY_A );
		}

		/* Work out which booking each log row belongs to. */
		$event_ids = array();
		foreach ( $log as $l ) {
			if ( in_array( $l['ref'], array( 'hvacb_booking_completed', 'hvacb_booking_milestone', 'hvacb_earn' ), true ) && (int) $l['ref_id'] > 0 ) {
				$event_ids[] = (int) $l['ref_id'];
			}
		}
		$event_source = array();
		if ( $event_ids ) {
			$in = implode( ',', array_map( 'intval', array_unique( $event_ids ) ) );
			foreach ( (array) $wpdb->get_results( "SELECT id, source_id FROM {$pre}hvacb_growth_events WHERE id IN ({$in})", ARRAY_A ) as $e ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$event_source[ (int) $e['id'] ] = (int) $e['source_id'];
			}
		}
		$booking_ids = array_values( $event_source );
		foreach ( $log as $l ) {
			if ( in_array( $l['ref'], array( 'hvacb_redeem', 'hvacb_redeem_cancel', 'hvacb_redeem_undo' ), true ) && (int) $l['ref_id'] > 0 ) {
				$booking_ids[] = (int) $l['ref_id'];
			}
		}
		foreach ( $vouchers as $v ) {
			if ( (int) $v['booking_id'] > 0 ) {
				$booking_ids[] = (int) $v['booking_id'];
			}
		}
		$waiting_events = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			"SELECT * FROM {$pre}hvacb_growth_events WHERE customer_id = %d AND status IN ('pending_user','pending_reward','credit_verify','held_refund_review') ORDER BY id ASC",
			$contact_id
		), ARRAY_A );
		foreach ( $waiting_events as $e ) {
			if ( (int) $e['source_id'] > 0 ) {
				$booking_ids[] = (int) $e['source_id'];
			}
		}
		$bookings    = array();
		$booking_ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_ids ) ) ) );
		if ( $booking_ids ) {
			$in = implode( ',', $booking_ids );
			foreach ( (array) $wpdb->get_results( "SELECT id, booking_id, created_at FROM {$pre}hvacb_bookings WHERE id IN ({$in})", ARRAY_A ) as $b ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$bookings[ (int) $b['id'] ] = $b;
			}
		}
		$ref_of = static function ( int $id ) use ( $bookings ): array {
			return isset( $bookings[ $id ] ) ? array( (string) $bookings[ $id ]['booking_id'], $id ) : array( '', 0 );
		};

		$posted_sum = 0;
		foreach ( $log as $l ) {
			$creds = (int) round( (float) $l['creds'] );
			$cl    = StatementClassifier::classify( (string) $l['ref'], $creds );
			$ref   = (string) $l['ref'];
			$bk    = array( '', 0 );
			if ( isset( $event_source[ (int) $l['ref_id'] ] ) && in_array( $ref, array( 'hvacb_booking_completed', 'hvacb_booking_milestone', 'hvacb_earn' ), true ) ) {
				$bk = $ref_of( $event_source[ (int) $l['ref_id'] ] );
			} elseif ( in_array( $ref, array( 'hvacb_redeem', 'hvacb_redeem_cancel', 'hvacb_redeem_undo' ), true ) ) {
				$bk = $ref_of( (int) $l['ref_id'] );
			} elseif ( 0 === strpos( $ref, 'hvacb_refund_order_' ) ) {
				$bk = array( 'Order #' . (int) substr( $ref, strlen( 'hvacb_refund_order_' ) ), 0 );
			} elseif ( in_array( $ref, array( 'hvacb_reward', 'hvacb_reward_undo' ), true ) && isset( $reward_label[ (int) $l['ref_id'] ] ) ) {
				$cl['label'] .= ': ' . $reward_label[ (int) $l['ref_id'] ];
			}
			$posted_sum += $creds;
			$rows[]      = array(
				'ts' => (int) $l['time'], 'seq' => ++$seq, 'kind' => $cl['kind'], 'view' => $cl['view'], 'status' => 'posted',
				'label' => $cl['label'], 'note' => StatementClassifier::OTHER === $cl['kind'] ? (string) $l['entry'] : '',
				'booking' => $bk[0], 'booking_id' => $bk[1], 'points' => $creds,
				'benefit' => ( $creds < 0 ? '−' : '+' ) . self::points( $creds ), 'tone' => $creds < 0 ? 'neg' : 'pos', 'running' => $posted_sum, 'balance' => null,
			);
		}

		/* Awards still waiting. */
		$status_note = array(
			'pending_user'       => $user_id > 0 ? __( 'Waiting to be added to the points balance', 'hvacb' ) : ( '' === $c['email'] ? __( 'No email on this contact, so it cannot be released yet', 'hvacb' ) : __( 'Waiting for the customer to have a website account', 'hvacb' ) ),
			'pending_reward'     => '' === $c['email'] ? __( 'Voucher due. No email on this contact, so it cannot be released yet', 'hvacb' ) : __( 'Voucher due, waiting for the customer\'s account', 'hvacb' ),
			'credit_verify'      => __( 'Being checked before it is added', 'hvacb' ),
			'held_refund_review' => __( 'On hold: the order was refunded or needs a check', 'hvacb' ),
		);
		$waiting_points = 0;
		foreach ( $waiting_events as $e ) {
			$data = json_decode( (string) $e['data'], true );
			$data = is_array( $data ) ? $data : array();
			$pts  = (int) $e['points'];
			$bk   = $ref_of( (int) $e['source_id'] );
			$lab  = ! empty( $data['label'] ) ? (string) $data['label'] : ucwords( str_replace( '_', ' ', (string) $e['event_type'] ) );
			$waiting_points += max( 0, $pts );
			$rows[] = array(
				'ts' => self::utc( (string) $e['created_at'] ), 'seq' => ++$seq, 'kind' => 'waiting', 'view' => 'waiting', 'status' => 'waiting',
				'label' => $lab, 'note' => $status_note[ $e['status'] ] ?? '', 'booking' => $bk[0], 'booking_id' => $bk[1], 'points' => null,
				'benefit' => $pts > 0 ? '+' . self::points( $pts ) . ' ' . __( 'waiting', 'hvacb' ) : __( 'Voucher waiting', 'hvacb' ), 'tone' => 'wait', 'running' => null, 'balance' => null,
			);
		}

		/* Vouchers. */
		$now  = time();
		$held = 0;
		foreach ( $vouchers as $v ) {
			$st   = (string) $v['status'];
			$data = json_decode( (string) $v['data'], true );
			$data = is_array( $data ) ? $data : array();
			$lab  = (string) $v['reward_label'];
			$cost = (int) $v['points_cost'];
			$terms = StatementClassifier::describe_reward( (string) $v['reward_type'], $data, array( __CLASS__, 'money' ) );
			$withdrawn = 'void' === $st && ! empty( $data['withdrawn'] ); // taken back by the business: the customer is told, not left to wonder.
			if ( 'void' === $st && ! $withdrawn ) {
				continue;
			}
			$created = self::utc( (string) $v['created_at'] );
			$bk      = $ref_of( (int) $v['booking_id'] );
			$applied = (int) ( $data['applied_minor'] ?? 0 );
			$saved   = $applied > 0 ? sprintf( /* translators: %s: amount */ __( 'Saved %s', 'hvacb' ), self::money( $applied ) ) : $terms;
			$expired = 'issued' === $st && StatementClassifier::expired( $data, $now );
			if ( 'issued' === $st && ! $expired ) {
				++$held;
			}
			$rows[] = array(
				'ts' => $created, 'seq' => ++$seq, 'kind' => 'pending' === $st ? 'waiting' : 'voucher_received', 'view' => 'pending' === $st ? 'waiting' : 'earned', 'status' => 'voucher',
				'label' => ( 'pending' === $st ? __( 'Reward requested: ', 'hvacb' ) : __( 'Voucher received: ', 'hvacb' ) ) . $lab,
				'note' => 'pending' === $st ? __( 'Waiting for your approval', 'hvacb' ) : ( $cost > 0 ? sprintf( /* translators: %s: points */ __( 'Cost %s', 'hvacb' ), self::points( $cost ) ) : '' ),
				'booking' => '', 'booking_id' => 0, 'points' => null, 'benefit' => $terms, 'tone' => 'pos', 'running' => null, 'balance' => null, 'redemption_id' => (int) $v['id'],
			);
			if ( 'applied' === $st ) {
				$ts     = isset( $bookings[ (int) $v['booking_id'] ] ) ? self::utc( (string) $bookings[ (int) $v['booking_id'] ]['created_at'] ) : self::utc( (string) $v['updated_at'] );
				$rows[] = array(
					'ts' => $ts, 'seq' => ++$seq, 'kind' => 'voucher_applied', 'view' => 'redeemed', 'status' => 'voucher',
					'label' => __( 'Voucher put on a booking: ', 'hvacb' ) . $lab, 'note' => __( 'Counts as used once the booking is settled', 'hvacb' ),
					'booking' => $bk[0], 'booking_id' => $bk[1], 'points' => null, 'benefit' => $saved, 'tone' => 'neg', 'running' => null, 'balance' => null,
				);
			} elseif ( 'used' === $st ) {
				$ts     = self::utc( (string) $v['redeemed_at'] ) ?: self::utc( (string) $v['updated_at'] );
				$rows[] = array(
					'ts' => $ts, 'seq' => ++$seq, 'kind' => 'voucher_used', 'view' => 'redeemed', 'status' => 'voucher',
					'label' => __( 'Voucher used: ', 'hvacb' ) . $lab, 'note' => '',
					'booking' => $bk[0], 'booking_id' => $bk[1], 'points' => null, 'benefit' => $saved, 'tone' => 'neg', 'running' => null, 'balance' => null,
				);
			} elseif ( in_array( $st, array( 'rejected', 'return_pending', 'return_verify' ), true ) ) {
				$rows[] = array(
					'ts' => self::utc( (string) $v['updated_at'] ), 'seq' => ++$seq, 'kind' => 'voucher_other', 'view' => 'adjusted', 'status' => 'voucher',
					'label' => __( 'Reward not approved: ', 'hvacb' ) . $lab, 'note' => 'rejected' === $st ? __( 'Points were returned', 'hvacb' ) : __( 'Points return is not finished yet', 'hvacb' ),
					'booking' => '', 'booking_id' => 0, 'points' => null, 'benefit' => $terms, 'tone' => 'neutral', 'running' => null, 'balance' => null,
				);
			} elseif ( $withdrawn ) {
				$rows[] = array(
					'ts' => self::utc( (string) ( $data['withdrawn']['at'] ?? $v['updated_at'] ) ), 'seq' => ++$seq, 'kind' => 'voucher_other', 'view' => 'adjusted', 'status' => 'voucher',
					'label' => __( 'Voucher withdrawn: ', 'hvacb' ) . $lab, 'note' => __( 'Withdrawn by the business', 'hvacb' ),
					'booking' => '', 'booking_id' => 0, 'points' => null, 'benefit' => $terms, 'tone' => 'neutral', 'running' => null, 'balance' => null,
				);
			} elseif ( $expired ) {
				$rows[] = array(
					'ts' => self::utc( (string) ( $data['expires_at'] ?? '' ) ), 'seq' => ++$seq, 'kind' => 'voucher_other', 'view' => 'adjusted', 'status' => 'voucher',
					'label' => __( 'Voucher expired: ', 'hvacb' ) . $lab, 'note' => '', 'booking' => '', 'booking_id' => 0, 'points' => null, 'benefit' => $terms, 'tone' => 'neutral', 'running' => null, 'balance' => null,
				);
			}
		}

		/* Balance and the honest check against it. */
		$balance = null;
		if ( $user_id > 0 && MyCredLedger::available() ) {
			$balance = ( new MyCredLedger() )->balance( $user_id );
		}
		$reconciled = null !== $balance && $balance === $posted_sum;
		foreach ( $rows as &$r ) {
			$r['balance'] = $reconciled && null !== ( $r['running'] ?? null ) ? (int) $r['running'] : null;
			unset( $r['running'] );
		}
		unset( $r );

		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['ts'] === $a['ts'] ? $b['seq'] <=> $a['seq'] : $b['ts'] <=> $a['ts'];
			}
		);

		$sum = array( 'earned' => 0, 'spent' => 0, 'returned' => 0, 'taken_back' => 0, 'other' => 0 );
		foreach ( $rows as $r ) {
			if ( 'posted' !== $r['status'] ) {
				continue;
			}
			$p = (int) $r['points'];
			if ( StatementClassifier::EARN === $r['kind'] ) {
				$sum['earned'] += $p;
			} elseif ( StatementClassifier::SPEND === $r['kind'] ) {
				$sum['spent'] += -$p;
			} elseif ( StatementClassifier::RETURNED === $r['kind'] ) {
				$sum['returned'] += $p;
			} elseif ( StatementClassifier::TAKEN === $r['kind'] ) {
				$sum['taken_back'] += -$p;
			} else {
				$sum['other'] += $p;
			}
		}
		$sum['waiting_points'] = $waiting_points;
		$sum['vouchers_held']  = $held;

		return array(
			'contact' => $c, 'user_id' => $user_id, 'balance' => $balance, 'reconciled' => $reconciled,
			'posted_sum' => $posted_sum, 'summary' => $sum, 'rows' => $rows,
		);
	}

	/* ------------------------------------------------------- filtering */

	/** Type filter choices: value => label. */
	public static function types(): array {
		return array(
			'earn'     => __( 'Points earned', 'hvacb' ),
			'spend'    => __( 'Points spent', 'hvacb' ),
			'returned' => __( 'Points returned', 'hvacb' ),
			'taken'    => __( 'Taken back or expired', 'hvacb' ),
			'voucher'  => __( 'Vouchers', 'hvacb' ),
			'waiting'  => __( 'Waiting', 'hvacb' ),
			'other'    => __( 'Other', 'hvacb' ),
		);
	}

	/**
	 * @param array[] $rows
	 * @param array   $f view (all|earned|redeemed|waiting), type, from, to (Y-m-d), q (booking text)
	 * @return array[]
	 */
	public static function filter( array $rows, array $f ): array {
		$view  = (string) ( $f['view'] ?? 'all' );
		$type  = (string) ( $f['type'] ?? '' );
		$q     = strtolower( trim( (string) ( $f['q'] ?? '' ) ) );
		$from  = self::day_start( (string) ( $f['from'] ?? '' ), false );
		$to    = self::day_start( (string) ( $f['to'] ?? '' ), true );
		$kinds = array(
			'earn'     => array( StatementClassifier::EARN ),
			'spend'    => array( StatementClassifier::SPEND ),
			'returned' => array( StatementClassifier::RETURNED ),
			'taken'    => array( StatementClassifier::TAKEN, 'voucher_other' ),
			'voucher'  => array( 'voucher_received', 'voucher_applied', 'voucher_used', 'voucher_other' ),
			'waiting'  => array( 'waiting' ),
			'other'    => array( StatementClassifier::OTHER ),
		);
		return array_values(
			array_filter(
				$rows,
				static function ( $r ) use ( $view, $type, $q, $from, $to, $kinds ) {
					if ( 'all' !== $view && $r['view'] !== $view ) {
						return false;
					}
					if ( '' !== $type && isset( $kinds[ $type ] ) && ! in_array( $r['kind'], $kinds[ $type ], true ) ) {
						return false;
					}
					if ( '' !== $q && false === strpos( strtolower( (string) $r['booking'] ), $q ) ) {
						return false;
					}
					if ( $from && $r['ts'] < $from ) {
						return false;
					}
					if ( $to && $r['ts'] > $to ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	private static function day_start( string $ymd, bool $end ): int {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return 0;
		}
		try {
			$d = new \DateTimeImmutable( $ymd . ( $end ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );
			return $d->getTimestamp();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/* ------------------------------------------------------ for display */

	/** Plain strings for one row, ready to print (the caller escapes) and to send as JSON. */
	public static function present( array $r ): array {
		$url = '';
		if ( ! empty( $r['booking_id'] ) && current_user_can( 'hvacb_manage_bookings' ) ) {
			$url = \HVACB\Admin\Bookings\Scope::detail_url( (int) $r['booking_id'] );
		}
		return array(
			'date'    => $r['ts'] ? wp_date( 'j M Y', (int) $r['ts'] ) : '',
			'time'    => $r['ts'] ? wp_date( 'g:i a', (int) $r['ts'] ) : '',
			'label'   => (string) $r['label'],
			'note'    => (string) $r['note'],
			'booking' => (string) $r['booking'],
			'url'     => $url,
			'benefit' => (string) $r['benefit'],
			'tone'    => (string) $r['tone'],
			'kind'    => (string) $r['kind'],
			'balance' => null === $r['balance'] ? '' : number_format_i18n( (int) $r['balance'] ),
		);
	}

	/** Summary numbers as text. */
	public static function summary_text( array $stmt ): array {
		$s = $stmt['summary'];
		return array(
			'balance'     => null === $stmt['balance'] ? '' : number_format_i18n( (int) $stmt['balance'] ),
			'has_account' => $stmt['user_id'] > 0,
			'earned'      => number_format_i18n( $s['earned'] ),
			'spent'       => number_format_i18n( $s['spent'] ),
			'adjusted'    => number_format_i18n( $s['taken_back'] ),
			'waiting'     => number_format_i18n( $s['waiting_points'] ),
			'vouchers'    => number_format_i18n( $s['vouchers_held'] ),
			'reconciled'  => (bool) $stmt['reconciled'],
		);
	}
}
