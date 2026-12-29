<?php
namespace HVACB\Notifications;

use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the welcome and profile-bonus emails when those points are added to a customer's rewards account.
 * Once per customer and kind (user meta). Transactional: no marketing consent needed. Owner switch and wording
 * live with the other customer emails. The filter `hvacb_account_email` lets another sender take over.
 */
final class AccountMail {
	const OPTION      = 'hvacb_account_emails';
	const TEXT_OPTION = 'hvacb_account_email_text';
	private const RETRY_HOOK = 'hvacb_account_reward_email_retry_v1';
	private const MAX_RETRIES = 3;

	public static function settings(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		$o = array();
		foreach ( AccountEmail::KINDS as $k ) {
			$o[ $k ] = ! isset( $s[ $k ] ) || ! empty( $s[ $k ] ) ? 1 : 0;
		}
		return $o;
	}

	public static function texts(): array {
		$t = get_option( self::TEXT_OPTION, array() );
		return is_array( $t ) ? $t : array();
	}

	public static function save( array $in ): void {
		$on = array();
		$tx = array();
		foreach ( AccountEmail::KINDS as $k ) {
			$on[ $k ] = empty( $in[ 'acct_' . $k ] ) ? 0 : 1;
			$v        = trim( sanitize_textarea_field( (string) ( $in[ 'text_acct_' . $k ] ?? '' ) ) );
			if ( '' !== $v ) {
				$tx[ $k ] = mb_substr( $v, 0, 1500 );
			}
		}
		update_option( self::OPTION, $on, false );
		update_option( self::TEXT_OPTION, $tx, false );
	}

	public static function register(): void {
		// GrowthEngine supplies the authoritative posted event ID as argument 4.
		add_action( 'hvacb_account_points_posted', array( __CLASS__, 'send' ), 50, 4 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 50, 5 );
	}
	/** Verify processed growth event and actual myCred credit before retrying. */
	private static function verified_credit( int $user_id, int $points,
		string $type, int $event_id ): bool {
		if ( $user_id < 1 || $points < 1 || $event_id < 1
			|| ! isset( AccountEmail::TYPES[ $type ] ) ) { return false;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT event_type, status, wp_user_id, points
			   FROM {$wpdb->prefix}hvacb_growth_events WHERE id=%d LIMIT 1", $event_id ), ARRAY_A );
		return is_array( $row )
			&& (string) $row['event_type'] === $type
			&& (string) $row['status'] === 'processed'
			&& (int) $row['wp_user_id'] === $user_id
			&& (int) $row['points'] === $points
			&& \HVACB\Loyalty\Services::ledger()->has_entry(
				$user_id, 'hvacb_' . $type, $event_id );
	}
	private static function schedule_retry( int $user_id, int $points,
		string $type, int $event_id, int $attempt ): void {
		if ( $attempt >= self::MAX_RETRIES
			|| ! self::verified_credit( $user_id, $points, $type, $event_id ) ) { return;
		}
		$args = array( $user_id, $points, $type, $event_id, $attempt + 1 );
		if ( ! wp_next_scheduled( self::RETRY_HOOK, $args ) ) {
			// Transport failures are retried gently and only for a real paid award.
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS * ( $attempt + 1 ),
				self::RETRY_HOOK, $args );
		}
	}
	public static function retry( $user_id, $points, $type, $event_id, $attempt ): void {
		$user_id=(int)$user_id; $points=(int)$points;
		$type=(string)$type; $event_id=(int)$event_id; $attempt=(int)$attempt;
		if ( $attempt < 1 || $attempt > self::MAX_RETRIES
			|| ! self::verified_credit( $user_id, $points, $type, $event_id ) ) { return;
		}
		self::send( $user_id, $points, $type, $event_id, $attempt );
	}

	public static function send( $user_id, $points, $type, $event_id = 0, $retry_attempt = 0 ): bool {
		$kind = AccountEmail::TYPES[ (string) $type ] ?? '';
		$user = $kind ? get_userdata( (int) $user_id ) : null;
		if ( (int) $points < 1 || ! $user || empty( self::settings()[ $kind ] )
			|| ! is_email( $user->user_email )
			|| \HVACB\Booking\BookingRules::is_sentinel( $user->user_email ) ) {
			return false;
		}
		$key = 'hvacb_acct_mail_' . $kind;
		if ( get_user_meta( $user->ID, $key, true ) ) {
			return false; // Previously accepted account mail remains one-time.
		}
		// User-meta has no unique (user_id,meta_key) constraint. A unique
		// WordPress option is an atomic once-only claim across concurrent
		// award callbacks. It is site-local and never stores a recipient.
		$claim = 'hvacb_account_mail_once_' . substr(
			hash( 'sha256', get_current_blog_id() . '|' . $user->ID . '|' . $kind ), 0, 40 );
		if ( ! add_option( $claim, time(), '', false ) ) {
			return false;
		}
		$accepted = false;
		try {
			$word = static function ( $n ) {
				return (int) $n . ' ' . strtolower( \HVACB\Growth\RewardsService::point_label( (int) $n ) );
			};
			$mail = AccountEmail::build( $kind, array(
				'name' => $user->display_name,
				'business' => Brand::get()['name'],
				'points_text' => $word( $points ),
				'balance_text' => $word( \HVACB\Loyalty\Services::ledger()->balance( $user->ID ) ),
				'link' => Storefront::page_url( 'rewards' ),
				'custom' => (string) ( self::texts()[ $kind ] ?? '' ),
			) );
			$mail = $mail ? apply_filters( 'hvacb_account_email', $mail, $kind, $user ) : null;
			if ( ! is_array( $mail ) ) {
				return false;
			}
			$html = TransactionalLayout::wrap( CampaignBuilder::brand(), $mail['subject'], $mail['html'] );
			// Content-only immutable design; ledger, customer and original subject
			// remain owned by the native sender.
			$intro = apply_filters( 'hvacb_account_reward_wrapped', $html, $kind, $user, array(
				'points' => (int) $points,
				'type' => (string) $type,
				'subject' => (string) $mail['subject'],
			) );
			if ( is_string( $intro ) && strlen( $intro ) <= 1048576
				&& str_contains( $intro, '<body' ) && str_contains( $intro, '</body>' ) ) {
				$html = $intro;
			}
			if ( ! wp_mail( $user->user_email, $mail['subject'], $html,
				array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
				// A processed GrowthEngine event will not naturally re-emit its
				// notification. Retest the myCred credit before bounded retry.
				self::schedule_retry( (int) $user->ID, (int) $points,
					(string) $type, (int) $event_id, (int) $retry_attempt );
				return false;
			}
			// The option is the concurrency-safe claim; legacy/current user-meta
			// remains the owner's per-customer record of accepted mail.
			$accepted = true;
			update_user_meta( $user->ID, $key, time() );
			\HVACB\Support\LastSent::mark( 'account:' . $kind );
			return true;
		} finally {
			if ( ! $accepted ) {
				// A transport/build/provider failure must not permanently
				// consume the customer's one allowed account notice.
				delete_option( $claim );
			}
		}
	}
}
