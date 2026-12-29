<?php
namespace HVACB\Plans;

use HVACB\Booking\BookingRepository;
use HVACB\Core\TerminologyRegistry;
use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the plan emails (activated, used, expiring, expired) with wp_mail. Each has an owner switch
 * (HVACB > Notifications), default on. The message goes through the `hvacb_plan_email` filter first, so a
 * marketing tool can take over delivery later by returning false.
 */
final class PlanMail {
	const OPTION = 'hvacb_plans_settings';

	public static function settings(): array {
		$s   = get_option( self::OPTION, array() );
		$s   = is_array( $s ) ? $s : array();
		$out = array();
		foreach ( PlanEmail::KINDS as $k ) {
			$out[ 'email_' . $k ] = ! isset( $s[ 'email_' . $k ] ) || ! empty( $s[ 'email_' . $k ] ) ? 1 : 0;
		}
		return $out;
	}

	const TEXT_OPTION = 'hvacb_plan_email_text';

	/** The owner's own wording per message, '' where we use ours. */
	public static function texts(): array {
		$t = get_option( self::TEXT_OPTION, array() );
		return is_array( $t ) ? $t : array();
	}

	public static function save_texts( array $in ): void {
		$out = array();
		foreach ( PlanEmail::KINDS as $k ) {
			$v = trim( sanitize_textarea_field( (string) ( $in[ 'text_' . $k ] ?? '' ) ) );
			if ( '' !== $v ) {
				$out[ $k ] = mb_substr( $v, 0, 1500 );
			}
		}
		update_option( self::TEXT_OPTION, $out, false );
	}

	public static function save_settings( array $in ): void {
		$out = array();
		foreach ( PlanEmail::KINDS as $k ) {
			$out[ 'email_' . $k ] = empty( $in[ 'email_' . $k ] ) ? 0 : 1;
		}
		update_option( self::OPTION, $out, false );
	}

	public static function register(): void {
		add_action( 'hvacb_plan_granted', static function ( $id, $booking_id ) { self::send( 'activated', (int) $id, (int) $booking_id ); }, 20, 2 );
		add_action( 'hvacb_plan_used', static function ( $id, $booking_id ) { self::send( 'used', (int) $id, (int) $booking_id ); }, 20, 2 );
		add_action( 'hvacb_plan_expired', static function ( $id ) { self::send( 'expired', (int) $id ); }, 20, 1 );
	}

	private static function units( array $v, int $n ): string {
		return $n . ' ' . ( '' !== $v['unit'] ? $v['unit'] : TerminologyRegistry::label( 'plan_unit', $n ) );
	}

	/**
	 * Stable event identity for the three non-scheduled plan notices.
	 * The entitlement ledger already guards grants/uses, but upstream hook
	 * retries can replay the email event. Independent scheduled visit reminders
	 * retain VisitStore/VisitOffers' own reminder version and time policy.
	 */
	private static function mail_claim( string $kind, int $entitlement_id, int $booking_id, array $e ): string {
		if ( $entitlement_id < 1 ) { return '';
		}
		if ( 'activated' === $kind ) {
			$identity = 'grant|' . $entitlement_id;
		} elseif ( 'used' === $kind && $booking_id > 0 ) {
			$identity = 'use|' . $entitlement_id . '|' . $booking_id;
		} elseif ( 'expired' === $kind ) {
			// Extension to a genuinely new expiry date is a separate lifecycle.
			$identity = 'expire|' . $entitlement_id . '|' . (string) ( $e['expires_on'] ?? '' );
		} else {
			return '';
		}
		return 'hvacb_plan_mail_once_' . substr( hash( 'sha256', $identity ), 0, 40 );
	}

	public static function send( string $kind, int $entitlement_id, int $booking_id = 0, array $extra = array() ): bool {
		if ( ! PlanService::enabled() || empty( self::settings()[ 'email_' . $kind ] ) ) {
			return false;
		}
		$e = EntitlementStore::find( $entitlement_id );
		if ( ! $e || ! is_email( $e['customer_email'] ) || \HVACB\Booking\BookingRules::is_sentinel( $e['customer_email'] ) ) {
			return false;
		}
		$v    = PlanService::view( $e );
		$ref  = '';
		if ( $booking_id ) {
			$b   = ( new BookingRepository() )->find( $booking_id );
			$ref = $b ? (string) $b['booking_id'] : '';
		}
		$plan = (string) ( $e['rules']['name'] ?? TerminologyRegistry::singular( 'plan' ) );
		$facts = $extra + array(
			'name'     => '' !== trim( (string) $e['customer_name'] ) ? $e['customer_name'] : __( 'there', 'hvacb' ),
			'business' => Brand::get()['name'],
			'plan'     => $plan,
			'granted'  => self::units( $v, (int) $e['granted_units'] ),
			'left'     => self::units( $v, max( 0, (int) $v['balance'] ) ),
			'ends'     => $e['expires_on'] ? wp_date( 'j M Y', strtotime( $e['expires_on'] . ' 12:00:00' ) ) : '',
			'booking'  => $ref,
			'link'     => Storefront::page_url( 'home' ) ?: home_url( '/' ),
			'custom'   => (string) ( self::texts()[ $kind ] ?? '' ),
		);
		$mail = PlanEmail::build( $kind, $facts );
		if ( ! $mail ) {
			return false;
		}
		$mail['html'] = \HVACB\Notifications\TransactionalLayout::wrap( \HVACB\Marketing\CampaignBuilder::brand(), $mail['subject'], $mail['html'] );
		// Optional per-site MailerPress visual introduction: preserve the complete native
		// entitlement facts, dated visit offers and signed links. Existing provider
		// override, recipient, settings and single wp_mail remain unchanged.
		$designed = apply_filters( 'hvacb_plan_email_wrapped', $mail, $kind, $e, $facts );
		if ( is_array( $designed ) && is_string( $designed['html'] ?? null )
			&& strlen( $designed['html'] ) <= 1048576 ) { $mail['html'] = $designed['html'];
		}
		$mail = apply_filters( 'hvacb_plan_email', $mail, $kind, $e );
		if ( ! is_array( $mail ) ) {
			return false; // another sender took over
		}
		// WordPress option names are unique in the database: add_option is the
		// atomic claim even when two workers receive the same plan event.
		$claim = self::mail_claim( $kind, $entitlement_id, $booking_id, $e );
		if ( '' !== $claim && ! add_option( $claim, current_time( 'mysql', true ), '', false ) ) {
			return false; // The same event has already been emailed (or is sending).
		}
		$sent = (bool) wp_mail( $e['customer_email'], $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( $sent ) {
			\HVACB\Support\LastSent::mark( 'plan:' . $kind );
		} elseif ( '' !== $claim ) {
			delete_option( $claim ); // Allow a later native retry on transport failure.
		}
		return $sent;
	}

	/** Nightly: tell customers whose plan ends soon, once. */
	public static function send_notices(): int {
		global $wpdb;
		if ( ! PlanService::enabled() || empty( self::settings()['email_expiring'] ) ) {
			return 0;
		}
		$today = PlanService::today();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM ' . $wpdb->prefix . "hvacb_entitlements WHERE status = 'active' AND notice_sent_at IS NULL AND expires_on IS NOT NULL AND expires_on >= %s ORDER BY expires_on ASC LIMIT 200", $today ), ARRAY_A ) ?: array();
		$n     = 0;
		foreach ( $rows as $r ) {
			$e = EntitlementStore::find( (int) $r['id'] );
			if ( ! $e || ! PlanEmail::due_for_notice( $e, EntitlementStore::balance( $e['id'] ), $today ) ) {
				continue;
			}
			// Mark first: if sending fails, one missed reminder is better than one every night.
			EntitlementStore::update( $e['id'], array( 'notice_sent_at' => current_time( 'mysql', true ) ) );
			self::send( 'expiring', (int) $e['id'] );
			++$n;
		}
		return $n;
	}

	/** One note to the team listing the visits that are due and unbooked. */
	public static function send_team_digest( array $rows ): bool {
		$mail = PlanEmail::team_digest( $rows, Brand::get()['name'] );
		$to   = (string) apply_filters( 'hvacb_plan_team_email', (string) get_option( 'admin_email' ) );
		if ( ! $mail || ! is_email( $to ) ) {
			return false;
		}
		return (bool) wp_mail( $to, $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
