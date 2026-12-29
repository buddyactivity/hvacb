<?php
namespace HVACB\Marketing;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;
use HVACB\Core\TerminologyRegistry;
use HVACB\Identity\EmailIdentity;
use HVACB\Plans\PlanService;
use HVACB\Support\PhoneNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * MailerPress adapter. MarketingRules owns what the data means; this class only writes it.
 *
 * Fixed core for every business: tags New or Returning, Online or Walk-in, Verified or Pending, Plan member;
 * the fields in MarketingRules::FIELDS. Service and category history live in fields, never one tag per service.
 * Contacts are not put on any list. Tag identity is a ROLE: HVACB remembers which MailerPress tag plays each
 * role, so renaming a term renames the tag in place and contacts keep it.
 *
 * CONSENT: a booking is not a request for marketing. Contacts are written with MailerPress hooks suppressed so
 * its "Confirm your subscription" email is not sent. Only a customer who ticked the offers box gets it (once),
 * and the consent record is kept on the contact. HVACB never marks anyone subscribed; the confirmation link does.
 */
final class MarketingSync {
	const HOOK     = 'hvacb_marketing_refresh';
	const DAILY    = 'hvacb_marketing_daily';
	const REGISTRY = 'hvacb_marketing_tag_registry';
	const CURSOR   = 'hvacb_marketing_cursor';
	const ERROR    = 'hvacb_marketing_last_error';
	const BATCH    = 200;

	const TAG_ROLES = array(
		'customer_new' => 'tag_customer_new', 'customer_returning' => 'tag_customer_returning',
		'source_scheduled' => 'tag_source_scheduled', 'source_immediate' => 'tag_source_immediate',
		'verified' => 'tag_verified', 'pending' => 'tag_pending', 'plan_member' => 'tag_plan_member', 'plan_renewal' => 'tag_plan_renewal',
	);

	const SWITCHES = 'hvacb_marketing_switches';

	/** The owner's switches (all on by default). */
	public static function switches(): array {
		return MarketingSwitches::clean( get_option( self::SWITCHES, array() ) );
	}

	/** MailerPress is set up and the owner has not switched sending off. */
	public static function active(): bool {
		return self::available() && ! empty( self::switches()['sync'] );
	}

	/** MailerPress is set up (whatever the switches say). */
	public static function available(): bool {
		return BusinessConfiguration::enabled( 'mailerpress' ) && class_exists( '\MailerPress\Services\ContactUpsertService' );
	}

	/** Show the "Send me offers" box on the booking sheet? */
	public static function offers_box(): bool {
		return self::active() && ! empty( self::switches()['offers_box'] );
	}

	/** For the owner's lookup: what MailerPress holds for this email. */
	public static function state_for( string $email ): array {
		if ( ! self::available() ) { return array( 'exists' => false, 'verified' => false, 'subscribed' => false, 'status' => '', 'consent_requested' => false );
		}
		$email = strtolower( trim( $email ) );
		$state = self::contact_state( $email );
		$state['consent_requested'] = '' !== self::consent_details( $email );
		return $state;
	}

	public static function register(): void {
		foreach ( array( 'hvacb_booking_created', 'hvacb_booking_confirmed', 'hvacb_booking_started', 'hvacb_booking_completed', 'hvacb_booking_no_show', 'hvacb_booking_cancelled', 'hvacb_booking_rescheduled', 'hvacb_enquiry_ordered', 'hvacb_booking_financials_updated' ) as $h ) {
			add_action( $h, array( __CLASS__, 'on_booking' ), 40, 1 );
		}
		add_action( 'hvacb_order_settled', static function ( $s ) { self::on_booking_id( (int) ( $s['booking_id'] ?? 0 ) ); }, 40, 1 );
		add_action( 'hvacb_email_verified', array( __CLASS__, 'schedule' ), 40, 1 );
		add_action( 'hvacb_points_changed', static function ( $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user && is_email( $user->user_email ) ) { self::schedule( $user->user_email );
			}
		}, 40, 1 );
		add_action( 'hvacb_plans_daily', array( __CLASS__, 'renewal_window' ), 30 );
		foreach ( array( 'hvacb_plan_granted', 'hvacb_plan_used', 'hvacb_plan_reversed', 'hvacb_plan_expired', 'hvacb_plan_withdrawn', 'hvacb_plan_extended' ) as $h ) {
			add_action( $h, array( __CLASS__, 'on_plan' ), 40, 1 );
		}
		add_action( self::HOOK, array( __CLASS__, 'refresh' ), 10, 1 );
		add_action( self::DAILY, array( __CLASS__, 'daily' ) );
		add_action( 'init', static function () {
			if ( self::active() && ! wp_next_scheduled( self::DAILY ) ) {
				wp_schedule_event( strtotime( 'tomorrow 03:10' ), 'daily', self::DAILY );
			}
		} );
	}

	public static function on_booking( $booking ): void {
		if ( is_numeric( $booking ) ) { $booking = ( new \HVACB\Booking\BookingRepository() )->find( (int) $booking );
		}
		if ( is_object( $booking ) ) { $booking = (array) $booking;
		}
		if ( is_array( $booking ) && ! empty( $booking['customer_email'] ) ) {
			self::schedule( (string) $booking['customer_email'] );
		}
	}

	private static function on_booking_id( int $id ): void {
		$b = $id ? ( new \HVACB\Booking\BookingRepository() )->find( $id ) : null;
		if ( $b ) {
			self::on_booking( $b );
		}
	}

	/** Nightly: customers whose plan enters the 30-day "ending soon" window today are refreshed so the renewal tag appears on time. */
	public static function renewal_window(): void {
		global $wpdb;
		if ( ! self::active() || ! PlanService::enabled() ) {
			return;
		}
		$day    = gmdate( 'Y-m-d', strtotime( PlanService::today() . ' 12:00:00 UTC' ) + RenewalRules::WINDOW_DAYS * 86400 );
		$emails = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT customer_email FROM ' . $wpdb->prefix . "hvacb_entitlements WHERE status = 'active' AND expires_on = %s LIMIT 200", $day ) ) ?: array();
		foreach ( $emails as $e ) {
			self::schedule( $e );
		}
	}

	public static function on_plan( $entitlement_id ): void {
		$e = \HVACB\Plans\EntitlementStore::find( (int) $entitlement_id );
		if ( $e ) {
			self::schedule( (string) $e['customer_email'] );
		}
	}

	/** Several changes in a row become one refresh. */
	public static function schedule( $email ): void {
		$email = strtolower( trim( (string) $email ) );
		if ( self::active() && is_email( $email ) && ! \HVACB\Booking\BookingRules::is_sentinel( $email ) && ! wp_next_scheduled( self::HOOK, array( $email ) ) ) {
			wp_schedule_single_event( time() + 15, self::HOOK, array( $email ) );
		}
	}

	/** Recompute and write one customer. Idempotent. A customer with no real booking is skipped, so test data never reaches MailerPress. */
	public static function refresh( $email ): void {
		$email = strtolower( trim( (string) $email ) );
		if ( ! self::active() || ! is_email( $email ) || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) {
			return;
		}
		try {
			$snap = MarketingRules::snapshot( self::bookings( $email ), self::names( $email ), wp_date( 'Y-m-d' ), \HVACB\Support\Currency::decimals() );
			if ( $snap ) {
				self::upsert( $email, $snap );
				\HVACB\Support\LastSent::mark( 'marketing:sync' );
				if ( get_option( self::ERROR ) ) {
					delete_option( self::ERROR );
				}
			}
		} catch ( \Throwable $e ) {
			update_option( self::ERROR, substr( $e->getMessage(), 0, 200 ), false );
			do_action( 'hvacb_marketing_sync_failed', $email, $e->getMessage() );
		}
	}

	private static function bookings( string $email ): array {
		global $wpdb;
		$business_id = (int) BusinessContext::business_id();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id, b.booking_id, b.source, b.customer_name, b.customer_phone, b.email_verified,
			b.marketing_opt_in, b.appointment_date, b.created_at, b.paid_minor, b.payment_state,
			b.confirmation_status, b.fulfilment_status, b.completed_at, b.status, b.is_test,
			COALESCE( ( SELECT MAX(o.total_refund) FROM {$wpdb->prefix}hvacb_order_links l
				JOIN {$wpdb->prefix}fct_orders o ON o.id=l.order_id
				WHERE l.booking_id=b.id AND l.role='primary' ), 0 ) AS refunded_minor
			FROM {$wpdb->prefix}hvacb_bookings b
			WHERE b.customer_email=%s AND b.business_id=%d", $email, $business_id
		), ARRAY_A ) ?: array();
	}

	private static function names( string $email ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT i.booking_id, i.product_id, i.product_name FROM {$wpdb->prefix}hvacb_booking_items i
			JOIN {$wpdb->prefix}hvacb_bookings b ON b.id=i.booking_id AND b.business_id=i.business_id
			WHERE b.customer_email=%s AND b.business_id=%d AND b.is_test=0 AND b.status='success' ORDER BY i.id",
			$email, (int) BusinessContext::business_id()
		), ARRAY_A ) ?: array();
		$out  = array();
		$cats = array();
		foreach ( $rows as $r ) {
			$pid = (int) $r['product_id'];
			if ( ! isset( $cats[ $pid ] ) ) {
				$t           = wp_get_object_terms( $pid, 'product-categories', array( 'fields' => 'names' ) );
				$cats[ $pid ] = is_array( $t ) ? $t : array();
			}
			foreach ( $cats[ $pid ] ?: array( '' ) as $c ) {
				$out[ (int) $r['booking_id'] ][] = array( 'service' => sanitize_text_field( (string) $r['product_name'] ), 'category' => sanitize_text_field( (string) $c ) );
			}
		}
		return $out;
	}

	private static function upsert( string $email, array $snap ): void {
		$state      = self::contact_state( $email );
		$subscribed = ! empty( $state['subscribed'] );
		$verified   = ! empty( $state['verified'] ) || $snap['verified'] || $subscribed || EmailIdentity::is_verified( $email );

		$views = PlanService::enabled() ? PlanService::customer_views( $email ) : array();
		$renewal = ! empty( self::switches()['renewal_tag'] ) && PlanService::enabled() && RenewalRules::due( array_map( static function ( $v ) { return array( 'live' => $v['live'], 'balance' => $v['balance'], 'granted_units' => (int) $v['granted_units'], 'expires_on' => (string) $v['expires_on'] ); }, $views ), PlanService::today() );
		$views = array_map( static function ( $v ) { return array( 'usable' => $v['usable'], 'name' => (string) ( $v['rules']['name'] ?? '' ), 'balance' => $v['balance'], 'expires_on' => $v['expires_on'] ); }, $views );
		$plan  = MarketingRules::pick_plan( $views );

		self::ensure_field_definitions();
		$tag_ids = array();
		foreach ( MarketingRules::roles( $snap, $verified, '' !== $plan['name'], $renewal ) as $role ) {
			if ( TerminologyRegistry::tag_enabled( self::TAG_ROLES[ $role ] ) || 'verified' === $role ) {
				$id = self::tag_id_for_role( $role );
				if ( $id ) {
					$tag_ids[] = $id;
				}
			}
		}
		$tag_ids = array_values( array_unique( $tag_ids ) );
		$fields  = MarketingRules::field_values( $snap, $plan, sanitize_key( BusinessContext::type() ), $renewal );
		// Only derived facts, never a new marketing-consent or campaign-sending path.
		$fields = array_merge( $fields, AudienceEngine::customer_fields( $email, wp_date( 'Y-m-d' ) ), EngagementCoordinator::customer_fields( $email ) );
		$fields['hvacb_customer'] = 'yes'; // Only qualifying HVACB customers; not all MailerPress contacts.
		// An absent date or day count must clear an earlier value (e.g. a reversed booking).
		foreach ( array( 'last_visit_date', 'days_since_last_visit' ) as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) { $fields[ $key ] = '';
			}
		}
		// MailerPress emits a custom-field-updated hook even if the saved value did not
		// change. Only send deltas, otherwise the nightly refresh can retrigger campaigns.
		global $wpdb;
		$contact_id = 0;
		$existing_fields = array();
		if ( ! empty( $state['exists'] ) ) {
			$contact_table = $wpdb->prefix . 'mailerpress_contact';
			$contact_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT contact_id FROM {$contact_table} WHERE email=%s", $email ) );
			if ( $contact_id ) {
				$custom_table = $wpdb->prefix . 'mailerpress_contact_custom_fields';
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT field_key, field_value FROM {$custom_table} WHERE contact_id=%d", $contact_id ), ARRAY_A ) ?: array();
				foreach ( $rows as $row ) { $existing_fields[ (string) $row['field_key'] ] = (string) $row['field_value'];
				}
			}
		}
		$changes = $clears = array();
		foreach ( $fields as $key => $value ) {
			if ( null === $value || '' === $value ) {
				if ( array_key_exists( $key, $existing_fields ) ) { $clears[] = $key;
				}
				continue;
			}
			if ( ! array_key_exists( $key, $existing_fields ) || (string) $value !== $existing_fields[ $key ] ) { $changes[ $key ] = $value;
			}
		}

		$details = self::consent_details( $email );
		$consent_now = '' === $details && $snap['opt_in'];
		if ( $consent_now ) {
			$details = MarketingRules::consent_record( $snap['opt_in_booking'], gmdate( 'c' ), 'Send me offers and updates (ticked when booking)' );
		}
		if ( '' === $details ) {
			$details = $verified ? 'Email verified for marketing use.' : 'Marketing eligibility pending email verification.';
		}
		$parts = self::split_name( '' !== $snap['name'] ? $snap['name'] : $email );
		$result = ( new \MailerPress\Services\ContactUpsertService() )->upsert( array(
			'email' => $email, 'contactFirstName' => $parts[0], 'contactLastName' => $parts[1],
			'contactPhone' => PhoneNormalizer::normalize( $snap['phone'] ),
			'contactStatus' => $subscribed ? 'subscribed' : ( $state['status'] ?: 'pending' ),
			'opt_in_source' => 'HVACB', 'opt_in_details' => $details,
			'update_existing' => true, 'update_contact_fields' => true, 'assign_default_list' => false,
			// MailerPress sends "Confirm your subscription" when hooks run. Only a customer who asked for offers, and only once.
			'suppress_contact_hooks' => ! $consent_now,
			'tags' => $tag_ids, 'custom_fields' => $changes,
		) );
		if ( empty( $result['success'] ) ) { throw new \RuntimeException( 'Marketing contact upsert failed: ' . (string) ( $result['error'] ?? 'unknown' ) );
		}
		$contact_id = (int) ( $result['contact_id'] ?? $contact_id );
		if ( $contact_id && $clears ) {
			$custom_table = $wpdb->prefix . 'mailerpress_contact_custom_fields';
			foreach ( $clears as $key ) {
				$wpdb->delete( $custom_table, array( 'contact_id' => $contact_id, 'field_key' => $key ), array( '%d', '%s' ) );
				do_action( 'mailerpress_contact_custom_field_updated', $contact_id, $key, '' );
			}
		}
		self::remove_obsolete_state_tags( $email, $tag_ids );
	}

	/** Visit-based fields move with time, so every night a batch of recent customers is brought up to date. */
	public static function daily(): void {
		global $wpdb;
		if ( ! self::active() ) {
			return;
		}
		// Scan every real customer, including annual / long-overdue services.
		// The old 400-day booking cutoff silently stranded older customers.
		$cursor = (string) get_option( self::CURSOR, '' );
		$emails = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT customer_email FROM ' . $wpdb->prefix . "hvacb_bookings WHERE is_test = 0 AND status = 'success' AND customer_email <> '' AND customer_email > %s ORDER BY customer_email LIMIT %d", $cursor, self::BATCH ) ) ?: array();
		foreach ( $emails as $e ) {
			if ( ! \HVACB\Booking\BookingRules::is_sentinel( $e ) ) {
				self::refresh( $e );
			}
		}
		update_option( self::CURSOR, count( $emails ) < self::BATCH ? '' : (string) end( $emails ), false );
		// Continue in bounded batches instead of processing only 200 customers a day.
		// A full pass still runs daily, but an established CRM does not take months to refresh.
		if ( count( $emails ) === self::BATCH && ! wp_next_scheduled( self::DAILY, array( 'continuation' ) ) ) {
			wp_schedule_single_event( time() + 90, self::DAILY, array( 'continuation' ) );
		}
	}

	// ---- MailerPress persistence ------------------------------------------------------------------

	/** The stored consent record, exactly as saved, or '' (the generic sentences are not consent). */
	private static function consent_details( string $email ): string {
		global $wpdb;
		try {
			$t   = \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::MAILERPRESS_CONTACT );
			$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT opt_in_details FROM {$t} WHERE email=%s LIMIT 1", $email ) );
		} catch ( \Throwable $e ) {
			return '';
		}
		$d = '' !== $raw && '{' === $raw[0] ? json_decode( $raw, true ) : null;
		return is_array( $d ) && isset( $d['consent'] ) ? $raw : '';
	}

	private static function contact_state( string $email ): array {
		global $wpdb;
		$out = array( 'exists' => false, 'verified' => false, 'subscribed' => false, 'status' => 'pending' );
		try {
			$contacts  = \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::MAILERPRESS_CONTACT );
			$relations = \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::CONTACT_TAGS );
			$vid       = self::existing_tag_id( 'verified' );
			$row       = $wpdb->get_row( $wpdb->prepare( "SELECT c.contact_id, c.subscription_status, EXISTS(SELECT 1 FROM {$relations} ct WHERE ct.contact_id=c.contact_id AND ct.tag_id=%d) AS is_verified FROM {$contacts} c WHERE c.email=%s LIMIT 1", $vid, $email ) );
			if ( $row ) {
				$out['exists']     = true;
				$out['verified']   = $vid > 0 && ! empty( $row->is_verified );
				$out['status']     = sanitize_key( (string) $row->subscription_status );
				$out['subscribed'] = 'subscribed' === $out['status'];
			}
		} catch ( \Throwable $e ) {
			// The caller only needs a best-effort read of MailerPress contact state. MailerPress may be
			// inactive or on a schema without these tables, in which case $out keeps its defaults
			// (exists/verified/subscribed all false) and the caller treats the contact as unknown. Nothing
			// is written, so there is nothing to roll back.
		}
		return $out;
	}

	private static function tags_table(): string {
		return \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::MAILERPRESS_TAGS );
	}

	private static function registry(): array {
		$r = get_option( self::REGISTRY, array() );
		$r = is_array( $r ) ? $r : array();
		$r['roles']   = isset( $r['roles'] ) && is_array( $r['roles'] ) ? $r['roles'] : array();
		$r['retired'] = isset( $r['retired'] ) && is_array( $r['retired'] ) ? array_values( array_map( 'intval', $r['retired'] ) ) : array();
		return $r;
	}

	private static function role_label( string $role ): string {
		$label = (string) TerminologyRegistry::tag_label( self::TAG_ROLES[ $role ] ?? '' );
		return sanitize_text_field( '' === $label && 'verified' === $role ? 'Verified' : $label );
	}

	private static function existing_tag_id( string $role ): int {
		global $wpdb;
		$t  = self::tags_table();
		$id = (int) ( self::registry()['roles'][ $role ] ?? 0 );
		if ( $id && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(1) FROM {$t} WHERE tag_id=%d", $id ) ) ) {
			return $id;
		}
		$label = self::role_label( $role );
		return '' === $label ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT tag_id FROM {$t} WHERE name=%s LIMIT 1", $label ) );
	}

	/** The tag for a role in the current wording: renamed in place when the wording changed, created when missing. */
	public static function tag_id_for_role( string $role ): int {
		global $wpdb;
		$label = self::role_label( $role );
		if ( '' === $label ) {
			return 0;
		}
		$t  = self::tags_table();
		$r  = self::registry();
		$id = (int) ( $r['roles'][ $role ] ?? 0 );
		if ( $id ) {
			$name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$t} WHERE tag_id=%d", $id ) );
			if ( null === $name ) {
				$id = 0;
			} elseif ( (string) $name === $label ) {
				return $id;
			} else {
				$other = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tag_id FROM {$t} WHERE name=%s AND tag_id<>%d LIMIT 1", $label, $id ) );
				if ( ! $other ) {
					$wpdb->update( $t, array( 'name' => $label ), array( 'tag_id' => $id ), array( '%s' ), array( '%d' ) );
					return $id;
				}
				$r['retired'][]      = $id;
				$r['retired']        = array_values( array_unique( $r['retired'] ) );
				$r['roles'][ $role ] = $other;
				update_option( self::REGISTRY, $r, false );
				return $other;
			}
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tag_id FROM {$t} WHERE name=%s LIMIT 1", $label ) );
		if ( ! $id && false !== $wpdb->insert( $t, array( 'name' => $label ), array( '%s' ) ) ) {
			$id = (int) $wpdb->insert_id;
		}
		if ( $id ) {
			$r['roles'][ $role ] = $id;
			update_option( self::REGISTRY, $r, false );
		}
		return $id;
	}

	/** Roles that no longer fit this customer are taken off. Verified is never removed here. */
	private static function remove_obsolete_state_tags( string $email, array $current ): void {
		global $wpdb;
		$ids = array();
		foreach ( array( 'customer_new', 'customer_returning', 'source_scheduled', 'source_immediate', 'pending', 'plan_member', 'plan_renewal' ) as $role ) {
			$id = self::existing_tag_id( $role );
			if ( $id && ! in_array( $id, $current, true ) ) {
				$ids[] = $id;
			}
		}
		foreach ( self::registry()['retired'] as $id ) {
			if ( ! in_array( (int) $id, $current, true ) ) {
				$ids[] = (int) $id;
			}
		}
		try {
			$contacts  = \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::MAILERPRESS_CONTACT );
			$relations = \MailerPress\Core\Enums\Tables::get( \MailerPress\Core\Enums\Tables::CONTACT_TAGS );
			foreach ( array_unique( $ids ) as $id ) {
				$wpdb->query( $wpdb->prepare( "DELETE ct FROM {$relations} ct INNER JOIN {$contacts} c ON c.contact_id=ct.contact_id WHERE c.email=%s AND ct.tag_id=%d", $email, $id ) );
			}
		} catch ( \Throwable $e ) {
			// Removing stale role tags is housekeeping. If MailerPress is absent or its tables have moved,
			// the tags stay as they are and the next sync retries; a half-finished DELETE loop leaves no
			// inconsistent HVACB state because the tags are MailerPress's own data.
		}
	}

	/** Field labels in the business's own words; keys never change. @return array<string,string> */
	public static function field_labels(): array {
		$l = array();
		foreach ( MarketingRules::FIELDS as $k => $d ) {
			$l[ $k ] = $d[0];
		}
		try {
			$cust = TerminologyRegistry::singular( 'customer' );
			$book = TerminologyRegistry::singular( 'booking' );
			$l['customer_type']         = $cust . ' Type';
			$l['first_booking_date']    = 'First ' . $book . ' Date';
			$l['last_booking_id']       = 'Last ' . $book . ' ID';
			$l['total_bookings']        = 'Total ' . TerminologyRegistry::plural( 'booking' );
			$l['last_booking_services'] = 'Last ' . $book . ' ' . TerminologyRegistry::plural( 'service' );
			$l['service_history']       = TerminologyRegistry::singular( 'service' ) . ' History';
			$l['category_history']      = TerminologyRegistry::singular( 'category' ) . ' History';
			$l['booking_source']        = $book . ' Source';
			$l['next_appointment_date'] = 'Next ' . $book . ' Date';
			$l['plan_name']             = TerminologyRegistry::singular( 'plan' );
			$l['plan_units_left']       = TerminologyRegistry::singular( 'plan' ) . ' ' . TerminologyRegistry::plural( 'plan_unit' ) . ' Left';
			$l['plan_expires_on']       = TerminologyRegistry::singular( 'plan' ) . ' Expires On';
			$l['plan_renewal']          = TerminologyRegistry::singular( 'plan' ) . ' Renewal Due';
		} catch ( \Throwable $e ) {
			// Only builds the label map. If TerminologyRegistry cannot answer, the partially built $l keeps
			// the English defaults set above, which is a cosmetic fallback rather than a failure.
		}
		return $l;
	}

	/** Make sure every field exists in MailerPress with the current label. Keys are never changed. */
	public static function ensure_field_definitions(): void {
		global $wpdb;
		static $done = false;
		if ( $done ) {
			return;
		}
		$done  = true;
		$table = $wpdb->prefix . 'mailerpress_cpt_definitions';
		try {
			$labels = self::field_labels();
			$keys   = array_keys( MarketingRules::FIELDS );
			$in     = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			$have   = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, field_key, label FROM {$table} WHERE field_key IN ({$in})", $keys ) ) as $row ) {
				$have[ (string) $row->field_key ] = $row;
			}
			$now = current_time( 'mysql' );
			foreach ( MarketingRules::FIELDS as $key => $def ) {
				if ( isset( $have[ $key ] ) ) {
					if ( (string) $have[ $key ]->label !== $labels[ $key ] ) {
						$wpdb->update( $table, array( 'label' => $labels[ $key ], 'updated_at' => $now ), array( 'id' => (int) $have[ $key ]->id ), array( '%s', '%s' ), array( '%d' ) );
					}
					continue;
				}
				$wpdb->insert( $table, array( 'field_key' => $key, 'label' => $labels[ $key ], 'type' => $def[1], 'options' => wp_json_encode( array() ), 'required' => 0, 'is_editable' => 1, 'created_at' => $now, 'updated_at' => $now ) );
			}
			foreach ( array_keys( self::TAG_ROLES ) as $role ) {
				if ( isset( self::registry()['roles'][ $role ] ) ) {
					self::tag_id_for_role( $role ); // apply a changed wording to tags that already exist
				}
			}
		} catch ( \Throwable $e ) {
			// Field and tag provisioning is idempotent and retried on the next sync. Swallowing here keeps
			// a MailerPress schema difference from breaking the booking flow that triggered the sync.
		}
	}

	private static function split_name( string $name ): array {
		$p = array_values( array_filter( preg_split( '/\s+/', trim( $name ) ) ) );
		if ( count( $p ) < 2 ) {
			return array( $p[0] ?? '', '' );
		}
		$last = array_pop( $p );
		return array( implode( ' ', $p ), $last );
	}
}
