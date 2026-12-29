<?php
namespace HVACB\Integrations\BitCRM;

use HVACB\Booking\BookingRepository;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a booking's customer and deal to Bit CRM in the background, so a CRM
 * outage never blocks a booking. One booking at a time, claimed atomically,
 * retried with growing delays, then left as 'failed' for a person to see.
 */
final class CRMQueue {
	const HOOK = 'hvacb_crm_sync_booking';

	public static function register() {
		add_action( 'hvacb_booking_created', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_cancelled', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_rescheduled', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_completed', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_confirmed', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_started', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_no_show', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_enquiry', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_products_updated', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		// Assigning, changing or removing the staff member changes the deal's owner.
		add_action( 'hvacb_booking_staff_assigned', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_enquiry_ordered', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		foreach ( array( 'hvacb_quote_sent', 'hvacb_quote_approved', 'hvacb_quote_declined', 'hvacb_quote_changes_requested' ) as $event ) {
			add_action( $event, static function ( $booking_id ) { self::schedule( (int) $booking_id, 5 ); }, 10, 1 );
		}
		add_action( 'hvacb_payment_reported', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_payment_reviewed', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_manual_payment_recorded', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_booking_payment_plan_selected', array( __CLASS__, 'enqueue_booking' ), 10, 1 );
		add_action( 'hvacb_order_settled', function ( $s ) { self::schedule( (int) ( $s['booking_id'] ?? 0 ), 5 ); }, 30, 1 );
		add_action( 'hvacb_order_refunded', function ( $id ) { self::schedule( (int) $id, 5 ); }, 30, 1 );
		add_action( self::HOOK, array( __CLASS__, 'process' ), 10, 1 );
		// The read-only invoice copy on the deal. Guarded: a fault there must never take the site down.
		try {
			InvoiceMirror::register();
		} catch ( \Throwable $e ) {
			error_log( '[HVACB] Bit CRM invoice copy unavailable: ' . $e->getMessage() );
		}
	}

	public static function enqueue_booking( $booking ) {
		self::schedule( (int) ( is_array( $booking ) ? $booking['id'] : 0 ), 5 );
	}

	private static function schedule( int $id, int $delay ) {
		if ( $id > 0 && ! wp_next_scheduled( self::HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK, array( $id ) );
		}
	}

	public static function process( $id ) {
		// Nobody is signed in when this runs from the background: record the work as System Automation, not as user 0 ("Unknown").
		if ( class_exists( SystemActor::class ) ) {
			SystemActor::run( static function () use ( $id ) { self::process_as_actor( $id ); } );
			return;
		}
		self::process_as_actor( $id );
	}

	private static function process_as_actor( $id ) {
		global $wpdb;
		$id   = absint( $id );
		$repo = new BookingRepository();
		$b    = $repo->find( $id );
		if ( ! $b || ! empty( $b['is_test'] ) || 'failed' === $b['status'] ) { return;
		}
		if ( ! BitCRMGateway::available() ) { return self::retry( $repo, $b, 'bit_crm_unavailable' );
		}

		// Claim: only one worker may run a booking.
		$table = $wpdb->prefix . 'hvacb_bookings';
		$claimed = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET crm_sync_status = 'processing', updated_at = UTC_TIMESTAMP() WHERE id = %d AND (crm_sync_status <> 'processing' OR updated_at < (UTC_TIMESTAMP() - INTERVAL 10 MINUTE))", $id ) ); // a crashed worker's claim expires
		if ( 1 !== (int) $claimed ) { return;
		}

		try {
			$result = BitCRMService::sync( self::customer( $b ), self::booking( $b ), self::order( $repo, $b ) );
			if ( is_wp_error( $result ) ) { throw new \RuntimeException( $result->get_error_code() );
			}
			// Persist native IDs before optional CRM notes: a later retry must reuse
			// the existing deal, never create another because enrichment failed.
			if ( ! $repo->update( $id, array( 'crm_contact_id' => (int) $result['contact_id'], 'crm_deal_id' => (int) $result['deal_id'] ) ) ) {
				throw new \RuntimeException( 'crm_link_save_failed' );
			}
			CRMPostSync::enrich( $result['contact_id'], $result['deal_id'], self::view( $b ), empty( $b['crm_deal_id'] ) );
			$repo->update( $id, array( 'crm_contact_id' => $result['contact_id'], 'crm_deal_id' => $result['deal_id'], 'crm_sync_status' => 'success', 'crm_sync_attempts' => 0, 'crm_last_error' => null ) );
			\HVACB\Automation\WorkflowEvents::log( $b, 'crm_sync_success', 'Customer record updated',
				'Linked customer contact #' . (int) $result['contact_id'] . ' and deal #' . (int) $result['deal_id'] . '. Deal values refreshed; optional pipeline rules may update mapped stages.',
				(string) $result['deal_id'] . ':' . (string) ( $b['crm_sync_attempts'] ?? 0 ) );
			do_action( 'hvacb_crm_synced', $id, $result );
		} catch ( \Throwable $e ) {
			self::retry( $repo, $b, $e->getMessage() );
		}
	}

	private static function retry( BookingRepository $repo, array $b, string $error ) {
		$attempts = (int) $b['crm_sync_attempts'] + 1;
		$delay    = CrmRules::retry_delay( $attempts );
		$repo->update( (int) $b['id'], array(
			'crm_sync_status' => $delay ? 'pending' : 'failed', 'crm_sync_attempts' => $attempts, 'crm_last_error' => substr( $error, 0, 500 ),
		) );
		\HVACB\Automation\WorkflowEvents::log( $b, $delay ? 'crm_sync_retry' : 'crm_sync_failed',
			$delay ? 'Customer record update will retry' : 'Customer record update needs attention',
			'CRM sync failed (' . sanitize_text_field( $error ) . '). ' . ( $delay ? 'An automatic retry is scheduled.' : 'Review CRM connectivity and the linked contact/deal.' ),
			(string) $attempts );
		if ( $delay ) { self::schedule( (int) $b['id'], $delay );
		}
	}

	private static function customer( array $b ): array {
		$addr = json_decode( (string) $b['service_address'], true );
		// BitCRMGateway accepts line_1 and zip (not address/postal_code).
		// The booking snapshot remains unchanged; only an EMPTY contact address
		// block is ever populated from the customer's own entries.
		$a    = 'customer' === (string) ( $b['service_location'] ?? '' ) && is_array( $addr ) ? array(
			'line_1' => $addr['address_line1'] ?? '', 'line_2' => $addr['address_line2'] ?? '',
			'city' => $addr['city'] ?? '', 'state' => $addr['state'] ?? '',
			'zip' => $addr['postal_code'] ?? '', 'country' => $addr['country'] ?? '',
		) : array();
		// Billing address: the customer's own billing entry, or the service
		// address when they chose "same as service". Never inferred otherwise.
		$bill_raw = json_decode( (string) ( $b['billing_address'] ?? '' ), true );
		$billing  = ! empty( $b['billing_same_as_service'] )
			? $a
			: ( is_array( $bill_raw ) ? BitCRMGateway::normalise_address( $bill_raw ) : array() );
		return array(
			'name' => $b['customer_name'], 'email' => $b['customer_email'], 'phone' => $b['customer_phone'], 'alt_phone' => $b['customer_alt_phone'],
			'verified' => (bool) $b['email_verified'], 'contact_id' => (int) $b['crm_contact_id'],
			'source' => 'walk_in' === $b['source'] ? BitCRMService::SOURCE_WALK_IN : BitCRMService::SOURCE_ONLINE,
			'is_new' => BitCRMService::is_new_customer( $b['id'], $b['customer_email'], $b['customer_phone'], (bool) $b['email_verified'] ),
			'address' => array_filter( $a, 'strlen' ),
			'billing_address' => array_filter( $billing, 'strlen' ),
		);
	}

	private static function booking( array $b ): array {
		return array( 'public_id' => $b['booking_id'], 'deal_id' => (int) $b['crm_deal_id'],
			'staff_user_id' => self::staff( $b )['user'], 'scheduled' => 'scheduled' === (string) $b['booking_mode'] );
	}

	private static function order( BookingRepository $repo, array $b ): array {
		$lines = $repo->items( $b['id'] );
		$total = (int) $b['total_minor'];
		if ( empty( $b['is_enquiry'] ) ) {
			// Once a FluentCart order exists it is the price: its lines, tax and total go to the deal,
			// so the deal and the invoice copy always agree with FluentCart. No order yet: the booking's own lines.
			try {
				$doc = InvoiceMirror::document( $b );
			} catch ( \Throwable $e ) {
				error_log( '[HVACB] Bit CRM could not read the FluentCart order for booking ' . (int) $b['id'] . ': ' . $e->getMessage() );
				$doc = null;
			}
			if ( $doc ) {
				$lines = $doc['lines'];
				$total = (int) $doc['total_minor'];
			}
		}
		if ( ! empty( $b['is_enquiry'] ) ) {
			$priced = false;
			$quote  = \HVACB\Booking\QuoteDrafts::for_booking( (int) $b['id'] );
			if ( $quote && in_array( (string) $quote['status'], array( 'sent', 'approved' ), true ) ) {
				$option = \HVACB\Booking\QuoteOptions::choice( $quote,
					'approved' === (string) $quote['status'] ? '' : 'basic' );
				if ( $option ) {
					$lines = (array) $option['lines'];
					$pricing = (array) $option['pricing'];
					$total = (int) ( $pricing['total_minor'] ?? $quote['subtotal_minor'] );
					$priced = true;
				}
			}
			// An open enquiry has no confirmed price yet: estimate lines are sent as 0 and the deal is
			// worth only its fixed-price lines, so the CRM never counts a guess as pipeline money.
			if ( ! $priced ) {
				$lines = CrmRules::mark_estimates( $lines );
				$total = CrmRules::fixed_total( $lines );
			}
		}
		return array( 'currency' => $b['currency'], 'decimals' => Currency::decimals( $b['currency'] ), 'total_minor' => $total, 'lines' => $lines );
	}

	private static function staff( array $b ): array {
		global $wpdb;
		$row = ( $b['staff_id'] && 'suggested' !== (string) ( $b['staff_source'] ?? '' ) ) ? $wpdb->get_row( $wpdb->prepare( "SELECT name, wordpress_user_id FROM {$wpdb->prefix}hvacb_staff WHERE id = %d", $b['staff_id'] ), ARRAY_A ) : null;
		return array( 'name' => $row['name'] ?? '', 'user' => (int) ( $row['wordpress_user_id'] ?? 0 ) );
	}

	private static function view( array $b ): array {
		$items = ( new BookingRepository() )->items( $b['id'] );
		$dec   = Currency::decimals( $b['currency'] );
		$addr  = json_decode( (string) $b['service_address'], true );
		return array(
			'public_id' => $b['booking_id'], 'customer_name' => $b['customer_name'], 'email' => $b['customer_email'],
			'phone' => $b['customer_phone'], 'type' => $b['booking_mode'], 'staff_name' => self::staff( $b )['name'],
			'when' => $b['appointment_date'] ? $b['appointment_date'] . ' ' . substr( (string) $b['appointment_start_time'], 0, 5 ) : '',
			'address' => is_array( $addr ) ? array(
				'line1' => $addr['address_line1'] ?? '', 'line2' => $addr['address_line2'] ?? '',
				'city' => $addr['city'] ?? '', 'state' => $addr['state'] ?? '',
				'postcode' => $addr['postal_code'] ?? '', 'country' => $addr['country'] ?? '',
			) : array(),
			'services' => implode( ', ', array_map( static function ( $i ) { return $i['product_name'] . ' × ' . $i['quantity']; }, $items ) ),
			'total' => Currency::symbol( $b['currency'] ) . number_format( (int) $b['total_minor'] / ( 10 ** $dec ), $dec ),
			'payment' => $b['payment_state'],
			'booking_status' => $b['status'],
			'confirmation' => $b['confirmation_status'],
			'fulfilment' => $b['fulfilment_status'],
			'payment_evidence' => $b['payment_evidence_status'] ?? 'none',
			'extra' => array_filter( array( ! empty( $b['is_enquiry'] ) ? 'Enquiry: final price to be confirmed, no order yet' : '', \HVACB\Plans\PlanCrm::booking_line( $b ) ), 'strlen' ),
		);
	}
}
