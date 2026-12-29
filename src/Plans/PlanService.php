<?php
namespace HVACB\Plans;

use HVACB\Booking\BookingRepository;
use HVACB\Core\BusinessConfiguration;
use HVACB\Growth\CustomerDirectory;

defined( 'ABSPATH' ) || exit;

/**
 * The plan engine: grant, spend, give back, expire and the owner's exceptions. All amounts are
 * recomputed here from the stored rules; the browser only says "use my plan". Every write is one
 * ledger row with a unique key, under one advisory lock, so a double submit or a retried job
 * can never spend or grant twice.
 */
final class PlanService {
	const TAXONOMY = 'product-categories';

	public static function enabled(): bool {
		return BusinessConfiguration::enabled( 'plans' );
	}

	public static function today(): string {
		return current_time( 'Y-m-d' );
	}

	/** Run $work holding the plan lock (separate from the points lock). */
	private static function locked( callable $work ) {
		global $wpdb;
		$name = 'hvacb_plan_usage_' . substr( hash( 'sha256', (string) get_option( 'hvacb_business_id', 1 ) ), 0, 24 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return new \WP_Error( 'plan_busy', __( 'Please try again in a moment.', 'hvacb' ) );
		}
		try {
			return $work();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/** An entitlement row with balance and live status, ready for screens and rules. */
	public static function view( array $e, ?int $balance = null ): array {
		$balance      = null === $balance ? EntitlementStore::balance( $e['id'] ) : $balance;
		$e['balance'] = $balance;
		$probe        = $e + array( 'start_mode' => $e['rules']['start_mode'] ?? 'on_grant' );
		$e['live']    = EntitlementRules::status( $probe, $balance, self::today() );
		$e['usable']  = EntitlementRules::usable( $probe, $balance, self::today() );
		// Paid recurring visits cannot be spent after the exact native
		// billing instant, even when the stored entitlement end is date-only.
		$until = (string) ( $e['rules']['paid_until_utc'] ?? '' );
		if ( '' !== $until && ( ! strtotime( $until . ' UTC' ) || time() >= strtotime( $until . ' UTC' ) ) ) {
			$e['usable'] = false;
			if ( 'active' === $e['live'] ) { $e['live'] = 'expired';
			}
		}
		$e['unit']    = (string) ( $e['rules']['unit_label'] ?? '' );
		return $e;
	}

	/** What a customer holds, with plan names. Staff and portal screens use this. */
	public static function customer_views( $email = '', $user_id = 0, $phone = '' ): array {
		$rows = EntitlementStore::for_customer( strtolower( (string) $email ), (int) $user_id, (string) $phone );
		$bals = EntitlementStore::balances( array_column( $rows, 'id' ) );
		return array_map( static function ( $e ) use ( $bals ) { return self::view( $e, $bals[ $e['id'] ] ?? 0 ); }, $rows );
	}

	public static function unit_word( array $view, $n = 2 ): string {
		if ( '' !== $view['unit'] ) {
			return $view['unit'];
		}
		return \HVACB\Core\TerminologyRegistry::label( 'plan_unit', $n );
	}

	/** Booking lines (from LineResolver) marked with whether this plan's use scope accepts them. */
	private static function eligibility( array $plan_scope, array $lines ): array {
		$out = array();
		foreach ( $lines as $l ) {
			$cats = array();
			if ( 'estimate' !== ( $l['pricing_mode'] ?? 'fixed' ) ) {
				$terms = wp_get_object_terms( (int) $l['product_id'], self::TAXONOMY, array( 'fields' => 'ids' ) );
				$cats  = is_array( $terms ) ? $terms : array();
			}
			$out[] = array(
				'key'        => (string) $l['variant_id'],
				'unit_minor' => (int) $l['unit_minor'],
				'quantity'   => (int) $l['quantity'],
				'eligible'   => 'estimate' !== ( $l['pricing_mode'] ?? 'fixed' ) && EntitlementRules::scope_matches( $plan_scope, (int) $l['product_id'], $cats ),
			);
		}
		return $out;
	}

	/**
	 * When and by whom a plan is being used, read from a booking request: the appointment's start (or "now" for a
	 * booking with no appointment), the units the customer chose, and whether staff are serving. A date of "pending"
	 * means a scheduled booking whose time is not chosen yet, so nothing can be judged against a window.
	 */
	public static function context( array $body, bool $staff = false ): array {
		$scheduled = 'scheduled' === (string) ( $body['booking_mode'] ?? '' );
		if ( $scheduled ) {
			$d    = (string) ( $body['appointment_date'] ?? '' );
			$t    = (string) ( $body['appointment_start_time'] ?? '' );
			$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : 'pending';
			$time = ( 'pending' !== $date && preg_match( '/^\d{2}:\d{2}/', $t ) ) ? substr( $t, 0, 5 ) : '';
		} else {
			$date = self::today();
			$time = current_time( 'H:i' );
		}
		return array( 'staff' => $staff, 'scheduled' => $scheduled, 'date' => $date, 'time' => $time, 'want' => absint( $body['plan_units'] ?? 0 ) );
	}

	/** What the customer's entitlement would cover on these lines. No writes. */
	public static function quote( int $entitlement_id, array $lines, array $ctx = array() ) {
		$e = EntitlementStore::find( $entitlement_id );
		if ( ! $e ) {
			return new \WP_Error( 'plan_not_found', __( 'This plan could not be found.', 'hvacb' ) );
		}
		$v    = self::view( $e );
		$plan = PlanStore::find( $e['plan_id'] );
		if ( ! $plan || ! $plan['active'] || ! $v['usable'] ) {
			return new \WP_Error( 'plan_not_usable', __( 'This plan cannot be used right now.', 'hvacb' ) );
		}
		// The plan's own rules, as snapshotted when the customer got it. Staff may serve a customer outside the windows.
		$redeem = RedeemRules::sanitize( $e['rules']['redeem'] ?? array() );
		$date   = (string) ( $ctx['date'] ?? '' );
		$time   = (string) ( $ctx['time'] ?? '' );
		if ( empty( $ctx['staff'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			if ( '' !== $time && ! RedeemRules::in_window( $redeem, $date, $time ) ) {
				return new \WP_Error( 'plan_outside_window', RedeemTerms::window_message( $redeem, ! empty( $ctx['scheduled'] ) ) );
			}
			if ( ! RedeemRules::period_ok( $redeem, $date, EntitlementStore::use_dates( (int) $e['id'] ) ) ) {
				return new \WP_Error( 'plan_period_limit', RedeemTerms::period_message( $redeem ) );
			}
		}
		$eligible = self::eligibility( PlanStore::scope( $e['plan_id'], 'use' ), $lines );
		// The owner may keep a plan to one unit (AC, vehicle, pet).
		$covered = array_column( array_filter( $eligible, static function ( $l ) { return $l['eligible']; } ), 'key' );
		$unit_ok = \HVACB\Profiles\PlanUnit::check( $e, array_filter( $lines, static function ( $l ) use ( $covered ) { return in_array( (string) $l['variant_id'], $covered, true ); } ), ! empty( $ctx['staff'] ) );
		if ( is_wp_error( $unit_ok ) ) {
			return $unit_ok;
		}
		$q = CoverMath::quote( $e['rules'], $eligible, $v['balance'], (int) ( $ctx['want'] ?? 0 ) );
		if ( $q['units'] < 1 ) {
			return new \WP_Error( 'plan_no_cover', __( 'This plan does not cover these services.', 'hvacb' ) );
		}
		return $q + array( 'entitlement_id' => (int) $e['id'], 'balance' => $v['balance'] );
	}

	/**
	 * Which of a customer's plans would cover these lines, and for how much. A plan that cannot be used at the chosen
	 * time (or has reached its limit) is still listed, marked unavailable with the reason, so the customer can see why
	 * and choose another time. Everything is recomputed again when the booking is made.
	 */
	public static function options( $email, $user_id, array $lines, $phone = '', array $ctx = array() ): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$out  = array();
		$pick = (int) ( $ctx['plan_id'] ?? 0 );
		foreach ( self::customer_views( $email, $user_id, $phone ) as $v ) {
			if ( ! $v['usable'] ) {
				continue;
			}
			$mine         = $ctx;
			$mine['want'] = $pick === (int) $v['id'] ? (int) ( $ctx['want'] ?? 0 ) : 0;
			$ok           = true;
			$why          = '';
			$q            = self::quote( $v['id'], $lines, $mine );
			if ( is_wp_error( $q ) ) {
				if ( ! in_array( $q->get_error_code(), array( 'plan_outside_window', 'plan_period_limit', 'plan_other_unit' ), true ) ) {
					continue;
				}
				$ok  = false;
				$why = $q->get_error_message();
				$judging = \HVACB\Profiles\Profiles::pending();
				\HVACB\Profiles\Profiles::preview( null ); // the unit has been judged; now see what it would cover
				$q   = self::quote( $v['id'], $lines, array( 'want' => $mine['want'] ) ); // what it would cover at an allowed time
				\HVACB\Profiles\Profiles::preview( $judging );
				if ( is_wp_error( $q ) ) {
					continue;
				}
			}
			$full = $mine['want'] > 0 ? self::quote( $v['id'], $lines ) : $q;
			$full = is_wp_error( $full ) ? $q : $full;
			$r    = RedeemRules::sanitize( $v['rules']['redeem'] ?? array() );
			$one  = self::unit_word( $v, 1 );
			$many = self::unit_word( $v, 2 );
			$out[] = array(
				'id' => $v['id'], 'name' => (string) ( $v['rules']['name'] ?? '' ), 'balance' => $v['balance'], 'unit' => self::unit_word( $v, $v['balance'] ),
				'expires_on' => (string) $v['expires_on'], 'units' => $q['units'], 'cover_minor' => $q['cover_minor'],
				'available' => $ok, 'reason' => $why, 'basis' => $r['basis'], 'max_units' => (int) $full['units'],
				'terms' => array_values( array_filter( array_merge( RedeemTerms::lines( $r, $one, $many ), array( \HVACB\Profiles\PlanUnit::term( (int) $v['id'] ) ) ) ) ), 'words' => array( 'one' => $one, 'many' => $many ),
			);
		}
		return $out;
	}

	/**
	 * Spend units for a booking. The caller passes the booking row id; the ledger row key makes a repeat harmless.
	 *
	 * @return array|\WP_Error units, cover_minor, entitlement_id
	 */
	public static function consume( int $entitlement_id, int $booking_id, array $lines, int $actor = 0, array $ctx = array() ) {
		return self::locked( static function () use ( $entitlement_id, $booking_id, $lines, $actor, $ctx ) {
			$q = self::quote( $entitlement_id, $lines, $ctx );
			if ( is_wp_error( $q ) ) {
				return $q;
			}
			$e = EntitlementStore::find( $entitlement_id );
			if ( ! EntitlementStore::add( $entitlement_id, -$q['units'], 'use', EntitlementRules::key( 'use', $booking_id, $entitlement_id ), $booking_id, 'Booking #' . $booking_id, $actor ) ) {
				return new \WP_Error( 'plan_already_used', __( 'This plan was already applied to this booking.', 'hvacb' ) );
			}
			if ( empty( $e['starts_on'] ) && 'on_first_use' === ( $e['rules']['start_mode'] ?? '' ) ) {
				EntitlementStore::update( $entitlement_id, EntitlementRules::start_on_use( $e['rules'], self::today() ) );
				do_action( 'hvacb_plan_started', $entitlement_id );
			}
			do_action( 'hvacb_plan_used', $entitlement_id, $booking_id, $q['units'] );
			return $q;
		} );
	}

	/** Give units back for a booking once. $force skips the late-cancel rule (a booking that never completed). @return int units returned */
	public static function reverse( int $booking_id, bool $force = false ): int {
		$booking = ( new BookingRepository() )->find( $booking_id );
		if ( ! $booking || empty( $booking['entitlement_id'] ) || (int) $booking['entitlement_units'] < 1 ) {
			return 0;
		}
		$ent_id = (int) $booking['entitlement_id'];
		$units  = (int) $booking['entitlement_units'];
		$e      = EntitlementStore::find( $ent_id );
		if ( ! $e ) {
			return 0;
		}
		$visit = ! empty( $booking['starts_at_utc'] ) ? strtotime( $booking['starts_at_utc'] . ' UTC' ) : 0;
		$give  = $force || EntitlementRules::late_cancel_returns( $e['rules'], $visit, time() );
		$res   = self::locked( static function () use ( $ent_id, $booking_id, $units, $give ) {
			$key = EntitlementRules::key( 'reversal', $booking_id, $ent_id );
			if ( EntitlementStore::has_key( $key ) ) {
				return 0;
			}
			EntitlementStore::add( $ent_id, $give ? $units : 0, 'reversal', $key, $booking_id, $give ? 'Booking cancelled, unit returned' : 'Late cancellation, unit kept' );
			return $give ? $units : 0;
		} );
		$res = is_wp_error( $res ) ? 0 : (int) $res;
		if ( $res > 0 ) {
			do_action( 'hvacb_plan_reversed', $ent_id, $booking_id, $res );
		}
		return $res;
	}

	/**
	 * The order behind a booking was refunded in full: give back the unit it spent, and cancel the plans it
	 * bought when nothing has been used from them. A used plan is left for a person to decide.
	 */
	public static function on_full_refund( int $booking_id ): void {
		if ( ! self::enabled() ) {
			return;
		}
		self::reverse( $booking_id, true );
		foreach ( EntitlementStore::for_source( $booking_id ) as $e ) {
			if ( 'cancelled' === $e['status'] ) {
				continue;
			}
			if ( EntitlementStore::has_use( $e['id'] ) ) {
				do_action( 'hvacb_needs_decision', $booking_id, 'refunded_plan_already_used' );
				continue;
			}
			self::locked( static function () use ( $e, $booking_id ) {
				$left = EntitlementStore::balance( $e['id'] );
				EntitlementStore::add( $e['id'], -$left, 'adjust', EntitlementRules::key( 'refund_void', $booking_id, $e['id'] ), $booking_id, 'Order refunded in full' );
				EntitlementStore::update( $e['id'], array( 'status' => 'cancelled' ) );
				do_action( 'hvacb_plan_withdrawn', $e['id'] );
				return true;
			} );
		}
	}

	/** Create entitlements for the plans a settled booking bought. Safe to call again. @return int[] new entitlement ids */
	public static function grant_for_booking( int $booking_id, int $paid_minor ): array {
		if ( ! self::enabled() || $paid_minor < 1 ) {
			return array();
		}
		$repo    = new BookingRepository();
		$booking = $repo->find( $booking_id );
		if ( ! $booking || (int) $booking['is_test'] || 'cancelled' === $booking['status'] ) {
			return array();
		}
		$dir  = new CustomerDirectory();
		$user = (int) $dir->user_id_for_email( $booking['customer_email'] );
		$made = array();
		foreach ( $repo->items( $booking_id ) as $item ) {
			foreach ( PlanStore::granted_by( (int) $item['product_id'] ) as $plan ) {
				$key = EntitlementRules::key( 'grant', $booking_id, $plan['id'], $item['id'] );
				if ( EntitlementStore::has_key( $key ) ) {
					continue;
				}
				$rules = PlanRules::snapshot( $plan );
				$start = 'on_grant' === $plan['start_mode'] ? self::today() : null;
				$id    = EntitlementStore::create( array(
					'plan_id'           => $plan['id'],
					'customer_email'    => strtolower( (string) $booking['customer_email'] ),
					'customer_phone'    => (string) $booking['customer_phone'],
					'customer_name'     => (string) $booking['customer_name'],
					'crm_contact_id'    => (int) ( $booking['crm_contact_id'] ?? 0 ),
					'wp_user_id'        => $user,
					'source_booking_id' => $booking_id,
					'granted_units'     => $plan['quantity'] * (int) $item['quantity'],
					'starts_on'         => $start,
					'expires_on'        => $start ? PlanRules::expiry( $start, $plan['validity_mode'], $plan['validity_value'] ) : null,
					'status'            => 'active',
					'snapshot'          => wp_json_encode( $rules ),
					'amount_paid_minor' => (int) $item['line_minor'],
				) );
				if ( ! $id ) {
					continue;
				}
				if ( ! EntitlementStore::add( $id, $plan['quantity'] * (int) $item['quantity'], 'grant', $key, $booking_id, 'Bought with booking #' . $booking_id ) ) {
					EntitlementStore::update( $id, array( 'status' => 'cancelled' ) ); // lost a race: the other writer owns the grant
					continue;
				}
				$made[] = $id;
				do_action( 'hvacb_plan_granted', $id, $booking_id );
			}
		}
		return $made;
	}

	/** Nightly: close lapsed entitlements, carrying units onto a renewal where the plan allows it. @return int closed */
	public static function expire_due(): int {
		if ( ! self::enabled() ) {
			return 0;
		}
		$n = 0;
		foreach ( EntitlementStore::lapsed( self::today() ) as $e ) {
			self::locked( static function () use ( $e, &$n ) {
				$left = EntitlementStore::balance( $e['id'] );
				if ( $left > 0 ) {
					$move = EntitlementRules::rollover_units( $e['rules'], $left );
					$to   = $move > 0 ? self::renewal_for( $e ) : 0;
					EntitlementStore::add( $e['id'], -$left, 'expiry', EntitlementRules::key( 'expiry', $e['id'] ), null, 'Expired' . ( $to ? ', ' . $move . ' carried over' : '' ) );
					if ( $to && $move > 0 ) {
						EntitlementStore::add( $to, $move, 'rollover', EntitlementRules::key( 'rollover', $e['id'], $to ), null, 'Carried over from ' . $e['code'] );
					}
				}
				EntitlementStore::update( $e['id'], array( 'status' => 'expired' ) );
				do_action( 'hvacb_plan_expired', (int) $e['id'], $left );
				++$n;
			} );
		}
		return $n;
	}

	/** Another live entitlement of the same plan held by the same customer. */
	private static function renewal_for( array $e ): int {
		foreach ( self::customer_views( $e['customer_email'], $e['wp_user_id'] ) as $v ) {
			if ( $v['id'] !== (int) $e['id'] && $v['plan_id'] === (int) $e['plan_id'] && $v['usable'] ) {
				return (int) $v['id'];
			}
		}
		return 0;
	}

	// ---- owner exceptions: each needs a reason and is written to the ledger ----

	public static function can_manage(): bool {
		return current_user_can( 'hvacb_manage_payments' );
	}

	private static function reason_ok( $reason ) {
		return '' !== trim( (string) $reason ) ? true : new \WP_Error( 'reason_required', __( 'Please give a reason.', 'hvacb' ) );
	}

	public static function adjust( int $id, int $delta, string $reason ) {
		if ( ! self::can_manage() || 0 === $delta ) {
			return new \WP_Error( 'not_allowed', __( 'Not allowed.', 'hvacb' ) );
		}
		if ( true !== ( $ok = self::reason_ok( $reason ) ) ) {
			return $ok;
		}
		return self::locked( static function () use ( $id, $delta, $reason ) {
			if ( $delta < 0 && EntitlementStore::balance( $id ) + $delta < 0 ) {
				return new \WP_Error( 'too_many', __( 'That is more than the balance.', 'hvacb' ) );
			}
			EntitlementStore::add( $id, $delta, 'adjust', EntitlementRules::key( 'adjust', $id, wp_generate_password( 8, false ) ), null, $reason, get_current_user_id() );
			return true;
		} );
	}

	public static function extend( int $id, string $new_date, string $reason ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'not_allowed', __( 'Not allowed.', 'hvacb' ) );
		}
		if ( true !== ( $ok = self::reason_ok( $reason ) ) ) {
			return $ok;
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $new_date ) || $new_date < self::today() ) {
			return new \WP_Error( 'bad_date', __( 'Choose a date from today onwards.', 'hvacb' ) );
		}
		return self::locked( static function () use ( $id, $new_date, $reason ) {
			EntitlementStore::add( $id, 0, 'extend', EntitlementRules::key( 'extend', $id, wp_generate_password( 8, false ) ), null, 'New end date ' . $new_date . ': ' . $reason, get_current_user_id() );
			EntitlementStore::update( $id, array( 'expires_on' => $new_date, 'status' => 'active' ) );
			do_action( 'hvacb_plan_extended', $id );
			return true;
		} );
	}

	/** One more unit usable even after expiry or when exhausted: today only. */
	public static function override( int $id, string $reason ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'not_allowed', __( 'Not allowed.', 'hvacb' ) );
		}
		if ( true !== ( $ok = self::reason_ok( $reason ) ) ) {
			return $ok;
		}
		return self::locked( static function () use ( $id, $reason ) {
			EntitlementStore::add( $id, 1, 'override', EntitlementRules::key( 'override', $id, wp_generate_password( 8, false ) ), null, $reason, get_current_user_id() );
			EntitlementStore::update( $id, array( 'expires_on' => self::today(), 'status' => 'active' ) );
			return true;
		} );
	}

	public static function withdraw( int $id, string $reason ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'not_allowed', __( 'Not allowed.', 'hvacb' ) );
		}
		if ( true !== ( $ok = self::reason_ok( $reason ) ) ) {
			return $ok;
		}
		return self::locked( static function () use ( $id, $reason ) {
			$left = EntitlementStore::balance( $id );
			if ( $left > 0 ) {
				EntitlementStore::add( $id, -$left, 'adjust', EntitlementRules::key( 'withdraw', $id ), null, $reason, get_current_user_id() );
			}
			EntitlementStore::update( $id, array( 'status' => 'cancelled' ) );
			do_action( 'hvacb_plan_withdrawn', $id );
			return true;
		} );
	}

	/** Staff grant by hand (a gift, a goodwill pack). */
	public static function grant_manual( int $plan_id, string $email, string $name, string $phone, string $reason ) {
		if ( ! self::can_manage() ) {
			return new \WP_Error( 'not_allowed', __( 'Not allowed.', 'hvacb' ) );
		}
		$plan = PlanStore::find( $plan_id );
		if ( ! $plan || ! is_email( $email ) ) {
			return new \WP_Error( 'bad_input', __( 'Choose a plan and enter a valid email.', 'hvacb' ) );
		}
		if ( true !== ( $ok = self::reason_ok( $reason ) ) ) {
			return $ok;
		}
		$start = 'on_grant' === $plan['start_mode'] ? self::today() : null;
		$id    = EntitlementStore::create( array(
			'plan_id' => $plan['id'], 'customer_email' => strtolower( $email ), 'customer_name' => sanitize_text_field( $name ), 'customer_phone' => \HVACB\Support\PhoneNormalizer::normalize( $phone ),
			'wp_user_id' => (int) ( new CustomerDirectory() )->user_id_for_email( $email ), 'granted_units' => $plan['quantity'],
			'starts_on' => $start, 'expires_on' => $start ? PlanRules::expiry( $start, $plan['validity_mode'], $plan['validity_value'] ) : null,
			'status' => 'active', 'snapshot' => wp_json_encode( PlanRules::snapshot( $plan ) ),
		) );
		EntitlementStore::add( $id, $plan['quantity'], 'grant', EntitlementRules::key( 'grant', 'manual', $id ), null, $reason, get_current_user_id() );
		do_action( 'hvacb_plan_granted', $id, 0 );
		return $id;
	}
}
