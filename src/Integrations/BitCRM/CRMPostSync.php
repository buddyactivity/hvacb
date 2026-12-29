<?php
namespace HVACB\Integrations\BitCRM;

use HVACB\Core\BusinessConfiguration;

defined( 'ABSPATH' ) || exit;

/**
 * Write a booking-specific contact/deal note at every sync and initialize
 * the deal description once. Deal owner and description stay under Bit CRM's
 * control. Stage moves are opt-in and restricted to owner-mapped native stages;
 * unrelated manual sales pipeline changes remain untouched.
 */
final class CRMPostSync {
	/** Add/update booking-specific CRM notes without changing salesperson fields. */
	public static function enrich( $contact_id, $deal_id, array $view, bool $new_deal = false ) {
		$contact_id = absint( $contact_id );
		$deal_id    = absint( $deal_id );
		if ( ! $contact_id || ! $deal_id ) {
			return;
		}
		$labels = array(
			'booking'  => BusinessConfiguration::label( 'booking', 'Booking' ),
			'customer' => BusinessConfiguration::label( 'customer', 'Customer' ),
			'staff'    => BusinessConfiguration::label( 'staff', 'Staff' ),
			'service'  => BusinessConfiguration::label( 'service', 'Service' ),
		);
		$s = get_option( BitCRMService::OPTION, array() );
		// Seed a readable description once. Staff-edited descriptions are preserved.
		if ( $new_deal ) { BitCRMGateway::update_deal( $deal_id, array( 'description' => NoteBuilder::description( $view ) ) );
		}
		if ( ! is_array( $s ) || ! isset( $s['notes_enabled'] ) || ! empty( $s['notes_enabled'] ) ) {
			$title = $labels['booking'] . ' ' . sanitize_text_field( $view['public_id'] );
			BitCRMGateway::ensure_note( $contact_id, BitCRMGateway::contact_module(), $title, NoteBuilder::note( $view, $labels, false ) );
			BitCRMGateway::ensure_note( $deal_id, BitCRMGateway::deal_module(), $title, NoteBuilder::note( $view, $labels, true ) );
		}

	}

	/**
	 * One note on the deal with the booking's own times: scheduled, actually started, actually finished.
	 * The booking stays the source. Written only when the text changes, so it adds no "updated" noise. Never throws.
	 *
	 * @param array|int $booking A booking row or its id.
	 */
	public static function sync_times( $booking ): void {
		try {
			$id = is_array( $booking ) ? (int) ( $booking['id'] ?? 0 ) : (int) $booking;
			if ( $id < 1 ) {
				return;
			}
			$b = ( new \HVACB\Booking\BookingRepository() )->find( $id );
			if ( ! is_array( $b ) || empty( $b['crm_deal_id'] ) || ! empty( $b['is_test'] ) ) {
				return;
			}
			$s = get_option( BitCRMService::OPTION, array() );
			if ( is_array( $s ) && isset( $s['notes_enabled'] ) && empty( $s['notes_enabled'] ) ) {
				return;
			}
			$fmt   = 'D, j M Y, g:i a';
			$lines = array();
			if ( ! empty( $b['appointment_date'] ) ) {
				$lines[] = '<strong>Scheduled:</strong> ' . esc_html( date_i18n( 'D, j M Y', strtotime( (string) $b['appointment_date'] ) ) . ', ' . substr( (string) $b['appointment_start_time'], 0, 5 ) . '–' . substr( (string) $b['appointment_end_time'], 0, 5 ) );
			}
			if ( ! empty( $b['started_at'] ) ) {
				$lines[] = '<strong>Started:</strong> ' . esc_html( get_date_from_gmt( (string) $b['started_at'], $fmt ) );
			}
			if ( ! empty( $b['completed_at'] ) ) {
				$lines[] = '<strong>Finished:</strong> ' . esc_html( get_date_from_gmt( (string) $b['completed_at'], $fmt ) );
			}
			if ( ! $lines ) {
				return;
			}
			BitCRMGateway::ensure_note( (int) $b['crm_deal_id'], BitCRMGateway::deal_module(), 'Service times ' . sanitize_text_field( (string) $b['booking_id'] ), '<p>' . implode( '<br>', $lines ) . '</p>' );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Set owner-configured stage only during deal creation, never during resync. */
	public static function initial_stage_for( bool $scheduled ): string {
		$s = get_option( BitCRMService::OPTION, array() );
		$key = $scheduled ? 'stage_scheduled' : 'stage_immediate';
		return sanitize_key( is_array( $s ) && ! empty( $s[ $key ] ) ? $s[ $key ] : 'initial_contact' );
	}

	/** Live active pipeline stages from native Bit CRM; no duplicate stage registry. */
	public static function stage_options(): array {
		if ( class_exists( '\BitApps\Crm\Services\DealStageService' ) ) {
			try {
				$stages = ( new \BitApps\Crm\Services\DealStageService() )->getStagesAsOptions( 'active' );
				$out = array();
				foreach ( (array) $stages as $row ) {
					if ( ! empty( $row['value'] ) ) {
						$key = sanitize_key( (string) $row['value'] );
						$out[ $key ] = sanitize_text_field( (string) ( $row['label'] ?? $key ) );
					}
				}
				if ( $out ) { return $out;
				}
			} catch ( \Throwable $e ) {
				// UI remains configurable if a version of Bit CRM changes its API.
			}
		}
		return array(
			'initial_contact' => __( 'Initial Contact', 'hvacb' ),
			'qualification' => __( 'Qualification', 'hvacb' ),
			'proposal' => __( 'Proposal', 'hvacb' ),
			'negotiation' => __( 'Negotiation', 'hvacb' ),
			'won' => __( 'Won', 'hvacb' ),
			'lost' => __( 'Lost', 'hvacb' ),
		);
	}

	public static function save_initial_stages( array $posted ): void {
		$current = get_option( BitCRMService::OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		$options = self::stage_options();
		foreach ( array( 'stage_immediate', 'stage_scheduled' ) as $key ) {
			if ( ! isset( $posted[ $key ] ) ) { continue;
			}
			$stage = sanitize_key( (string) $posted[ $key ] );
			if ( isset( $options[ $stage ] ) ) { $current[ $key ] = $stage;
			}
		}
		$mapped = 0;
		foreach ( array( 'stage_confirmed', 'stage_started', 'stage_payment_due', 'stage_closed', 'stage_cancelled' ) as $key ) {
			$stage = sanitize_key( (string) ( $posted[ $key ] ?? '' ) );
			$current[ $key ] = isset( $options[ $stage ] ) ? $stage : '';
			if ( '' !== $current[ $key ] ) { $mapped++;
			}
		}
		// Prerequisite gate: do not enable an apparently active pipeline with no
		// real Bit CRM stages to send booking milestones into.
		$current['crm_pipeline_enabled'] = ! empty( $posted['crm_pipeline_enabled'] ) && $mapped > 0 ? 1 : 0;
		update_option( BitCRMService::OPTION, $current, false );
	}

	/** Optional owner-selected native Bit CRM pipeline handoff. */
	public static function register(): void {
		foreach ( array(
			'hvacb_booking_confirmed', 'hvacb_booking_started', 'hvacb_booking_completed',
			'hvacb_booking_cancelled', 'hvacb_booking_no_show', 'hvacb_booking_financials_updated',
		) as $event ) {
			add_action( $event, array( __CLASS__, 'sync_lifecycle' ), 85, 1 );
		}
		add_action( 'hvacb_crm_synced', array( __CLASS__, 'after_crm_sync' ), 85, 1 );
		foreach ( array( 'hvacb_booking_started', 'hvacb_booking_completed' ) as $event ) {
			add_action( $event, array( __CLASS__, 'sync_times' ), 90, 1 );
		}
	}

	public static function after_crm_sync( $booking_id ): void {
		$b = ( new \HVACB\Booking\BookingRepository() )->find( (int) $booking_id );
		if ( $b ) { self::sync_times( $b ); self::sync_lifecycle( $b );
		}
	}

	/**
	 * Map verified booking facts to the owner's real Bit CRM stages.
	 * Does not fabricate a pipeline or change staff ownership. If a salesperson
	 * has moved the deal to an unrelated stage, automation leaves it alone.
	 */
	public static function sync_lifecycle( $booking ): void {
		if ( ! is_array( $booking ) || empty( $booking['crm_deal_id'] ) || ! empty( $booking['is_test'] ) ) { return;
		}
		$s = get_option( BitCRMService::OPTION, array() );
		if ( ! is_array( $s ) || empty( $s['crm_pipeline_enabled'] ) ) { return;
		}
		$key = self::stage_for_booking( $booking );
		$target = sanitize_key( (string) ( $s[ $key ] ?? '' ) );
		if ( ! $target || ! isset( self::stage_options()[ $target ] ) ) { return;
		}
		$deal_id = (int) $booking['crm_deal_id'];
		$stage = BitCRMGateway::deal_stage( $deal_id );
		if ( ! $stage || $stage === $target ) { return;
		}
		$owned_stages = array_filter( array_map( 'sanitize_key', array(
			$s['stage_immediate'] ?? 'initial_contact',
			$s['stage_scheduled'] ?? 'initial_contact',
			$s['stage_confirmed'] ?? '', $s['stage_started'] ?? '',
			$s['stage_payment_due'] ?? '', $s['stage_closed'] ?? '',
			$s['stage_cancelled'] ?? '',
		) ) );
		if ( ! in_array( $stage, $owned_stages, true ) ) { return; // Preserve unrelated manual pipeline moves.
		}
		if ( BitCRMGateway::update_deal( $deal_id, array( 'stage' => $target ) ) && $target === BitCRMGateway::deal_stage( $deal_id ) ) {
			\HVACB\Automation\WorkflowEvents::log(
				$booking, 'crm_pipeline_stage', 'Pipeline stages moved',
				'Owner-mapped pipeline stage updated from ' . $stage . ' to ' . $target . ' for deal #' . $deal_id . '.',
				$target . ':' . (string) ( $booking['updated_at'] ?? '' )
			);
		}
	}

	/** Choose collection status independently from actual service completion. */
	public static function stage_for_booking( array $b ): string {
		if ( in_array( (string) ( $b['status'] ?? '' ), array( 'cancelled', 'canceled' ), true ) ) {
			return 'stage_cancelled';
		}
		if ( 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) ) {
			$paid = (int) ( $b['paid_minor'] ?? 0 );
			$total = (int) ( $b['total_minor'] ?? 0 );
			$payment = (string) ( $b['payment_state'] ?? '' );
			// A refund needs separate financial review: never call it Won or
			// silently re-label it as a normal outstanding collection.
			if ( in_array( $payment, array( 'refunded', 'part_refunded' ), true ) ) { return '';
			}
			if ( $paid >= $total && 'paid' === $payment ) { return 'stage_closed';
			}
			return 'stage_payment_due';
		}
		if ( 'in_progress' === (string) ( $b['fulfilment_status'] ?? '' ) ) { return 'stage_started';
		}
		if ( 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) ) { return 'stage_confirmed';
		}
		return '';
	}

}
