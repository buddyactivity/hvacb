<?php
namespace HVACB\Plans;

use HVACB\Core\TerminologyRegistry;
use HVACB\Integrations\BitCRM\BitCRMGateway;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one pinned note on the customer's Bit CRM contact listing the plans they hold, and tags
 * plan members. Runs in the background (never during a booking), and does nothing when Bit CRM is
 * missing or the contact does not exist yet; it runs again once the booking has synced.
 */
final class PlanCrm {
	const HOOK = 'hvacb_plan_crm_sync';

	public static function register(): void {
		foreach ( array( 'hvacb_plan_granted', 'hvacb_plan_renewal_granted', 'hvacb_plan_used', 'hvacb_plan_reversed', 'hvacb_plan_expired', 'hvacb_plan_withdrawn' ) as $h ) {
			add_action( $h, array( __CLASS__, 'on_change' ), 30, 1 );
		}
		add_action( 'hvacb_crm_synced', array( __CLASS__, 'on_booking_synced' ), 20, 1 );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 1 );
	}

	public static function on_change( $entitlement_id ): void {
		$e = EntitlementStore::find( (int) $entitlement_id );
		if ( $e && '' !== $e['customer_email'] ) {
			self::schedule( $e['customer_email'] );
		}
	}

	/** The contact now exists: write the note for anyone who bought a plan with this booking. */
	public static function on_booking_synced( $booking_id ): void {
		global $wpdb;
		$email = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT customer_email FROM ' . $wpdb->prefix . 'hvacb_entitlements WHERE source_booking_id = %d LIMIT 1', (int) $booking_id ) );
		if ( '' !== $email ) {
			self::schedule( $email );
		}
	}

	private static function schedule( string $email ): void {
		if ( PlanService::enabled() && ! wp_next_scheduled( self::HOOK, array( $email ) ) ) {
			wp_schedule_single_event( time() + 20, self::HOOK, array( $email ) );
		}
	}

	public static function run( $email ): void {
		$email = strtolower( (string) $email );
		if ( ! PlanService::enabled() || ! is_email( $email ) || ! BitCRMGateway::available() ) {
			return;
		}
		$contact = BitCRMGateway::find_contact_id_by_column( 'email', $email );
		if ( ! $contact ) {
			return;
		}
		$rows = array();
		$live = false;
		foreach ( PlanService::customer_views( $email ) as $v ) {
			if ( 'cancelled' === $v['live'] ) {
				continue;
			}
			$live = $live || $v['usable'];
			if ( ! $v['usable'] && 'pending_start' !== $v['live'] ) {
				continue; // the note lists what the customer can still use
			}
			$next   = \HVACB\Plans\VisitRules::is_scheduled( $v['rules']['visits'] ?? array() ) ? \HVACB\Plans\VisitService::next_for( (int) $v['id'] ) : null;
			$rows[] = array( 'next' => $next ? $next['due'] : '', 'next_overdue' => $next ? $next['overdue'] : false, 'name' => (string) ( $v['rules']['name'] ?? '' ), 'left' => $v['balance'], 'granted' => $v['granted_units'], 'unit' => PlanService::unit_word( $v, $v['balance'] ), 'ends' => $v['expires_on'] ? wp_date( 'j M Y', strtotime( $v['expires_on'] . ' 12:00:00' ) ) : '', 'status' => $v['live'] );
		}
		BitCRMGateway::ensure_note( $contact, BitCRMGateway::contact_module(), TerminologyRegistry::plural( 'plan' ), PlanNotes::contact_note( $rows, TerminologyRegistry::plural( 'plan' ) ) );
		if ( $live && TerminologyRegistry::tag_enabled( 'tag_plan_member' ) ) {
			BitCRMGateway::attach_contact_tags( $contact, array( TerminologyRegistry::tag_label( 'tag_plan_member' ) ) );
		}
	}

	/** One line for the booking's CRM note, or '' when no plan was used. */
	public static function booking_line( array $booking ): string {
		if ( empty( $booking['entitlement_id'] ) || (int) $booking['entitlement_units'] < 1 ) {
			return '';
		}
		$e = EntitlementStore::find( (int) $booking['entitlement_id'] );
		if ( ! $e ) {
			return '';
		}
		$n = (int) $booking['entitlement_units'];
		return PlanNotes::booking_line( (string) ( $e['rules']['name'] ?? '' ), $n, '' !== (string) ( $e['rules']['unit_label'] ?? '' ) ? $e['rules']['unit_label'] : TerminologyRegistry::label( 'plan_unit', $n ), \HVACB\Support\Currency::format( (int) $booking['plan_discount_minor'], $booking['currency'] ) );
	}
}
