<?php
namespace HVACB\Integrations\BitCRM;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\TerminologyRegistry;
use HVACB\Support\PhoneNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one booking's customer and deal into Bit CRM. HVACB is the only
 * writer; Bit CRM is a downstream view, so contact details are additive: an
 * address, phone or owner already on a contact is never overwritten.
 * The deal is different: it mirrors the order amount and product lines on each
 * booking sync. Owner and optionally mapped pipeline stages use separate rules.
 * Invoices and payments are native FluentCart; the invoice shown on the deal is
 * a read-only copy (see InvoiceMirror).
 */
final class BitCRMService {
	const SOURCE_ONLINE  = 'online';
	const SOURCE_WALK_IN = 'walk_in';
	const OPTION         = 'hvacb_crm';

	/**
	 * fallback_owner is the ACCOUNT OWNER: the WordPress user accountable for customers (the business owner or a
	 * manager). It owns every contact, and owns a deal when no staff member is assigned to its booking.
	 *
	 * @return array{assign_owner:bool,fallback_owner:int,deal_type_enabled:bool,deal_type_new:string,deal_type_returning:string}
	 */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'assign_owner'        => ! isset( $s['assign_owner'] ) || ! empty( $s['assign_owner'] ),
			'fallback_owner'      => absint( $s['fallback_owner'] ?? 0 ),
			'deal_type_enabled'   => ! isset( $s['deal_type_enabled'] ) || ! empty( $s['deal_type_enabled'] ),
			'deal_type_new'       => sanitize_text_field( (string) ( $s['deal_type_new'] ?? 'New Business' ) ),
			'deal_type_returning' => sanitize_text_field( (string) ( $s['deal_type_returning'] ?? 'Existing Business' ) ),
		);
	}

	public static function lead_source_label( $source ) {
		if ( self::SOURCE_WALK_IN === $source ) {
			return (string) apply_filters( 'hvacb_lead_source_walk_in', 'Walk-In' );
		}
		return (string) apply_filters( 'hvacb_lead_source_online', 'Online Store' );
	}

	/**
	 * @param array $c customer: name, email, verified(bool), phone, alt_phone, address{line_1,line_2,city,state,zip,country} (service address),
	 *                 billing_address{same keys} (optional), source, is_new(bool), contact_id (already on the booking, or 0)
	 * @param array $b booking: id, public_id, staff_user_id, deal_id (or 0)
	 * @param array $o order: total_minor, currency, decimals, lines[{name,quantity,unit_minor}]
	 * @return array{contact_id:int,deal_id:int}|\WP_Error
	 */
	public static function sync( array $c, array $b, array $o ) {
		if ( ! BitCRMGateway::available() ) {
			return new \WP_Error( 'bit_crm_unavailable', 'Customer records are not available.' );
		}
		$cfg      = self::settings();
		$email    = sanitize_email( (string) $c['email'] );
		$phone    = PhoneNormalizer::normalize( (string) ( $c['phone'] ?? '' ) );
		$alt      = PhoneNormalizer::normalize( (string) ( $c['alt_phone'] ?? '' ) );
		$verified = ! empty( $c['verified'] ) && '' !== $email;
		$source   = self::SOURCE_WALK_IN === ( $c['source'] ?? '' ) ? self::SOURCE_WALK_IN : self::SOURCE_ONLINE;
		$lead     = self::lead_source_label( $source );
		$name     = CrmRules::split_name( (string) $c['name'] );
		// One email, one customer. An address the team typed in for a walk-in is trusted (the team knows who is at the
		// counter), so it joins the same Bit CRM contact even before the customer confirms it. An address typed
		// online is only linked once it is verified.
		$link     = $verified || ( self::SOURCE_WALK_IN === $source && '' !== $email && is_email( $email ) && ! \HVACB\Booking\BookingRules::is_sentinel( $email ) );

		// When the owner keeps returning customers with their usual team member, that person (found from
		// HVACB's own bookings, by verified email) owns the customer in Bit CRM.
		$keep_usual = \HVACB\Team\Assignment::keep_usual();
		$usual_user = 0;
		if ( $keep_usual && $verified ) {
			$usual_staff = \HVACB\Team\Assignment::first_served_staff( $email );
			$member      = $usual_staff ? \HVACB\Team\TeamStore::find( $usual_staff ) : null;
			$usual_user  = $member ? (int) $member['wordpress_user_id'] : 0;
		}

		$pick = CrmRules::contact(
			$link,
			absint( $c['contact_id'] ?? 0 ),
			$link ? BitCRMGateway::find_contact_id_by_column( 'email', $email ) : 0
		);

		if ( 'create' === $pick['action'] ) {
			$owners = CrmRules::owners( $cfg['assign_owner'], $b['staff_user_id'] ?? 0, $cfg['fallback_owner'], 0, $keep_usual, $usual_user );
			$fields = array(
				'first_name'  => $name['first'],
				'last_name'   => $name['single'] ? "\xE2\x80\x8B" : $name['last'],
				'currency'    => (string) $o['currency'],
				'lead_source' => $lead,
			);
			if ( '' !== $phone ) { $fields['phone'] = $phone; }
			if ( $link ) { $fields['email'] = $email; }
			if ( $owners['contact'] ) { $fields['owner_id'] = $owners['contact']; }
			$tag    = TerminologyRegistry::tag_enabled( 'tag_customer_new' ) ? TerminologyRegistry::tag_label( 'tag_customer_new' ) : '';
			$result = BitCRMGateway::create_contact( $fields, '' !== $tag ? array( $tag ) : array() );
			if ( empty( $result['success'] ) ) {
				return new \WP_Error( 'contact_sync_failed', self::error_message( $result, 'Failed to create the customer record.' ) );
			}
			$contact_id = (int) $result['id'];
			if ( $name['single'] ) {
				BitCRMGateway::update_contact( $contact_id, array( 'last_name' => '' ) );
			}
			if ( ! $link ) {
				BitCRMGateway::ensure_note( $contact_id, BitCRMGateway::contact_module(), 'Unverified booking identity', 'Provisional customer record for booking ' . $b['public_id'] . '. Do not link it to an existing account until the email is confirmed.' );
			}
			$deal_owner = $owners['deal'];
		} else {
			$contact_id = (int) $pick['contact_id'];
			$current    = absint( BitCRMGateway::get_owner( 'contacts', $contact_id ) );
			$owners     = CrmRules::owners( $cfg['assign_owner'], $b['staff_user_id'] ?? 0, $cfg['fallback_owner'], $current, $keep_usual, $usual_user );
			if ( $owners['contact'] ) {
				BitCRMGateway::set_owner( 'contacts', $contact_id, $owners['contact'] );
			}
			if ( $link && '' !== $phone ) {
				BitCRMGateway::add_contact_phone( $contact_id, $phone ); // never overwrites a number already there
			}
			$returning = ! $c['is_new'] && TerminologyRegistry::tag_enabled( 'tag_customer_returning' ) ? TerminologyRegistry::tag_label( 'tag_customer_returning' ) : '';
			if ( '' !== $returning ) {
				BitCRMGateway::attach_contact_tags( $contact_id, array(), array( $returning ) );
			}
			$deal_owner = $owners['deal'];
		}
		if ( '' !== $alt ) {
			BitCRMGateway::add_contact_phone( $contact_id, $alt );
		}
		// Anyone who is about to own a record must be a choice in Bit CRM's Owner list. This lists them only;
		// it grants no CRM permission.
		foreach ( array( (int) $deal_owner, (int) $owners['contact'] ) as $owner_user_id ) {
			if ( $owner_user_id > 0 ) {
				BitCRMOwnerGateway::make_assignable( $owner_user_id );
			}
		}
		// Service address -> Bit CRM shipping block, billing address -> billing
		// block. Empty blocks only: nothing the business typed in Bit CRM is replaced.
		if ( ! empty( $c['address'] ) || ! empty( $c['billing_address'] ) ) {
			BitCRMGateway::set_contact_addresses( $contact_id, (array) ( $c['address'] ?? array() ), (array) ( $c['billing_address'] ?? array() ) );
		}

		$deal_id = absint( $b['deal_id'] ?? 0 );
		$decimals = (int) $o['decimals'];
		$amount   = round( (int) $o['total_minor'] / ( 10 ** $decimals ), $decimals );
		$deal_tag = BitCRMGateway::tag_id( BusinessConfiguration::label( 'booking', 'Booking' ), 'deal' );
		if ( ! $deal_id ) {
			$type   = $cfg['deal_type_enabled'] ? ( $c['is_new'] ? $cfg['deal_type_new'] : $cfg['deal_type_returning'] ) : '';
			$fields = array(
				'name' => BusinessConfiguration::label( 'booking', 'Booking' ) . ' ' . $b['public_id'], 'stage' => CRMPostSync::initial_stage_for( ! empty( $b['scheduled'] ) ),
				'contact_id' => $contact_id, 'currency' => (string) $o['currency'], 'amount' => $amount, 'lead_source' => $lead,
			);
			if ( '' !== $type ) { $fields['type'] = $type; }
			if ( $link ) { $fields['email'] = $email; }
			if ( $deal_owner ) { $fields['owner_id'] = $deal_owner; }
			$result = BitCRMGateway::create_deal( $fields, CrmRules::deal_lines( (array) $o['lines'], $decimals ), $deal_tag ? array( $deal_tag ) : array() );
			if ( empty( $result['success'] ) ) {
				return new \WP_Error( 'deal_sync_failed', self::error_message( $result, 'Failed to create the customer deal.' ) );
			}
			$deal_id = (int) $result['id'];
		} else {
			// The deal is a read-only summary of the FluentCart order; refresh its amount.
			if ( ! BitCRMGateway::sync_deal_lines( $deal_id, CrmRules::deal_lines( (array) $o['lines'], $decimals ), (string) $o['currency'] ) ) {
				return new \WP_Error( 'deal_items_sync_failed', 'Could not refresh the existing deal product lines.' );
			}
			// Bit CRM's line-item synchronizer can update deal money. Commit and
			// verify both monetary columns last so later amendments cannot leave
			// the home-currency value frozen at the initial booking total.
			if ( ! BitCRMGateway::sync_deal_amount( $deal_id, $amount, (string) $o['currency'] ) ) {
				return new \WP_Error( 'deal_amount_sync_failed', 'Could not reconcile the customer deal and home-currency amounts.' );
			}
			if ( $deal_tag ) { BitCRMGateway::attach_deal_tags( $deal_id, array( $deal_tag ) ); }
			// The deal owner follows the booking's assigned staff member (or the account owner when none).
			if ( $deal_owner && (int) $deal_owner !== BitCRMGateway::get_owner( 'deals', $deal_id ) ) {
				BitCRMGateway::set_owner( 'deals', $deal_id, (int) $deal_owner );
			}
		}

		return array( 'contact_id' => $contact_id, 'deal_id' => $deal_id );
	}

	/** Returning status is based only on a verified email, never a shared phone. */
	public static function is_new_customer( $booking_row_id, $email, $phone, $verified = false ) {
		global $wpdb;
		$email = strtolower( trim( sanitize_email( (string) $email ) ) );
		if ( ! $verified || '' === $email || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			// An unverified phone-only walk-in is not proof of the same identity.
			return true;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . \HVACB\Database\Installer::table( 'bookings' ) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			" WHERE id <> %d AND is_test = 0 AND status = 'success' AND email_verified = 1 AND LOWER(customer_email) = %s",
			(int) $booking_row_id, $email
		) );
		return 0 === $count;
	}

	private static function error_message( $result, $fallback ) {
		$messages = self::flatten( $result['errors'] ?? null );
		return $messages ? implode( ' ', $messages ) : $fallback;
	}

	private static function flatten( $value ) {
		if ( is_scalar( $value ) ) {
			$m = trim( (string) $value );
			return '' !== $m ? array( $m ) : array();
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $v ) {
			$out = array_merge( $out, self::flatten( $v ) );
		}
		return $out;
	}
}
