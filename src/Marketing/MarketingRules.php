<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * What marketing knows about one customer, worked out from ALL of their real bookings so it can be recomputed
 * at any time, in any order, and give the same answer. Pure: no WordPress or MailerPress calls.
 */
final class MarketingRules {

	/** MailerPress field key => [neutral label, type]. Keys never change; labels follow the business's words. */
	const FIELDS = array(
		'hvacb_customer'         => array( 'HVACB Customer', 'text' ),
		'business_type_industry' => array( 'Business Type / Industry', 'text' ),
		'customer_type'          => array( 'Customer Type', 'text' ),
		'first_booking_date'     => array( 'First Booking Date', 'date' ),
		'last_booking_id'        => array( 'Last Booking ID', 'text' ),
		'last_visit_date'        => array( 'Last Visit Date', 'date' ),
		'total_bookings'         => array( 'Total Bookings', 'number' ),
		'total_spend_received'   => array( 'Total Spend Received', 'number' ),
		'last_booking_services'  => array( 'Last Booking Services', 'text' ),
		'service_history'        => array( 'Service History', 'text' ),
		'category_history'       => array( 'Category History', 'text' ),
		'booking_source'         => array( 'Booking Source', 'text' ),
		'days_since_last_visit'  => array( 'Days Since Last Visit', 'number' ),
		'next_appointment_date'  => array( 'Next Appointment Date', 'date' ),
		'plan_name'              => array( 'Plan', 'text' ),
		'plan_units_left'        => array( 'Plan Units Left', 'number' ),
		'plan_expires_on'        => array( 'Plan Expires On', 'date' ),
		'plan_renewal'           => array( 'Plan Renewal Due', 'text' ),
		// Smart Audiences: stable FluentCart identifiers and explicit repeat-service eligibility.
		'service_id_history'     => array( 'FluentCart Product ID History', 'text' ),
		'category_id_history'    => array( 'FluentCart Category ID History', 'text' ),
		'completed_services_total' => array( 'Completed Visits', 'number' ),
		'has_upcoming_booking'   => array( 'Has Upcoming Booking', 'text' ),
		'due_service_ids'        => array( 'Repeat Services Due (IDs)', 'text' ),
		'overdue_service_ids'    => array( 'Repeat Services Overdue (IDs)', 'text' ),
		'next_service_due_date'  => array( 'Next Repeat Service Due Date', 'date' ),
		'loyalty_points_balance' => array( 'Available Loyalty Points', 'number' ),
		'qualified_referrals'    => array( 'Qualified Referrals', 'number' ),
		'hvacb_referral_eligible' => array( 'Eligible to Refer', 'text' ),
		'hvacb_referral_share_url' => array( 'Personal Referral Link', 'text' ),
		'hvacb_usable_rewards' => array( 'Usable Issued Rewards', 'number' ),
		'hvacb_next_reward_expiry' => array( 'Next Reward Expiry Date', 'date' ),
	);

	/** |A|B| form so a segment can use "contains |Glow Facial|" without matching "Signature Glow Facial". */
	public static function wrap( array $names ): string {
		$clean = array();
		foreach ( $names as $name ) {
			$name = trim( str_replace( '|', ' ', (string) $name ) );
			if ( '' !== $name ) {
				$clean[ $name ] = true;
			}
		}
		return $clean ? '|' . implode( '|', array_keys( $clean ) ) . '|' : '';
	}

	private static function date_of( array $b ): string {
		$d = (string) ( $b['appointment_date'] ?? '' );
		return ( '' === $d || '0000-00-00' === $d ) ? substr( (string) $b['created_at'], 0, 10 ) : $d;
	}

	/**
	 * @param array[] $bookings   rows: id, booking_id, source, customer_name, customer_phone, email_verified, marketing_opt_in,
	 *                            appointment_date, created_at, paid_minor, status, is_test
	 * @param array   $names      booking id => list of {service, category}
	 * @param string  $today      Y-m-d in the site's timezone
	 * @return array|null null when there is no real booking
	 */
	public static function snapshot( array $bookings, array $names, string $today, int $decimals = 2 ): ?array {
		$real = array();
		foreach ( $bookings as $b ) {
			if ( empty( $b['is_test'] ) && 'success' === ( $b['status'] ?? '' ) ) {
				$b['_date'] = self::date_of( $b );
				$real[]     = $b;
			}
		}
		if ( ! $real ) {
			return null;
		}
		usort( $real, static function ( $a, $b ) { return array( $a['_date'], (int) $a['id'] ) <=> array( $b['_date'], (int) $b['id'] ); } );
		$first = $last_visit = $next = '';
		$spend = 0;
		$verified = $opt_in = false;
		foreach ( $real as $b ) {
			$spend += max( 0, (int) $b['paid_minor'] - max( 0, (int) ( $b['refunded_minor'] ?? 0 ) ) );
			$d      = $b['_date'];
			if ( '' === $first || $d < $first ) {
				$first = $d;
			}
			// A scheduled or merely accepted booking is not a completed visit.
			// Win-Back must use the actual fulfilment date and a fully settled order.
			$completed_date = substr( (string) ( $b['completed_at'] ?? '' ), 0, 10 );
			$completed_paid = 'completed' === (string) ( $b['fulfilment_status'] ?? '' )
				&& preg_match( '/^\\d{4}-\\d{2}-\\d{2}$/', $completed_date );
			if ( $completed_paid && $completed_date <= $today ) {
				if ( '' === $last_visit || $completed_date > $last_visit ) {
					$last_visit = $completed_date;
				}
			}
			if ( $d > $today && '' !== (string) ( $b['appointment_date'] ?? '' ) &&
				! in_array( (string) ( $b['fulfilment_status'] ?? '' ), array( 'completed', 'no_show' ), true ) &&
				! in_array( (string) ( $b['confirmation_status'] ?? '' ), array( 'declined' ), true ) &&
				( '' === $next || $d < $next ) ) {
				$next = $d;
			}
			$verified = $verified || ! empty( $b['email_verified'] );
			$opt_in   = $opt_in || ! empty( $b['marketing_opt_in'] );
		}
		$latest = $real[ count( $real ) - 1 ];
		$services = $categories = $latest_services = array();
		foreach ( $real as $b ) {
			foreach ( $names[ (int) $b['id'] ] ?? array() as $e ) {
				if ( '' !== $e['service'] ) {
					$services[ $e['service'] ] = true;
				}
				if ( '' !== $e['category'] ) {
					$categories[ $e['category'] ] = true;
				}
			}
		}
		foreach ( $names[ (int) $latest['id'] ] ?? array() as $e ) {
			if ( '' !== $e['service'] ) {
				$latest_services[ $e['service'] ] = true;
			}
		}
		return array(
			'name' => trim( (string) $latest['customer_name'] ), 'phone' => (string) $latest['customer_phone'],
			'count' => count( $real ), 'type' => count( $real ) > 1 ? 'Returning' : 'New',
			'spend' => round( $spend / ( 10 ** $decimals ), $decimals ),
			'first_booking' => $first, 'last_visit' => $last_visit, 'next' => $next,
			'days_since' => '' === $last_visit ? null : max( 0, (int) floor( ( strtotime( $today . ' 12:00:00' ) - strtotime( $last_visit . ' 12:00:00' ) ) / 86400 ) ),
			'latest_id' => (string) $latest['booking_id'], 'source' => 'walk_in' === ( $latest['source'] ?? '' ) ? 'Walk-in' : 'Online',
			'verified' => $verified, 'opt_in' => $opt_in, 'opt_in_booking' => self::first_opt_in_ref( $real ),
			'latest_services' => implode( ', ', array_keys( $latest_services ) ),
			'service_history' => self::wrap( array_keys( $services ) ), 'category_history' => self::wrap( array_keys( $categories ) ),
		);
	}

	private static function first_opt_in_ref( array $real ): string {
		foreach ( $real as $b ) {
			if ( ! empty( $b['marketing_opt_in'] ) ) {
				return (string) $b['booking_id'];
			}
		}
		return '';
	}

	/** Of a customer's plan views, the usable one that ends soonest (no end date last). @return array{name:string,left:int,expires:string} */
	public static function pick_plan( array $views ): array {
		$best = null;
		foreach ( $views as $v ) {
			if ( empty( $v['usable'] ) ) {
				continue;
			}
			$key = '' === (string) ( $v['expires_on'] ?? '' ) ? '9999-12-31' : (string) $v['expires_on'];
			if ( ! $best || $key < $best[0] ) {
				$best = array( $key, $v );
			}
		}
		if ( ! $best ) {
			return array( 'name' => '', 'left' => 0, 'expires' => '' );
		}
		return array( 'name' => (string) ( $best[1]['name'] ?? '' ), 'left' => max( 0, (int) $best[1]['balance'] ), 'expires' => (string) ( $best[1]['expires_on'] ?? '' ) );
	}

	/** The tag roles that apply. Fixed core; nothing per service or per category. */
	public static function roles( array $snap, bool $verified, bool $plan_member, bool $renewal_due = false ): array {
		$roles   = array( 'New' === $snap['type'] ? 'customer_new' : 'customer_returning', 'Online' === $snap['source'] ? 'source_scheduled' : 'source_immediate' );
		$roles[] = $verified ? 'verified' : 'pending';
		if ( $plan_member ) {
			$roles[] = 'plan_member';
		}
		if ( $renewal_due ) {
			$roles[] = 'plan_renewal';
		}
		return $roles;
	}

	/** MailerPress field key => value. A visit date is written only once a visit has happened. */
	public static function field_values( array $snap, array $plan, string $industry, bool $renewal = false ): array {
		$f = array(
			'business_type_industry' => $industry, 'customer_type' => $snap['type'], 'first_booking_date' => $snap['first_booking'],
			'last_booking_id' => $snap['latest_id'], 'total_bookings' => (int) $snap['count'], 'total_spend_received' => $snap['spend'],
			'last_booking_services' => $snap['latest_services'], 'service_history' => $snap['service_history'], 'category_history' => $snap['category_history'],
			'booking_source' => $snap['source'], 'next_appointment_date' => $snap['next'],
			'plan_name' => $plan['name'], 'plan_units_left' => (int) $plan['left'], 'plan_expires_on' => $plan['expires'],
			'plan_renewal' => $renewal ? 'yes' : 'no',
		);
		if ( '' !== $snap['last_visit'] ) {
			$f['last_visit_date'] = $snap['last_visit'];
		}
		if ( null !== $snap['days_since'] ) {
			$f['days_since_last_visit'] = (int) $snap['days_since'];
		}
		return $f;
	}

	/** The consent record kept on the contact. A refresh must never replace it with a generic sentence. */
	public static function consent_record( string $booking_ref, string $at_iso, string $text ): string {
		return (string) json_encode( array( 'consent' => true, 'source' => 'booking', 'booking' => $booking_ref, 'at' => $at_iso, 'text' => $text ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
