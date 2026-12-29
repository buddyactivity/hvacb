<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingRules;
use HVACB\Booking\CalendarLinks;
use HVACB\Booking\WhatsAppShare;
use HVACB\Core\TerminologyRegistry;
use HVACB\Loyalty\RewardLabels;
use HVACB\Storefront\Brand;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the customer emails about a booking. One log row per booking and message makes every send happen once,
 * however often an event repeats. Delivery is wp_mail; the filter `hvacb_booking_email` lets another sender
 * (for example a MailerPress automation) take over by returning false, and the action `hvacb_booking_event`
 * always announces ( $kind, $email, $payload ) for automations that listen. Test bookings, walk-ins without a
 * real address and failed bookings are never emailed.
 */
final class BookingMail {
	const OPTION = 'hvacb_booking_emails';
	const SWEEP  = 'hvacb_booking_reminders';

	public static function settings(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		$out = array();
		foreach ( BookingEmail::KINDS as $k ) {
			$out[ $k ] = isset( $s[ $k ] ) ? ( empty( $s[ $k ] ) ? 0 : 1 ) : ( in_array( $k, BookingEmail::OFF_BY_DEFAULT, true ) ? 0 : 1 );
		}
		return $out;
	}

	const TEXT_OPTION = 'hvacb_booking_email_text';

	/** The owner's own wording per message, '' where we use ours. */
	public static function texts(): array {
		$t = get_option( self::TEXT_OPTION, array() );
		return is_array( $t ) ? $t : array();
	}

	public static function save_texts( array $in ): void {
		$out = array();
		foreach ( BookingEmail::KINDS as $k ) {
			$v = trim( sanitize_textarea_field( (string) ( $in[ 'text_' . $k ] ?? '' ) ) );
			if ( '' !== $v ) {
				$out[ $k ] = mb_substr( $v, 0, 1500 );
			}
		}
		update_option( self::TEXT_OPTION, $out, false );
	}

	public static function save_settings( array $in ): void {
		$out = array();
		foreach ( BookingEmail::KINDS as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		update_option( self::OPTION, $out, false );
	}

	public static function register(): void {
		add_action( 'hvacb_booking_created', static function ( $b ) { self::on( $b, BookingEmail::kind_for_new( (array) $b ) ); }, 50, 1 );
		// Booking history: one entry per reward the booking received (free service, discount, points, plan cover).
		add_action( 'hvacb_booking_created', array( RewardLabels::class, 'log_applied' ), 20, 1 );
		add_action( 'hvacb_booking_confirmed', static function ( $b ) { self::on( $b, 'confirmed' ); }, 50, 1 );
		add_action( 'hvacb_booking_cancelled', static function ( $b ) { self::on( $b, 'declined' === ( $b['confirmation_status'] ?? '' ) ? 'declined' : 'cancelled' ); }, 50, 1 );
		add_action( 'hvacb_booking_rescheduled', static function ( $b ) { self::on( $b, 'rescheduled', (string) ( $b['starts_at_utc'] ?? '' ) ); }, 50, 1 );
		// Preserve existing individual points emails while the combined feature is OFF.
		// Once intentionally activated, only the digest bridge may queue reward email.
		if ( ! PointsDigestBridge::enabled() ) {
			add_action( 'hvacb_points_posted', static function ( $user_id, $points, $type, $booking_id ) {
				$word = \HVACB\Growth\RewardsService::point_label( (int) $points );
				self::on_id( (int) $booking_id, 'points_earned', $type, array( 'points_text' => (int) $points . ' ' . strtolower( $word ), 'balance_text' => (int) \HVACB\Loyalty\Services::ledger()->balance( (int) $user_id ) . ' ' . strtolower( \HVACB\Growth\RewardsService::point_label( 2 ) ) ) );
			}, 50, 4 );
		}
		add_action( 'hvacb_email_verified', array( __CLASS__, 'release_invoices' ), 30, 1 );
		add_action( 'hvacb_booking_no_show', static function ( $b ) { self::on( $b, 'no_show' ); }, 50, 1 );
		add_action( 'hvacb_booking_completed', static function ( $b ) { self::on( $b, 'completed' ); }, 50, 1 );
		add_action( 'hvacb_order_settled', static function ( $s ) { self::on_id( (int) ( $s['booking_id'] ?? 0 ), 'payment_received', '', array( 'paid_minor' => (int) ( $s['paid_minor'] ?? 0 ) ) ); }, 50, 1 );
		add_action( 'hvacb_order_refunded', static function ( $id, $refunded = 0 ) { self::on_id( (int) $id, 'refunded', (string) (int) $refunded, array( 'refunded_minor' => (int) $refunded ) ); }, 50, 2 );
		add_action( 'hvacb_payment_failed', static function ( $id, $order_id = 0 ) { self::on_id( (int) $id, 'payment_failed', (string) (int) $order_id ); }, 50, 2 );
		add_action( self::SWEEP, array( __CLASS__, 'sweep' ) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::SWEEP ) ) {
				wp_schedule_event( time() + 300, 'hourly', self::SWEEP );
			}
		} );
	}

	private static function on_id( int $id, string $kind, string $suffix = '', array $extra = array() ): void {
		$b = $id ? ( new BookingRepository() )->find( $id ) : null;
		if ( $b ) {
			self::on( $b, $kind, $suffix, $extra );
		}
	}

	private static function on( $b, string $kind, string $suffix = '', array $extra = array() ): void {
		if ( is_array( $b ) && ! empty( $b['id'] ) ) {
			self::send( $kind, $b, $suffix, $extra );
		}
	}

	/**
	 * Email the invoice, or park it until the customer confirms the address.
	 *
	 * @return string sent | held | skipped | failed
	 */
	public static function send_invoice( array $b, bool $again = false ): string {
		global $wpdb;
		$hold     = (bool) apply_filters( 'hvacb_invoice_requires_verified_email', true, $b );
		$verified = ! empty( $b['email_verified'] ) || \HVACB\Identity\EmailIdentity::is_verified( (string) $b['customer_email'] );
		$what     = InvoiceRules::decide( $b, $verified, $hold );
		if ( InvoiceRules::SKIP === $what || empty( self::settings()['invoice'] ) ) {
			return 'skipped';
		}
		if ( InvoiceRules::HOLD === $what ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}hvacb_notice_log (booking_id, kind, sent_at) VALUES (%d, 'invoice_held', %s)", (int) $b['id'], current_time( 'mysql', true ) ) );
			return 'held';
		}
		if ( self::send( 'invoice', $b, $again ? (string) time() : '' ) ) {
			return 'sent';
		}
		return ! $again && self::was_sent( (int) $b['id'], 'invoice' ) ? 'sent' : 'failed'; // already sent earlier, or the delivery failed
	}

	private static function was_sent( int $id, string $key ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}hvacb_notice_log WHERE booking_id = %d AND kind = %s", $id, $key ) );
	}

	/** Waiting for the customer to confirm their address? */
	public static function invoice_held( int $id ): bool {
		return self::was_sent( $id, 'invoice_held' );
	}

	/** The customer confirmed their address: every invoice that was waiting for it goes out now. */
	public static function release_invoices( $email ): void {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return;
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT l.booking_id FROM {$wpdb->prefix}hvacb_notice_log l JOIN {$wpdb->prefix}hvacb_bookings b ON b.id = l.booking_id WHERE l.kind = 'invoice_held' AND b.customer_email = %s LIMIT 50", $email
		) ) ?: array();
		$repo = new BookingRepository();
		foreach ( $ids as $id ) {
			$b = $repo->find( (int) $id );
			$wpdb->delete( $wpdb->prefix . 'hvacb_notice_log', array( 'booking_id' => (int) $id, 'kind' => 'invoice_held' ), array( '%d', '%s' ) );
			if ( $b ) {
				$b['email_verified'] = 1; // the address was just confirmed; the flag may not be re-read yet
				self::send_invoice( $b );
			}
		}
	}

	/** Hourly: the visits that are about to happen get their reminder. */
	public static function sweep(): int {
		global $wpdb;
		$now  = time();
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $wpdb->prefix . "hvacb_bookings WHERE status = 'success' AND confirmation_status = 'confirmed' AND fulfilment_status = 'not_started' AND is_enquiry = 0 AND is_test = 0 AND customer_email <> '' AND starts_at_utc IS NOT NULL AND starts_at_utc > %s AND starts_at_utc <= %s LIMIT 500",
			gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + 25 * HOUR_IN_SECONDS )
		), ARRAY_A ) ?: array();
		$n = 0;
		foreach ( $rows as $b ) {
			$starts  = strtotime( $b['starts_at_utc'] . ' UTC' );
			$created = strtotime( $b['created_at'] . ' UTC' );
			foreach ( array_keys( BookingEmail::WINDOWS ) as $kind ) {
				if ( BookingEmail::reminder_due( $kind, $starts, $created, $now ) && self::send( $kind, $b, (string) $starts ) ) {
					++$n;
				}
			}
		}
		return $n + self::sweep_payments( $now );
	}

	/** Unpaid balances on visits that are close or done: one reminder per amount owed. */
	private static function sweep_payments( int $now ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . $wpdb->prefix . "hvacb_bookings WHERE status = 'success' AND is_enquiry = 0 AND is_test = 0 AND customer_email <> '' AND payment_state IN ('unpaid','partial') AND total_minor > paid_minor AND (fulfilment_status = 'completed' OR (confirmation_status = 'confirmed' AND starts_at_utc > %s AND starts_at_utc <= %s)) ORDER BY id DESC LIMIT 200",
			gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + BookingEmail::DUE_AHEAD_HOURS * HOUR_IN_SECONDS )
		), ARRAY_A ) ?: array();
		$n = 0;
		foreach ( $rows as $b ) {
			if ( BookingEmail::payment_due( $b, $now ) && self::send( 'payment_due', $b, (string) BookingEmail::amount_due( $b ) ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** @return bool true when an email went out */
	public static function send( string $kind, array $b, string $suffix = '', array $extra = array() ): bool {
		global $wpdb;
		$email = strtolower( trim( (string) ( $b['customer_email'] ?? '' ) ) );
		if ( empty( self::settings()[ $kind ] ) || ! is_email( $email ) || BookingRules::is_sentinel( $email ) || ! empty( $b['is_test'] ) || 'failed' === ( $b['status'] ?? '' ) ) {
			return false;
		}
		if ( ! empty( $b['is_enquiry'] ) && ! in_array( $kind, array( 'enquiry_received', 'cancelled', 'declined' ), true ) ) {
			return false; // no order and no firm price yet
		}
		$log = $wpdb->prefix . 'hvacb_notice_log';
		$key = $kind . ( '' !== $suffix ? ':' . $suffix : '' );
		// Claim first: a repeated event, or two workers, can never send the same message twice.
		if ( ! $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$log} (booking_id, kind, sent_at) VALUES (%d, %s, %s)", (int) $b['id'], $key, current_time( 'mysql', true ) ) ) ) {
			return false;
		}
		$vars = self::vars( $b, $extra );
		$ics  = (string) ( $vars['ics'] ?? '' );
		unset( $vars['ics'] ); // the calendar file is an attachment, not a variable the automations need
		do_action( 'hvacb_booking_event', $kind, $email, $vars );
		$vars['custom'] = (string) ( self::texts()[ $kind ] ?? '' );
		// Added after the automation announcement above so the codes never reach another system. Off unless the owner enabled it.
		if ( 'completed' === $kind ) {
			$vars['sat'] = \HVACB\Reputation\Satisfaction::email_codes( $b );
		}
		$mail = BookingEmail::build( $kind, $vars );
		if ( $mail ) {
			$brand        = \HVACB\Marketing\CampaignBuilder::brand();
			$mail['html'] = TransactionalLayout::wrap( $brand, $mail['subject'], $mail['html'] );
		}
		$mail = $mail ? apply_filters( 'hvacb_booking_email', $mail, $kind, $b, $vars ) : null;
		if ( ! is_array( $mail ) ) {
			return false; // another sender took over
		}
		// An owner-approved design may replace the standard text; the codes must still reach the customer.
		if ( 'completed' === $kind && ! empty( $vars['sat'] ) && false === strpos( (string) $mail['html'], (string) $vars['sat']['ok'] ) ) {
			$block = BookingEmail::satisfaction_block( $vars['sat'] );
			$pos   = strripos( (string) $mail['html'], '</body>' );
			$mail['html'] = false === $pos ? (string) $mail['html'] . $block : substr( (string) $mail['html'], 0, $pos ) . $block . substr( (string) $mail['html'], $pos );
		}
		// A calendar file rides along on the two emails that carry a time to keep. Cleared right after sending.
		EmailRecordMerge::attach_ics( in_array( $kind, array( 'confirmed', 'rescheduled' ), true ) ? $ics : '' );
		$sent = wp_mail( $email, $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		EmailRecordMerge::attach_ics( '' );
		if ( $sent ) {
			\HVACB\Support\LastSent::mark( 'booking:' . $kind );
		} else {
			$wpdb->delete( $log, array( 'booking_id' => (int) $b['id'], 'kind' => $key ), array( '%d', '%s' ) ); // let the next run try again
			return false;
		}
		return true;
	}

	/** FluentCart's invoice or receipt number for the booking's order (G2: field name), or ''. */
	private static function invoice_number( int $booking_id ): string {
		$link = ( new BookingRepository() )->order_link( $booking_id );
		if ( ! $link || empty( $link['order_id'] ) || ! class_exists( '\FluentCart\App\Models\Order' ) ) {
			return '';
		}
		$o = \FluentCart\App\Models\Order::query()->find( (int) $link['order_id'] );
		return $o ? (string) ( $o->invoice_no ?? $o->receipt_number ?? '' ) : '';
	}

	/** Calendar link, calendar file and time range for a booking. @return array{calendar:string,ics:string,slot:string} */
	private static function calendar( array $b, string $services, string $where, string $business ): array {
		$out = array( 'calendar' => '', 'ics' => '', 'slot' => '' );
		if ( empty( $b['starts_at_utc'] ) ) {
			return $out;
		}
		$start = (int) strtotime( $b['starts_at_utc'] . ' UTC' );
		$real  = ! empty( $b['ends_at_utc'] ) ? (int) strtotime( $b['ends_at_utc'] . ' UTC' ) : 0;
		if ( $start <= 0 ) {
			return $out;
		}
		$end = $real > $start ? $real : $start + HOUR_IN_SECONDS;
		if ( $real > $start ) {
			$out['slot'] = wp_date( 'g:i a', $start ) . ' to ' . wp_date( 'g:i a', $real ); // shown only when the booking really has an end time
		}
		$title   = trim( $business . ( '' !== $services ? ': ' . $services : '' ) );
		$details = sprintf( 'Reference %s', (string) $b['booking_id'] );
		$out['calendar'] = CalendarLinks::google( $title, $start, $end, $where, $details, function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : '' );
		$out['ics']      = CalendarLinks::ics( 'hvacb-' . (int) $b['id'] . '@' . (string) wp_parse_url( home_url(), PHP_URL_HOST ), $title, $start, $end, $where, $details );
		return $out;
	}

	private static function vars( array $b, array $extra ): array {
		global $wpdb;
		$brand = Brand::get();
		$cur   = (string) $b['currency'];
		$items = ( new BookingRepository() )->items( (int) $b['id'] );
		$where = '';
		if ( 'customer' === $b['service_location'] ) {
			$a     = json_decode( (string) $b['service_address'], true );
			$where = is_array( $a ) ? implode( ', ', array_filter( array( $a['address_line1'] ?? '', $a['city'] ?? '', $a['postal_code'] ?? '' ) ) ) : '';
		} else {
			$where = $brand['address'];
		}
		$when = '';
		if ( ! empty( $b['starts_at_utc'] ) ) {
			$when = wp_date( 'D j M Y, g:i a', strtotime( $b['starts_at_utc'] . ' UTC' ) );
		}
		// A technician that is only suggested has not been confirmed by the owner: do not promise the customer a name yet.
		$staff = ( $b['staff_id'] && 'suggested' !== (string) ( $b['staff_source'] ?? '' ) ) ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . $wpdb->prefix . 'hvacb_staff WHERE id = %d', (int) $b['staff_id'] ) ) : '';
		$services = implode( ', ', array_map( static function ( $i ) { return $i['product_name'] . ( (int) $i['quantity'] > 1 ? ' × ' . (int) $i['quantity'] : '' ); }, $items ) );
		$unit     = \HVACB\Profiles\ProfileService::booking_label( (int) $b['id'] );
		if ( '' !== $unit ) {
			/* translators: %s: saved unit names, e.g. Bedroom AC */
			$services .= ' (' . sprintf( __( 'for %s', 'hvacb' ), $unit ) . ')';
		}
		$cal      = self::calendar( $b, $services, (string) $where, (string) $brand['name'] );
		$wa       = WhatsAppShare::enabled() ? WhatsAppShare::link( WhatsAppShare::number(), sprintf( 'Hi, about my booking %s', (string) $b['booking_id'] ) ) : '';
		return array(
			'name' => (string) $b['customer_name'], 'business' => $brand['name'], 'phone' => $brand['phone'], 'reference' => (string) $b['booking_id'],
			'services' => $services,
			'when' => $when, 'where' => $where, 'map' => 'customer' === $b['service_location'] ? '' : Brand::directions(), 'staff' => $staff,
			'slot' => $cal['slot'], 'calendar' => $cal['calendar'], 'ics' => $cal['ics'], 'whatsapp' => $wa,
			'total' => Currency::format( (int) $b['total_minor'], $cur ),
			'paid' => Currency::format( (int) ( $extra['paid_minor'] ?? $b['paid_minor'] ), $cur ),
			'payment_partial' => ! empty( $extra['payment_partial'] ),
			'refunded' => Currency::format( (int) ( $extra['refunded_minor'] ?? 0 ), $cur ),
			'points_text' => (string) ( $extra['points_text'] ?? '' ), 'balance_text' => (string) ( $extra['balance_text'] ?? '' ),
			'due' => Currency::format( BookingEmail::amount_due( $b ), $cur ), 'owes' => BookingEmail::amount_due( $b ) > 0,
			'tax' => (int) $b['tax_minor'] > 0 ? Currency::format( (int) $b['tax_minor'], $cur ) : '',
			'saved' => RewardLabels::saved_text( $b, $items ),
			'lines' => array_map( static function ( $i ) use ( $cur ) { return array( $i['product_name'] . ( (int) $i['quantity'] > 1 ? ' × ' . (int) $i['quantity'] : '' ), Currency::format( (int) $i['line_minor'], $cur ) ); }, $items ),
			'invoice_no' => self::invoice_number( (int) $b['id'] ),
			'invoice_link' => (string) apply_filters( 'hvacb_invoice_link', '', $b ),
			'link' => '', 'word' => strtolower( TerminologyRegistry::singular( 'booking' ) ),
		);
	}
}
